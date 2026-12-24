<?php

/**
 * Background worker ("sentiments") that learns NPC -> player sentiment relationships from dialogue chains,
 * private diaries, background thoughts, combat starts and Caps/trade transfers.
 *
 * Features:
 * - Round-robin turn-taking across NPCs (least recently advanced first, new NPCs first).
 * - Recalculation jobs (core_npc_sentiment_recalculation) run ahead of ordinary updates and replace snapshots atomically.
 * - Per-pass request cap (SENTIMENTS_EVALUATIONS_PER_PASS) and global hourly request budget (SENTIMENTS_REQUESTS_PER_HOUR,
 *   counted in core_llm_request_log under purpose "decision.worker.sentiments"). Cache hits count against neither.
 * - Backfill policies ('all', 'days', 'now') with persistent start cursor stored in snapshot state.start.
 * - PostgreSQL advisory lock per NPC prevents concurrent workers from evaluating the same NPC simultaneously.
 */
declare(strict_types=1);

namespace Synth\Workers\Sentiments;

use Closure;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Core\Entities\System\NpcSentimentRecalculation;
use Synth\Drivers\Llm\Drivers\JevDecisionsDriver;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Managers\SentimentManager\SentimentEngine;
use Synth\Managers\SentimentManager\SentimentEvaluator;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\SentimentManager\SentimentParameters;
use Synth\Managers\SentimentManager\SentimentSources;
use Synth\Workers\WorkerInterface;
use Synth\Workers\WorkerLimits;
use Synth\Workers\WorkerReport;
use Throwable;

final class SentimentWorker implements WorkerInterface
{
    public const NAME = 'sentiments';

    public const MAX_EVALUATIONS = 20;
    private const MAX_CACHED_EVALUATIONS = 400;
    private const EVENT_BATCH = 300;
    private const DIARY_BATCH = 40;
    private const CANDIDATE_SCAN = 3000;

    private ?object $db = null;

    /**
     * @param (Closure(): object)|null $runtime Optional runtime DB factory (matches WorkerRegistry signature).
     * @param array<string, string|true> $options CLI worker options.
     * @param (Closure(int): array{connector: array{id: int, model: string, key: string}, transport?: ?Closure}): array|null $evaluatorFactory Optional test factory.
     * @param (Closure(): int)|null $clock Unix timestamp provider for deterministic tests.
     */
    public function __construct(
        private readonly ?Closure $runtime = null,
        private readonly array $options = [],
        private readonly ?Closure $evaluatorFactory = null,
        private readonly ?ConfigManager $config = null,
        private readonly ?Closure $clock = null,
        private readonly bool $cache = true,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Learns 17-dimension NPC-to-player sentiment relationships from dialogue, diaries, thoughts, combat and trades.';
    }

    /**
     * Counts pending recalculation jobs and enabled NPCs with unread events or diaries, without writing or asking models.
     */
    public function pendingUnits(): int
    {
        $db = $this->db();
        $playthroughId = $this->activePlaythroughId($db);
        if ($playthroughId === null) {
            return 0;
        }
        $config = $this->config($db);
        $jobs = self::enabledJobs($playthroughId, $config, $db);

        return count($jobs) + count($this->pending($playthroughId, $config, $jobs, $db));
    }

    /**
     * Pending recalculations of NPCs that still have Sentiment Relationships on. A job of an NPC switched off waits,
     * spending nothing, and resumes when it is switched on again.
     *
     * @return list<int>
     */
    private static function enabledJobs(string $playthroughId, ConfigManager $config, object $db): array
    {
        return array_values(array_filter(
            NpcSentimentRecalculation::pendingTowardPlayer($playthroughId, $db),
            static fn (int $npcId): bool => SentimentManager::enabledFor($config, $npcId, $db)
        ));
    }

    /**
     * Evaluates pending recalculations and NPCs one at a time until none remain or a limit/budget is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        if ($this->evaluatorFactory === null && $this->clock === null && GameStateGuard::live()->shouldWait()) {
            return WorkerReport::idle(self::NAME, 'The game is paused.');
        }

        $db = $this->db();
        $playthroughId = $this->activePlaythroughId($db);
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no_active_playthrough');
        }
        $config = $this->config($db);
        $jobs = self::enabledJobs($playthroughId, $config, $db);
        $pending = $this->pending($playthroughId, $config, $jobs, $db);
        if ($pending === [] && $jobs === []) {
            return (new WorkerReport(self::NAME))->finish(0);
        }

        $budget = self::remainingBudget($config, $db);
        if ($budget === 0) {
            return WorkerReport::idle(self::NAME, 'hourly_request_budget_used');
        }

        $perPass = self::evaluationsPerPass($config, $db);
        $connector = self::resolveConnector($config, $db);
        if ($connector === null) {
            return WorkerReport::idle(self::NAME, 'no_decision_connector');
        }

        $transport = null;
        if ($this->evaluatorFactory !== null) {
            $built = ($this->evaluatorFactory)((int) $connector['id']);
            if (is_array($built['connector'] ?? null)) {
                $connector = $built['connector'];
            }
            $transport = $built['transport'] ?? null;
        }
        $evaluator = new SentimentEvaluator($connector, $this->cache, true, false, $transport, $db);

        $dao = NpcSentimentDao::current($db);
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        $units = [
            ...array_map(static fn (int $id): array => [$id, true], $jobs),
            ...array_map(static fn (int $id): array => [$id, false], $pending),
        ];

        foreach ($units as [$npcId, $isJob]) {
            if ($limits->reached($attempted)) {
                break;
            }
            // Read again for each NPC: the request log counts every process's requests (this run's included) as they
            // start, so a report from the editor or another run spends from the same hourly budget.
            $remaining = $budget === null ? null : self::remainingBudget($config, $db);
            $limit = $remaining === null ? $perPass : min($perPass, $remaining);
            if ($limit <= 0) {
                break;
            }
            if (!$dao->tryUnitLock(self::NAME, $npcId)) {
                $report->unitsSkipped++;
                continue;
            }
            try {
                $attempted++;
                $done = $isJob
                    ? $this->runJob($playthroughId, $npcId, $evaluator, $config, $limit, $db)
                    : $this->runUnit($playthroughId, $npcId, $evaluator, $config, $limit, $db);
                if ($done) {
                    $report->unitsDone++;
                } else {
                    $report->unitsSkipped++;
                }
            } catch (Throwable $exception) {
                $report->addFailure('npc #' . $npcId, $exception::class);
            } finally {
                $dao->unlockUnit(self::NAME, $npcId);
            }
        }

        $remainingJobs = self::enabledJobs($playthroughId, $config, $db);
        $remainingPending = $this->pending($playthroughId, $config, $remainingJobs, $db);

        return $report->finish(count($remainingJobs) + count($remainingPending));
    }

    /**
     * Returns remaining model requests allowed in the current rolling hour, or null when unlimited (0).
     */
    public static function remainingBudget(?ConfigManager $config, ?object $db = null): ?int
    {
        $raw = SentimentManager::readGlobalRaw($config, SentimentManager::KEY_REQUESTS_PER_HOUR, $db);
        $perHour = $raw === null ? 200 : (is_numeric($raw) ? (int) $raw : 200);
        if ($perHour <= 0) {
            return null;
        }

        return max(0, $perHour - NpcSentimentDao::current($db)->countRecentRequests(SentimentEvaluator::LOG_PURPOSE, 3600));
    }

    /**
     * Returns the maximum uncached model requests one NPC may spend in a single worker pass.
     */
    public static function evaluationsPerPass(?ConfigManager $config, ?object $db = null): int
    {
        $raw = SentimentManager::readGlobalRaw($config, SentimentManager::KEY_EVALUATIONS_PER_PASS, $db);
        $value = is_numeric($raw) ? (int) $raw : self::MAX_EVALUATIONS;

        return $value > 0 ? min(200, $value) : self::MAX_EVALUATIONS;
    }

    /**
     * Resolves the decision connector ID: SENTIMENTS_CONNECTOR_ID -> CORE_CONNECTOR_DECISION; 0 disables.
     * Never falls back to a chat connector.
     */
    public static function connectorId(?ConfigManager $config, ?object $db = null): ?int
    {
        $own = SentimentManager::readGlobalRaw($config, SentimentManager::KEY_CONNECTOR_ID, $db);
        if ($own !== null && trim((string) $own) !== '') {
            $id = is_numeric($own) ? (int) $own : 0;

            return $id > 0 ? $id : null;
        }
        $fallback = SentimentManager::readGlobalRaw($config, 'CORE_CONNECTOR_DECISION', $db);
        $id = is_numeric($fallback) ? (int) $fallback : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * Resolves and validates the decision connector row via JevDecisionsDriver::connector().
     *
     * @return array{id: int, model: string, key: string}|null
     */
    public static function resolveConnector(?ConfigManager $config, ?object $db = null): ?array
    {
        $id = self::connectorId($config, $db);
        if ($id === null) {
            return null;
        }
        require_once dirname(__DIR__, 2) . '/core/dbmanager/SharedApiKeyStore.php';

        return JevDecisionsDriver::connector($id);
    }

    /**
     * Applies items to $state until items run out or the per-pass model request limit is reached.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $state
     * @param bool|null $complete Set to whether every item was applied.
     * @return array<string, mixed>
     */
    public static function evaluate(
        SentimentEngine $engine,
        SentimentEvaluator $evaluator,
        array $state,
        array $items,
        string $npcName,
        string $playerName,
        int $limit,
        ?bool &$complete = null
    ): array {
        $before = $evaluator->requests;
        $complete = true;
        foreach ($items as $item) {
            $costly = in_array($item['kind'], ['chain', 'reflection', 'combat'], true);
            if ($costly && ($evaluator->requests - $before >= $limit || $engine->evaluations >= self::MAX_CACHED_EVALUATIONS)) {
                $complete = false;
                break;
            }
            $state = $engine->apply($state, $item, $npcName, $playerName);
        }

        return $state;
    }

    /**
     * Builds the snapshot payload for $state at its latest cursor gamets.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function snapshotOf(
        string $playthroughId,
        int $npcId,
        array $state,
        ?SentimentParameters $parameters = null
    ): array {
        $cursor = $state['cursor'];
        $last = [$cursor['event']['gamets'], $cursor['event']['gametm']] >= [$cursor['diary']['gamets'], $cursor['diary']['gametm']]
            ? $cursor['event']
            : $cursor['diary'];

        return [
            'playthrough_id' => $playthroughId,
            'source_npc_id' => $npcId,
            'target_npc_id' => null,
            'cursor_gamets' => (int) $last['gamets'],
            'cursor_gametm' => (int) ($last['gametm'] ?? 0),
            'cursor_event_id' => (int) $cursor['event']['id'] > 0 ? (int) $cursor['event']['id'] : null,
            'cursor_diary_id' => (int) $cursor['diary']['id'] > 0 ? (int) $cursor['diary']['id'] : null,
            'state' => $state,
            'vector' => SentimentEngine::vectorAt($state, (int) $last['gamets'], $parameters),
            'labels' => SentimentEngine::labelsAt($state, (int) $last['gamets'], (int) ($last['gametm'] ?? 0), $parameters),
            'evaluations' => (int) $state['interactions'],
        ];
    }

    /**
     * Reads events and diaries for $npcId after $cursor, clamping either batch to the other's horizon when full.
     *
     * @param array<string, array{id: int, gamets: int, gametm: int}> $cursor
     * @return array{events: list<array<string, mixed>>, diaries: list<array<string, mixed>>}
     */
    public static function inputsAfter(string $playthroughId, int $npcId, array $cursor, ?object $db = null): array
    {
        $dao = NpcSentimentDao::current($db);
        $event = $cursor['event'];
        $diary = $cursor['diary'];
        $events = $dao->findSentimentSources(
            $playthroughId,
            $npcId,
            (int) $event['gamets'],
            (int) ($event['gametm'] ?? 0),
            (int) $event['id'],
            self::EVENT_BATCH
        );
        $diaries = $dao->findWrittenDiariesAfter(
            $playthroughId,
            $npcId,
            (int) $diary['gamets'],
            (int) ($diary['gametm'] ?? 0),
            (int) $diary['id'],
            self::DIARY_BATCH
        );
        $until = static fn (array $rows, array $limit): array => array_values(array_filter(
            $rows,
            static fn (array $row): bool => [(int) $row['gamets'], (int) ($row['gametm'] ?? 0)] <= [(int) $limit['gamets'], (int) ($limit['gametm'] ?? 0)]
        ));
        if (count($events) === self::EVENT_BATCH) {
            $diaries = $until($diaries, $events[array_key_last($events)]);
        }
        if (count($diaries) === self::DIARY_BATCH) {
            $events = $until($events, $diaries[array_key_last($diaries)]);
        }

        return ['events' => $events, 'diaries' => $diaries];
    }

    /**
     * Evaluates the next items of one NPC and appends a new snapshot.
     */
    private function runUnit(
        string $playthroughId,
        int $npcId,
        SentimentEvaluator $evaluator,
        ConfigManager $config,
        int $limit,
        object $db
    ): bool {
        $snapshot = NpcSentiment::latestTowardPlayer($playthroughId, $npcId, $db);
        $fresh = $snapshot === null;
        $state = $snapshot['state'] ?? SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId, $db));
        $input = self::inputsAfter($playthroughId, $npcId, $state['cursor'], $db);
        $parameters = SentimentParameters::forNpc($config, $npcId, $db);
        $items = $this->itemsOf($playthroughId, $npcId, $input, $config, $db, $names);

        // Store a backfill start snapshot immediately even if nothing follows yet, pinning the anchor.
        if ($items === [] && !($fresh && is_array($state['start'] ?? null))) {
            return false;
        }
        $state = self::evaluate(new SentimentEngine($evaluator, $parameters), $evaluator, $state, $items, $names['npc'], $names['player'], $limit);
        $next = self::snapshotOf($playthroughId, $npcId, $state, $parameters);
        if ($next['cursor_event_id'] === null && $next['cursor_diary_id'] === null) {
            return false;
        }
        NpcSentiment::append($next, $db);

        return true;
    }

    /**
     * Advances a pending recalculation job; replaces snapshots and deletes the job when caught up.
     */
    private function runJob(
        string $playthroughId,
        int $npcId,
        SentimentEvaluator $evaluator,
        ConfigManager $config,
        int $limit,
        object $db
    ): bool {
        $job = NpcSentimentRecalculation::findTowardPlayer($playthroughId, $npcId, $db);
        if ($job === null) {
            return false;
        }
        $state = $job['state'];
        $cursor = $state['cursor'] ?? null;
        $lost = !is_array($cursor)
            || ((int) ($cursor['event']['id'] ?? 0) > 0 && $job['cursor_event_id'] === null)
            || ((int) ($cursor['diary']['id'] ?? 0) > 0 && $job['cursor_diary_id'] === null);
        if ($lost) {
            $start = is_array($state['start'] ?? null)
                ? NpcSentimentDao::current($db)->findLatestEventAtOrBefore($playthroughId, (int) $state['start']['gamets'])
                : null;
            $state = SentimentEngine::initialState($start);
        }

        $input = self::inputsAfter($playthroughId, $npcId, $state['cursor'], $db);
        $parameters = SentimentParameters::forNpc($config, $npcId, $db);
        $items = $this->itemsOf($playthroughId, $npcId, $input, $config, $db, $names);
        $requestsBefore = $evaluator->requests;
        $engine = new SentimentEngine($evaluator, $parameters);
        $state = self::evaluate($engine, $evaluator, $state, $items, $names['npc'], $names['player'], $limit, $complete);

        $caughtUp = $items === [] || ($complete && count($input['events']) < self::EVENT_BATCH && count($input['diaries']) < self::DIARY_BATCH);
        $jobId = (int) $job['id'];
        $nextCursor = $state['cursor'];
        $eventId = (int) $nextCursor['event']['id'] > 0 ? (int) $nextCursor['event']['id'] : null;
        $diaryId = (int) $nextCursor['diary']['id'] > 0 ? (int) $nextCursor['diary']['id'] : null;

        if ($caughtUp) {
            $finalSnapshot = ($eventId === null && $diaryId === null)
                ? null
                : self::snapshotOf($playthroughId, $npcId, $state, $parameters);

            return $this->finishJob($jobId, $finalSnapshot, $db);
        }

        $spent = $evaluator->requests - $requestsBefore;

        return NpcSentimentRecalculation::advance($jobId, $state, $eventId, $diaryId, $engine->evaluations, $spent, $db);
    }

    /**
     * Ends a recalculation job atomically: deletes the job first and only replaces the pair's snapshots when the job
     * still existed. A job cancelled or re-queued meanwhile is already gone, so this pass changes nothing (returns false).
     *
     * @param array<string, mixed>|null $snapshot
     */
    private function finishJob(int $jobId, ?array $snapshot, object $db): bool
    {
        $conn = Database::getEntityManager()->getConnection();
        $work = static function () use ($conn, $jobId, $snapshot, $db): bool {
            if ($conn->executeStatement('DELETE FROM public.core_npc_sentiment_recalculation WHERE id = ?', [$jobId]) === 0) {
                return false;
            }
            if ($snapshot !== null) {
                NpcSentimentDao::current($db)->replaceInTransaction($snapshot);
            }

            return true;
        };

        $driver = $conn->getDriver();
        if ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver) {
            $session = $driver->session();
            if (method_exists($session, 'withManagementTransaction')) {
                return (bool) $session->withManagementTransaction($work);
            }
            $conn->executeStatement('BEGIN');
            try {
                $committed = $work();
                $conn->executeStatement('COMMIT');

                return $committed;
            } catch (Throwable $error) {
                try {
                    $conn->executeStatement('ROLLBACK');
                } catch (Throwable) {
                }
                throw $error;
            }
        }

        return (bool) $conn->transactional($work);
    }

    /**
     * @param array{events: list<array<string, mixed>>, diaries: list<array<string, mixed>>} $input
     * @param array{npc: string, player: string}|null $names
     * @return list<array<string, mixed>>
     */
    private function itemsOf(
        string $playthroughId,
        int $npcId,
        array $input,
        ConfigManager $config,
        object $db,
        ?array &$names
    ): array {
        $npc = NpcSentimentDao::current($db)->findNpc($npcId);
        $npcName = $npc['npc_name'] ?? "NPC #{$npcId}";
        $player = SentimentManager::playerNamesFor($playthroughId, $config, $db);
        $names = ['npc' => $npcName, 'player' => $player['display']];

        return (new SentimentSources($npcId, $npcName, $player['display'], $player['match'], $npc['actor_identity_id'] ?? null))
            ->items($input['events'], $input['diaries'], ($this->clock ?? time(...))());
    }

    /**
     * Returns enabled NPCs with unread events or diaries, ordered least-recently-advanced first (round-robin).
     *
     * @param list<int> $skip NPCs with pending recalculation jobs.
     * @return list<int>
     */
    private function pending(string $playthroughId, ConfigManager $config, array $skip, object $db): array
    {
        $dao = NpcSentimentDao::current($db);
        $candidates = array_values(array_unique([
            ...$dao->findPlayerConversationPartners($playthroughId, self::CANDIDATE_SCAN),
            ...NpcSentiment::sourcesTowardPlayer($playthroughId, $db),
        ]));
        $pending = [];
        foreach ($candidates as $npcId) {
            if (in_array($npcId, $skip, true) || !SentimentManager::enabledFor($config, $npcId, $db)) {
                continue;
            }
            $latest = NpcSentiment::latestTowardPlayer($playthroughId, $npcId, $db);
            $state = $latest['state'] ?? SentimentEngine::initialState();
            $event = $state['cursor']['event'];
            $diary = $state['cursor']['diary'];
            if ($dao->findSentimentSources($playthroughId, $npcId, (int) $event['gamets'], (int) ($event['gametm'] ?? 0), (int) $event['id'], 1) !== []
                || $dao->findWrittenDiariesAfter($playthroughId, $npcId, (int) $diary['gamets'], (int) ($diary['gametm'] ?? 0), (int) $diary['id'], 1) !== []) {
                $pending[$npcId] = (int) ($latest['id'] ?? 0);
            }
        }
        uksort($pending, static fn (int $a, int $b): int => [$pending[$a], $a] <=> [$pending[$b], $b]);

        return array_keys($pending);
    }

    private function activePlaythroughId(object $db): ?string
    {
        if (isset($this->options['playthrough']) && is_string($this->options['playthrough']) && trim($this->options['playthrough']) !== '') {
            return trim($this->options['playthrough']);
        }

        return NpcSentimentDao::current($db)->activePlaythroughId();
    }

    private function config(object $db): ConfigManager
    {
        return $this->config ?? ConfigManager::forSession($db);
    }

    private function db(): object
    {
        if ($this->db !== null) {
            return $this->db;
        }
        if ($this->runtime !== null) {
            $this->db = ($this->runtime)();
            Database::boot($this->db);

            return $this->db;
        }
        $existing = \Synth\Bootstrap::db();
        if (is_object($existing)) {
            $this->db = $existing;
            Database::boot($this->db);

            return $this->db;
        }
        $enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        \Synth\Bootstrap::set('ENGINE_ROOT', $enginePath);
        require_once $enginePath . 'lib/runtime_bootstrap.php';
        \synthRuntimeBootstrap($enginePath, [
            'throw_db_connection_errors' => true,
            'load_general_settings' => true,
            'load_stt_connector' => false,
        ]);
        \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
        $this->db = \Synth\Bootstrap::db();
        Database::boot($this->db);

        return $this->db;
    }
}

<?php

/**
 * The optional rumor judge: asks the decision model two closed questions for each new World Knowledge rumor:
 * 1) whether ordinary people in the Commonwealth would spread it (`spread` or `none`);
 * 2) how far and how long it should travel (`minor`, `notable`, `major`, or `legendary`).
 *
 * Each unit reads up to HAPPENINGS_PER_CALL undecided rumors of the sole active load with no transaction open, asks
 * the Decision connector (CORE_CONNECTOR_DECISION / CORE_CONNECTOR_SMALL, falling back to CORE_CONNECTOR_TWO_STEP),
 * and writes verdicts inside one load-fenced transaction:
 * - `spread`: updates `judge = 'spread'`, adjusts `severity`, `expires_gamets`, `spread`, and `spread_tags` when
 *   judged severity passes the 0.5 confidence floor; below 0.5 (or tied) falls back to score-based severity.
 * - `none`: sets `judge = 'none'`, `severity = 'minor'`, `suppressed = true`, trims `expires_gamets` to minor
 *   lifetime, and clears `spread` / `spread_tags`.
 * - The copy of a death on its place (renew key of the death with `:place`) is never asked about: it takes the death's verdict.
 * - Provider failure: leaves rumors younger than RETRY_SECONDS (600s / 10 min) undecided for the next run; rumors at
 *   or past the 10-minute retry window are auto-published by their score severity without calling the model.
 *
 * Rumor retirement rides this worker with no model call: when WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS > 0, each unit
 * first deletes up to RETIRE_BATCH expired facts older than that many game days past expiry, skipping legendary
 * rumors whenever WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE is enabled.
 */
declare(strict_types=1);

namespace Synth\Workers\RumorJudge;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Synth\Core\DbManager\Dao\TimelineStateDao;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\WorldKnowledgeGameplay;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;
use Synth\Managers\DecisionManager\DecisionRoute;
use Synth\Managers\DecisionManager\TypedChoice;
use Synth\Managers\WorldKnowledgeManager\GameplayKnowledge;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;
use Synth\Managers\WorldKnowledgeManager\RumorSeverity;
use Synth\Managers\WorldKnowledgeManager\RumorSubject;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeGameplaySettings;
use Synth\Workers\RuntimeWorker;
use Throwable;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Native/worldknowledge_topic.php';

final class RumorJudgeWorker extends RuntimeWorker
{
    public const NAME = 'rumor-judge';
    public const SETTING = 'WORLDKNOWLEDGE_RUMOR_JUDGE';
    public const RETIRE_SETTING = 'WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS';

    private const PURPOSE = 'worldknowledge.rumor_judge';
    public const HAPPENINGS_PER_CALL = 6;
    public const TIMEOUT_SECONDS = 8.0;
    public const RETRY_SECONDS = 600;
    public const CONFIDENCE_FLOOR = 0.5;
    private const MAX_TEXT = 400;
    private const RETIRE_BATCH = 200;

    public const SPREAD = 'spread';
    public const NONE = 'none';

    /**
     * @param (Closure(): object)|null $runtime Replaces the runtime boot; used by tests.
     * @param array<string, string|true> $options Command-line options; none used.
     * @param (Closure(string, array<string, array{instructions: string, criteria: array<string, string>}>, float): array<string, array<string, float|int>>)|null $decide
     *        Replaces the decision model call in tests.
     * @param WorldKnowledgeGameplaySettings|null $settings Replaces global settings lookup in tests.
     */
    public function __construct(
        ?Closure $runtime = null,
        array $options = [],
        private readonly ?Closure $decide = null,
        private readonly ?WorldKnowledgeGameplaySettings $settings = null,
    ) {
        parent::__construct($runtime, $options);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Asks the Decision model whether new World Knowledge rumors would spread and what severity they carry '
            . '(2-question closed choice with 0.5 confidence floor and 10-minute retry fallback), and retires long-expired rumors.';
    }

    protected function countPending(object $db): int
    {
        $settings = $this->resolvedSettings();
        $retireDays = $settings->severity->retireAfterDays;
        $judgeReady = $this->isJudgeReady($settings);
        if (!$judgeReady && $retireDays <= 0) {
            return 0;
        }
        $load = WorldKnowledgeGameplay::rumorScanLoad();
        if ($load === null) {
            return 0;
        }
        $em = $this->entityManager($db);
        $connection = $em->getConnection();
        if ($retireDays > 0 && self::hasRetirableFacts($connection, $load, $retireDays, $settings->severity->legendaryLore)) {
            return 1;
        }
        if ($judgeReady && self::fetchUnjudgedRumors($connection, $load, 1) !== []) {
            return 1;
        }

        return 0;
    }

    protected function runUnit(object $db): int
    {
        $settings = $this->resolvedSettings();
        $em = $this->entityManager($db);
        $connection = $em->getConnection();

        $retireDays = $settings->severity->retireAfterDays;
        if ($retireDays > 0) {
            $retireLoad = WorldKnowledgeGameplay::rumorScanLoad();
            if ($retireLoad !== null) {
                $retired = self::retireExpiredFacts($em, $retireLoad, $retireDays, $settings->severity->legendaryLore, self::RETIRE_BATCH);
                if ($retired !== null && $retired > 0) {
                    self::logInfo('[' . self::NAME . '] ' . $retired . ' rumors retired.');

                    return 1;
                }
            }
        }

        if (!$this->isJudgeReady($settings)) {
            return 0;
        }

        $load = WorldKnowledgeGameplay::rumorScanLoad();
        if ($load === null) {
            return 0;
        }

        $rumors = self::fetchUnjudgedRumors($connection, $load, self::HAPPENINGS_PER_CALL);
        if ($rumors === []) {
            return 0;
        }

        $decider = $settings->rumors ? $this->buildDecider() : null;
        $verdicts = [];
        $ask = [];
        foreach ($rumors as $rumor) {
            if ($decider === null) {
                $verdicts[$rumor['id']] = self::byScore($rumor, 'off');
            } elseif ($rumor['age_seconds'] >= self::RETRY_SECONDS) {
                $verdicts[$rumor['id']] = self::byScore($rumor, 'retry_window');
            } else {
                $ask[] = $rumor;
            }
        }

        $failure = null;
        if ($ask !== []) {
            $player = trim((string) preg_replace('/[\p{C}]+/u', ' ', $load['player'])) ?: 'the Sole Survivor';
            try {
                [$stateJson, $questions, $timeoutSeconds] = self::questions($ask, $player);
                $answers = $decider($stateJson, $questions, $timeoutSeconds);
                $verdicts += self::fromAnswers($ask, $answers);
            } catch (\SYNTHProtocolCancelled $cancelled) {
                throw $cancelled;
            } catch (Throwable $exception) {
                // Leave fresh rumors undecided so they retry on later runs until RETRY_SECONDS elapses.
                self::logWarn('[' . self::NAME . '] The rumor judge could not be asked (' . $exception::class . '); retrying later.');
                $failure = $exception;
            }
        }

        if ($verdicts !== []) {
            $judged = self::storeVerdicts($em, $load, $rumors, $verdicts, $settings);
            $suppressed = count(array_filter($verdicts, static fn (array $v): bool => !$v['keep']));
            self::logInfo('[' . self::NAME . '] ' . ($judged === null
                ? 'load changed, ' . count($verdicts) . ' verdicts dropped.'
                : $judged . ' rumors judged, ' . $suppressed . ' suppressed.'));

            return $judged === null ? 0 : 1;
        }

        if ($failure !== null) {
            throw $failure;
        }

        return 0;
    }

    /**
     * Builds the 2-question decision batch payload for the given rumors: state JSON, questions (`h<n>_spread` and
     * `h<n>_size`), and timeout in seconds.
     *
     * @param list<array<string, mixed>> $rumors
     * @return array{0: string, 1: array<string, array{instructions: string, criteria: array<string, string>}>, 2: float}
     */
    public static function questions(array $rumors, string $playerName = 'the Sole Survivor'): array
    {
        $news = [];
        $questions = [];
        foreach (array_values($rumors) as $index => $rumor) {
            $id = 'h' . ($index + 1);
            $text = str_replace(GameplayKnowledge::PLAYER, $playerName, (string) ($rumor['fact_text'] ?? ''));
            $place = self::extractPlace($rumor);
            $audience = is_array($rumor['audience_tags'] ?? null) ? $rumor['audience_tags'] : [];
            $news[] = [
                'id' => $id,
                'news' => mb_substr($text, 0, self::MAX_TEXT, 'UTF-8'),
                'kind' => (string) ($rumor['rule'] ?? 'rumor'),
                'place' => $place !== '' ? $place : null,
                'witnesses' => count($audience),
            ];
            $questions[$id . '_spread'] = [
                'instructions' => "News {$id}: would ordinary people in the Commonwealth pass this on to others?",
                'criteria' => [
                    self::SPREAD => 'Remarkable enough that people who hear of it tell others: a killing, a crime against someone known, a feat, a disaster or a scandal.',
                    self::NONE => 'Not worth repeating: routine, private, unremarkable or unbelievable.',
                ],
            ];
            $questions[$id . '_size'] = [
                'instructions' => "News {$id}: how far and how long would word of it travel?",
                'criteria' => [
                    RumorSeverity::MINOR => 'Only those who saw it care; forgotten in a day or two.',
                    RumorSeverity::NOTABLE => 'The talk of the local settlement or area for about a week.',
                    RumorSeverity::MAJOR => 'Talked about across the region and nearby settlements for about a month.',
                    RumorSeverity::LEGENDARY => 'Known across the Commonwealth, Far Harbor, and Nuka-World for months, such as a faction leader falling or a major triumph.',
                ],
            ];
        }
        $state = json_encode(
            ['setting' => 'Commonwealth', 'news' => $news],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return [$state, $questions, self::TIMEOUT_SECONDS];
    }

    /**
     * Turns 2-question decision answers into one verdict per rumor ID.
     * - `none` (>= 0.5 floor, no tie): suppress (`keep = false`, `judge = 'none'`, `severity = 'minor'`).
     * - `spread` (>= 0.5 floor, no tie): keep (`judge = 'spread'`), adopting judged severity if it passes the 0.5 floor,
     *   otherwise falling back to the score-based severity.
     * - unsure spread (< 0.5 floor, tied, or missing): keep (`judge = 'spread'`) with score-based severity.
     *
     * @param list<array<string, mixed>> $rumors
     * @param array<string, array<string, float|int>> $answers
     * @return array<int, array{keep: bool, judge: string, severity: string, source: string, confidence: ?float, judged_size: ?string}>
     */
    public static function fromAnswers(array $rumors, array $answers): array
    {
        $verdicts = [];
        foreach (array_values($rumors) as $index => $rumor) {
            $id = 'h' . ($index + 1);
            $spreadWeights = is_array($answers[$id . '_spread'] ?? null) ? $answers[$id . '_spread'] : [];
            $sizeWeights = is_array($answers[$id . '_size'] ?? null) ? $answers[$id . '_size'] : [];
            $ruleSeverity = self::ruleSeverity($rumor);

            $chosenSpread = self::winner($spreadWeights, self::CONFIDENCE_FLOOR);
            $chosenSize = self::winner($sizeWeights, self::CONFIDENCE_FLOOR);
            $totalSpread = self::positiveSum($spreadWeights);
            $confidence = $chosenSpread !== null && $totalSpread > 0.0
                ? round(((float) $spreadWeights[$chosenSpread]) / $totalSpread, 3)
                : null;

            $verdicts[(int) $rumor['id']] = match ($chosenSpread) {
                self::NONE => [
                    'keep' => false,
                    'judge' => self::NONE,
                    'severity' => RumorSeverity::MINOR,
                    'source' => 'model',
                    'confidence' => $confidence,
                    'judged_size' => $chosenSize,
                ],
                self::SPREAD => [
                    'keep' => true,
                    'judge' => self::SPREAD,
                    'severity' => RumorSeverity::isSeverity($chosenSize) ? $chosenSize : $ruleSeverity,
                    'source' => 'model',
                    'confidence' => $confidence,
                    'judged_size' => $chosenSize,
                ],
                default => [
                    'keep' => true,
                    'judge' => self::SPREAD,
                    'severity' => $ruleSeverity,
                    'source' => 'model',
                    'confidence' => $confidence,
                    'judged_size' => $chosenSize,
                ],
            };
        }

        return $verdicts;
    }

    /**
     * Returns the winning option key when its share of positive weights reaches $confidenceFloor and no other option
     * ties for top place; null otherwise.
     *
     * @param array<string, mixed> $weights
     */
    public static function winner(array $weights, float $confidenceFloor = self::CONFIDENCE_FLOOR): ?string
    {
        $positive = [];
        $total = 0.0;
        foreach ($weights as $key => $value) {
            if (!is_string($key) || !(is_int($value) || is_float($value))) {
                continue;
            }
            $weight = (float) $value;
            if (!is_finite($weight) || $weight <= 0.0) {
                continue;
            }
            $positive[$key] = $weight;
            $total += $weight;
        }
        if ($positive === [] || $total <= 0.0) {
            return null;
        }
        arsort($positive, SORT_NUMERIC);
        $keys = array_keys($positive);
        $topKey = $keys[0];
        $topWeight = $positive[$topKey];
        if (count($keys) > 1 && $positive[$keys[1]] === $topWeight) {
            return null;
        }

        return ($topWeight / $total) >= $confidenceFloor ? $topKey : null;
    }

    /**
     * Builds a score-based fallback verdict (used when the 10-minute retry window expires or rumors/judge are off).
     *
     * @param array<string, mixed> $rumor
     * @return array{keep: bool, judge: string, severity: string, source: string, confidence: ?float, judged_size: ?string}
     */
    public static function byScore(array $rumor, string $reason): array
    {
        return [
            'keep' => true,
            'judge' => self::SPREAD,
            'severity' => self::ruleSeverity($rumor),
            'source' => 'score:' . $reason,
            'confidence' => null,
            'judged_size' => null,
        ];
    }

    /**
     * Returns the rule-assigned severity on a rumor row, defaulting to minor.
     *
     * @param array<string, mixed> $rumor
     */
    public static function ruleSeverity(array $rumor): string
    {
        $severity = $rumor['severity'] ?? null;

        return RumorSeverity::isSeverity($severity) ? (string) $severity : RumorSeverity::MINOR;
    }

    private function resolvedSettings(): WorldKnowledgeGameplaySettings
    {
        return $this->settings ?? WorldKnowledgeGameplaySettings::load();
    }

    private function isJudgeReady(WorldKnowledgeGameplaySettings $settings): bool
    {
        if (!$settings->enabled || !$settings->rumorJudge) {
            return false;
        }
        if ($this->decide !== null) {
            return true;
        }

        return $this->resolveConnectorId() > 0;
    }

    private function resolveConnectorId(): int
    {
        if (!DecisionRoute::enabled()) {
            return 0;
        }
        $connectorId = DecisionRoute::connector();
        if ($connectorId > 0) {
            return $connectorId;
        }

        return DecisionRoute::chat('CORE_CONNECTOR_TWO_STEP');
    }

    /**
     * Builds one ChoiceQuestion from a rumor-judge question specification, mapping a reserved "none" criterion onto
     * ChoiceQuestion's native allowNone / noneDescription parameters instead of listing "none" as an option ID.
     *
     * @param array{instructions: string, criteria: array<string, string>} $spec
     * @param array<string, mixed> $context
     */
    public static function buildChoiceQuestion(
        string $questionKey,
        array $spec,
        array $context,
        int $timeoutMs,
        ?Closure $cancelWhen = null,
    ): ChoiceQuestion {
        $allowNone = array_key_exists(ChoiceQuestion::NONE, $spec['criteria']);
        $noneDescription = $allowNone ? (string) $spec['criteria'][ChoiceQuestion::NONE] : null;
        $options = [];
        foreach ($spec['criteria'] as $optionId => $description) {
            if ((string) $optionId === ChoiceQuestion::NONE) {
                continue;
            }
            $options[] = ['id' => (string) $optionId, 'description' => (string) $description];
        }

        return new ChoiceQuestion(
            purpose: self::PURPOSE,
            instruction: $spec['instructions'],
            context: $context,
            options: $options,
            fallback: $options[0]['id'] ?? ChoiceQuestion::NONE,
            allowNone: $allowNone,
            timeoutMs: $timeoutMs,
            confidenceFloor: self::CONFIDENCE_FLOOR,
            cancelWhen: $cancelWhen,
            floorMode: ChoiceQuestion::FLOOR_PROBABILITY,
            questionId: $questionKey,
            noneDescription: $noneDescription,
        );
    }

    /**
     * Wraps a TypedChoice service (or lazy factory) as a 2-question decider closure. Throws RuntimeException on
     * non-model fallback reasons so fresh rumors defer cleanly into the 10-minute retry window, and skips asking
     * h<n>_size whenever h<n>_spread already decided "none".
     *
     * @param TypedChoice|(Closure(): TypedChoice) $service
     * @param (Closure(): bool)|null $cancelWhen Optional cancellation check forwarded to ChoiceQuestion.
     * @return Closure(string, array<string, array{instructions: string, criteria: array<string, string>}>, float): array<string, array<string, float|int>>
     */
    public static function deciderForChoice(TypedChoice|Closure $service, ?Closure $cancelWhen = null): Closure
    {
        return static function (string $stateJson, array $questions, float $seconds) use ($service, $cancelWhen): array {
            $context = json_decode($stateJson, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($context)) {
                $context = [];
            }
            $resolvedService = $service instanceof Closure ? $service() : $service;
            $timeoutMs = max(ChoiceQuestion::MIN_TIMEOUT_MS, min(ChoiceQuestion::MAX_TIMEOUT_MS, (int) round($seconds * 1000)));
            $answers = [];
            foreach ($questions as $questionKey => $spec) {
                $key = (string) $questionKey;
                if (str_ends_with($key, '_size')) {
                    $spreadKey = substr($key, 0, -5) . '_spread';
                    if (isset($answers[$spreadKey]) && self::winner($answers[$spreadKey], self::CONFIDENCE_FLOOR) === self::NONE) {
                        continue;
                    }
                }
                $question = self::buildChoiceQuestion($key, $spec, $context, $timeoutMs, $cancelWhen);
                $result = $resolvedService->choose($question);
                if (in_array($result->reason, [
                    ChoiceResult::REASON_CALL_FAILED,
                    ChoiceResult::REASON_TIMEOUT,
                    ChoiceResult::REASON_INVALID_ANSWER,
                    ChoiceResult::REASON_NO_CONNECTOR,
                    ChoiceResult::REASON_DISABLED,
                    ChoiceResult::REASON_CANCELLED,
                ], true)) {
                    throw new RuntimeException($result->detail ?? $result->reason);
                }
                if ($result->isFromModel() || $result->reason === ChoiceResult::REASON_LOW_CONFIDENCE) {
                    $weights = [];
                    foreach ($result->options as $entry) {
                        $weights[$entry['id']] = $entry['probability'];
                    }
                    $answers[$key] = $weights;
                } else {
                    $answers[$key] = [];
                }
            }

            return $answers;
        };
    }

    /**
     * Returns the injected test decider or a TypedChoice-backed 2-question decider over the configured Decision
     * connector; null if no connector is configured.
     *
     * @return (Closure(string, array<string, array{instructions: string, criteria: array<string, string>}>, float): array<string, array<string, float|int>>)|null
     */
    private function buildDecider(): ?Closure
    {
        if ($this->decide !== null) {
            return $this->decide;
        }
        $connectorId = $this->resolveConnectorId();
        if ($connectorId <= 0) {
            return null;
        }

        return self::deciderForChoice(static fn (): TypedChoice => DecisionRoute::choice($connectorId, self::CONFIDENCE_FLOOR));
    }

    private function entityManager(object $db): EntityManagerInterface
    {
        try {
            return \Synth\Core\DbManager\Database::getEntityManager();
        } catch (\LogicException) {
            return EntityManagerFactory::forSharedSession($db);
        }
    }

    /**
     * Reads up to $limit undecided game rumors (including minor so the judge can upgrade severity) with real-time age
     * in seconds for the 10-minute retry-window fallback.
     *
     * @param array{playthrough_id: string, gamets: int} $load
     * @return list<array<string, mixed>>
     */
    private static function fetchUnjudgedRumors(Connection $connection, array $load, int $limit): array
    {
        $rows = $connection->fetchAllAssociative(
            "SELECT id, rule, severity, score, fact_text, subject_tag, subject_name, gamets, expires_gamets, renewed_gamets,
                    renew_key, array_to_json(audience_tags) AS audience_json, spread::text AS spread_json,
                    EXTRACT(EPOCH FROM (now() - created_at))::double precision AS age_seconds
               FROM public.core_worldknowledge_fact
              WHERE playthrough_id = ?
                AND NOT suppressed
                AND source = 'game'
                AND judge IS NULL
                AND severity IS NOT NULL
                AND (renew_key IS NULL OR renew_key NOT LIKE 'actor-death:%:place')
                AND gamets <= ?
                AND (expires_gamets IS NULL OR expires_gamets >= ?)
              ORDER BY gamets DESC, id DESC
              LIMIT " . max(1, $limit),
            [$load['playthrough_id'], $load['gamets'], $load['gamets']]
        );

        return array_map(static function (array $row): array {
            $audience = json_decode((string) ($row['audience_json'] ?? '[]'), true);
            $spread = json_decode((string) ($row['spread_json'] ?? '[]'), true);

            return [
                'id' => (int) $row['id'],
                'rule' => (string) $row['rule'],
                'severity' => (string) $row['severity'],
                'score' => $row['score'] === null ? null : (int) $row['score'],
                'fact_text' => (string) $row['fact_text'],
                'subject_tag' => (string) $row['subject_tag'],
                'subject_name' => (string) $row['subject_name'],
                'gamets' => (int) $row['gamets'],
                'expires_gamets' => $row['expires_gamets'] === null ? null : (int) $row['expires_gamets'],
                'renewed_gamets' => $row['renewed_gamets'] === null ? null : (int) $row['renewed_gamets'],
                'renew_key' => $row['renew_key'] === null ? null : (string) $row['renew_key'],
                'audience_tags' => is_array($audience) ? array_values(array_filter($audience, 'is_string')) : [],
                'spread' => is_array($spread) ? array_values(array_filter($spread, 'is_array')) : [],
                'age_seconds' => max(0.0, (float) ($row['age_seconds'] ?? 0.0)),
            ];
        }, $rows);
    }

    /**
     * Persists judged verdicts (judge, judge_confidence, severity, expires_gamets, suppressed, spread, spread_tags) inside a single
     * load-fenced transaction. Returns the number of updated rows, or null if the active load changed.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, gamets: int, worldspace?: string, load_key?: string} $load
     * @param list<array<string, mixed>> $rumors
     * @param array<int, array{keep: bool, judge: string, severity: string, source: string, confidence: ?float, judged_size: ?string}> $verdicts
     */
    private static function storeVerdicts(
        EntityManagerInterface $em,
        array $load,
        array $rumors,
        array $verdicts,
        WorldKnowledgeGameplaySettings $settings,
    ): ?int {
        $connection = $em->getConnection();
        $byId = [];
        foreach ($rumors as $rumor) {
            $byId[(int) $rumor['id']] = $rumor;
        }

        return TimelineStateDao::using($em)->editWorld(
            $load['playthrough_id'],
            static function () use ($connection, $load, $byId, $verdicts, $settings): ?int {
                if (!self::loadHeld($connection, $load)) {
                    return null;
                }
                $severityTable = $settings->severity;
                $dayTicks = GameplayKnowledge::GAMETS_PER_DAY;
                $judged = 0;

                foreach ($verdicts as $id => $verdict) {
                    $rumor = $byId[$id] ?? null;
                    if ($rumor === null) {
                        continue;
                    }
                    $gamets = (int) $rumor['gamets'];
                    $renewed = (int) ($rumor['renewed_gamets'] ?? 0);
                    $baseGamets = max($gamets, ($renewed > 0 && $renewed <= $load['gamets']) ? $renewed : 0);
                    $expiresGamets = $baseGamets > 0
                        ? $baseGamets + $severityTable->lifetime($verdict['severity']) * $dayTicks
                        : null;

                    if (!$verdict['keep']) {
                        $spread = [];
                        $spreadTags = [];
                        $suppressed = true;
                    } else {
                        $suppressed = false;
                        $originalSeverity = self::ruleSeverity($rumor);
                        if ($verdict['severity'] !== $originalSeverity) {
                            $place = self::extractPlace($rumor);
                            $regions = self::extractRegions($rumor, (string) ($load['worldspace'] ?? ''));
                            // Only these rules can be about a person, whose factions hear of it.
                            $factions = in_array($rumor['rule'], ['death', 'crime', 'rumor'], true)
                                && $rumor['subject_tag'] !== GameplayLearning::PLAYER_TAG
                                ? RumorSubject::npc(null, $load['playthrough_id'], $rumor['subject_tag'], $rumor['subject_name'])['factions']
                                : [];
                            $spread = $severityTable->spreadFor($verdict['severity'], $gamets, $place, $regions, $settings->rumorDays, $factions);
                            $spread = self::capSpreadTags($spread);
                        } else {
                            $spread = is_array($rumor['spread'] ?? null) ? $rumor['spread'] : [];
                        }
                        $spreadTags = self::flattenSpreadTags($spread);
                    }

                    $judged += min(1, (int) $connection->executeStatement(
                        'UPDATE public.core_worldknowledge_fact
                            SET judge = ?,
                                judge_confidence = ?,
                                severity = ?,
                                expires_gamets = ?,
                                suppressed = CAST(? AS boolean),
                                spread = CAST(? AS jsonb),
                                spread_tags = CAST(? AS text[])
                          WHERE (id = ? OR renew_key = ?)
                            AND playthrough_id = ?
                            AND NOT suppressed
                            AND judge IS NULL',
                        [
                            $verdict['judge'],
                            $verdict['confidence'],
                            $verdict['severity'],
                            $expiresGamets,
                            $suppressed ? 'true' : 'false',
                            json_encode($spread, JSON_THROW_ON_ERROR),
                            self::textArray($spreadTags),
                            $id,
                            str_starts_with((string) $rumor['renew_key'], 'actor-death:') ? $rumor['renew_key'] . ':place' : null,
                            $load['playthrough_id'],
                        ]
                    ));
                }

                return $judged;
            }
        );
    }

    /**
     * @param array{playthrough_id: string, gamets: int} $load
     */
    private static function hasRetirableFacts(Connection $connection, array $load, int $days, bool $legendaryLore): bool
    {
        $cutoff = $load['gamets'] - $days * GameplayKnowledge::GAMETS_PER_DAY;
        $sql = 'SELECT 1 FROM public.core_worldknowledge_fact WHERE playthrough_id = ? AND expires_gamets < ?';
        if ($legendaryLore) {
            $sql .= " AND severity IS DISTINCT FROM 'legendary'";
        }
        $sql .= ' LIMIT 1';

        return $connection->fetchOne($sql, [$load['playthrough_id'], $cutoff]) !== false;
    }

    /**
     * @param array{session_id: string, generation: int, playthrough_id: string, gamets: int, load_key?: string} $load
     */
    private static function retireExpiredFacts(EntityManagerInterface $em, array $load, int $days, bool $legendaryLore, int $limit): ?int
    {
        $connection = $em->getConnection();
        $cutoff = $load['gamets'] - $days * GameplayKnowledge::GAMETS_PER_DAY;

        return TimelineStateDao::using($em)->editWorld(
            $load['playthrough_id'],
            static function () use ($connection, $load, $cutoff, $legendaryLore, $limit): ?int {
                if (!self::loadHeld($connection, $load)) {
                    return null;
                }
                $extra = $legendaryLore ? " AND severity IS DISTINCT FROM 'legendary'" : '';

                return $connection->executeStatement(
                    'DELETE FROM public.core_worldknowledge_fact WHERE id IN (
                        SELECT id FROM public.core_worldknowledge_fact
                         WHERE playthrough_id = ? AND expires_gamets < ?' . $extra . '
                         ORDER BY expires_gamets, id LIMIT ' . max(1, $limit) . ')',
                    [$load['playthrough_id'], $cutoff]
                );
            }
        );
    }

    /**
     * Verifies the active session generation and sole-active invariant under lock.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, load_key?: string} $load
     */
    private static function loadHeld(Connection $connection, array $load): bool
    {
        if ($connection->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            return false;
        }
        $key = $connection->fetchOne(
            "SELECT md5(json_build_array(session_id, active_generation, runtime_variant)::text)
               FROM public.core_runtime_session
              WHERE session_id = ? AND state = 'active' AND active_generation = ? AND playthrough_id = ?
                FOR SHARE",
            [$load['session_id'], $load['generation'], $load['playthrough_id']]
        );
        if ($key === false || (isset($load['load_key']) && $key !== $load['load_key'])) {
            return false;
        }
        $connection->executeStatement('SAVEPOINT synth_rumor_judge_owner');
        try {
            $connection->executeStatement('LOCK TABLE public.core_runtime_session IN SHARE MODE NOWAIT');
        } catch (\Doctrine\DBAL\Exception\DriverException $error) {
            if ($error->getSQLState() !== null && $error->getSQLState() !== '55P03') {
                throw $error;
            }
            $connection->executeStatement('ROLLBACK TO SAVEPOINT synth_rumor_judge_owner');

            return false;
        }
        $connection->executeStatement('RELEASE SAVEPOINT synth_rumor_judge_owner');

        return (int) $connection->fetchOne("SELECT count(*) FROM public.core_runtime_session WHERE state = 'active'") === 1;
    }

    /**
     * Extracts a local place tag from existing spread steps or renew_key when recomputing spread on severity change.
     *
     * @param array<string, mixed> $rumor
     */
    private static function extractPlace(array $rumor): string
    {
        foreach ((array) ($rumor['spread'] ?? []) as $step) {
            foreach ((array) ($step['tags'] ?? []) as $tag) {
                if (is_string($tag) && $tag !== '' && !in_array($tag, RumorSeverity::ALL_REGIONS, true)) {
                    return $tag;
                }
            }
        }
        $renewKey = is_string($rumor['renew_key'] ?? null) ? $rumor['renew_key'] : '';
        if ($renewKey !== '') {
            $parts = explode(':', $renewKey);
            $prefix = $parts[0] ?? '';
            $candidate = match ($prefix) {
                'crime', 'downed', 'feat', 'rumor' => $parts[2] ?? '',
                'cleared', 'group' => $parts[1] ?? '',
                default => '',
            };
            $tag = GameplayKnowledge::tag($candidate);
            if ($tag !== '' && !in_array($tag, RumorSeverity::ALL_REGIONS, true)) {
                return $tag;
            }
        }

        return '';
    }

    /**
     * Extracts region tags from existing spread steps, falling back to the active load's worldspace.
     *
     * @param array<string, mixed> $rumor
     * @return list<string>
     */
    private static function extractRegions(array $rumor, string $worldspace): array
    {
        $regions = [];
        foreach ((array) ($rumor['spread'] ?? []) as $step) {
            foreach ((array) ($step['tags'] ?? []) as $tag) {
                if (is_string($tag) && in_array($tag, RumorSeverity::ALL_REGIONS, true)) {
                    $regions[$tag] = true;
                }
            }
        }
        if ($regions !== []) {
            return array_keys($regions);
        }
        $normalized = array_values(array_filter(
            \synthWorldKnowledgeNormalizeRegionTags($worldspace),
            static fn (string $tag): bool => in_array($tag, RumorSeverity::ALL_REGIONS, true)
        ));

        return $normalized !== [] ? $normalized : ['commonwealth'];
    }

    /**
     * Caps total spread tags across all steps to the 16-tag DB constraint.
     *
     * @param list<array{after: int, tags: list<string>}> $spread
     * @return list<array{after: int, tags: list<string>}>
     */
    private static function capSpreadTags(array $spread): array
    {
        $remaining = 16;
        $result = [];
        foreach ($spread as $step) {
            if ($remaining <= 0) {
                break;
            }
            $tags = array_slice(array_values(array_unique(array_filter(
                $step['tags'],
                static fn (mixed $tag): bool => is_string($tag) && preg_match('/^[a-z0-9_]{1,64}$/D', $tag) === 1
            ))), 0, $remaining);
            if ($tags !== []) {
                $result[] = ['after' => (int) $step['after'], 'tags' => $tags];
                $remaining -= count($tags);
            }
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $spread
     * @return list<string>
     */
    private static function flattenSpreadTags(array $spread): array
    {
        $tags = [];
        foreach ($spread as $step) {
            foreach ((array) ($step['tags'] ?? []) as $tag) {
                if (is_string($tag) && preg_match('/^[a-z0-9_]{1,64}$/D', $tag) === 1) {
                    $tags[$tag] = true;
                }
            }
        }

        return array_slice(array_keys($tags), 0, 16);
    }

    /** @param array<string, mixed> $weights */
    private static function positiveSum(array $weights): float
    {
        $sum = 0.0;
        foreach ($weights as $value) {
            if ((is_int($value) || is_float($value)) && is_finite((float) $value) && (float) $value > 0.0) {
                $sum += (float) $value;
            }
        }

        return $sum;
    }

    /** @param list<string> $tags */
    private static function textArray(array $tags): string
    {
        return '{' . implode(',', $tags) . '}';
    }

    private static function logInfo(string $message): void
    {
        if (class_exists('Logger', false) && method_exists('Logger', 'info')) {
            \Logger::info($message);
        }
    }

    private static function logWarn(string $message): void
    {
        if (class_exists(\Synth\Lib\Logger::class) && method_exists(\Synth\Lib\Logger::class, 'log')) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'RumorJudgeWorker', $message);
        }
    }
}

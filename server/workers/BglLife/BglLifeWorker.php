<?php

/**
 * Gives Background Life roster NPCs an inner life while the player is elsewhere (managers/BglManager/BglInnerLife):
 * a thought each game-time slot, the day's diary entry, and a companion's letter to the player; a driven NPC's run
 * may also answer one action (BglDrive: work, trade, trip, visit). With BGL_CONVERSATIONS on, it writes what two
 * roster NPCs that met said (BglConversation).
 *
 * Combat Encounters (#713):
 * 1. Before new inner-life work on an active unpaused session, resumes any `reserved`, `resolving`, `loot_pending`,
 *    or `applied` (`loot_status = 'available'`) combat encounter bound to that session, re-checking live per-NPC
 *    consent before every game write dispatch (`bgl.encounter.apply`, `bgl.encounter.loot`).
 * 2. When a scheduled roster NPC is recently loaded near the player and has a verified nearby opted-in pair, skips
 *    ordinary away tasks and runs a peace-preferring confrontation check (`attack_npc` optional). If combat is chosen,
 *    resolves the 2-actor story, re-observes the exact 2-actor pair, and reserves the encounter with
 *    `outcome_operation_id` bound deterministically to the final `observation_id` UUID string.
 */
declare(strict_types=1);

namespace Synth\Workers\BglLife;

use Closure;
use Synth\Core\DbManager\Dao\BglCombatEncounterDao;
use Synth\Core\Entities\System\BglCombatEncounter;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\BglManager\BglConversation;
use Synth\Managers\BglManager\BglEncounterAdmission;
use Synth\Managers\BglManager\BglEncounterBroker;
use Synth\Managers\BglManager\BglEncounterResolution;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;
use Synth\Workers\RuntimeWorker;

final class BglLifeWorker extends RuntimeWorker
{
    public const NAME = 'bgl-life';

    private int $runs = 0;

    /** @var array<string, bool> sessions found paused in this process */
    private array $paused = [];

    private ?BglInnerLife $life;

    private ?BglConversation $conversation;

    /** @var (Closure(string, string, array<string, mixed>, int): array<string, mixed>)|null ($sessionId, $method, $params, $timeoutMs) */
    private ?Closure $encounterRpc;

    /** @var (Closure(int, list<array{role: string, content: string}>, string): string)|null */
    private ?Closure $encounterCompletion;

    /** @var (Closure(): list<array{0: string, 1: string}>)|null */
    private ?Closure $gamesProvider;

    /** @var (Closure(string): bool)|null */
    private ?Closure $pauseChecker;

    /** @var (Closure(string, string, string): array{participate: bool, initiate: bool, lethal: bool, loot: bool})|null */
    private ?Closure $consentReader;

    /** @var (Closure(string, string): bool)|null */
    private ?Closure $autoActionsReader;

    public function __construct(
        ?BglInnerLife $life = null,
        ?BglConversation $conversation = null,
        ?Closure $encounterRpc = null,
        ?Closure $encounterCompletion = null,
        ?Closure $gamesProvider = null,
        ?Closure $pauseChecker = null,
        ?Closure $consentReader = null,
        ?Closure $autoActionsReader = null,
    ) {
        $this->life = $life;
        $this->conversation = $conversation;
        $this->encounterRpc = $encounterRpc;
        $this->encounterCompletion = $encounterCompletion;
        $this->gamesProvider = $gamesProvider;
        $this->pauseChecker = $pauseChecker;
        $this->consentReader = $consentReader;
        $this->autoActionsReader = $autoActionsReader;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Background Life: thoughts, diary entries, letters, drive-mode travel/rest/trade actions, combat encounters & loot resolution for opted-in NPCs, private BGL history events, and conversations between NPCs that met (LLM, capped per run and per hour).';
    }

    protected function countPending(object $db): int
    {
        if (!$this->ready()) {
            return 0;
        }
        $due = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            if (BglCombatEncounter::nextResumable(null, $playthroughId, $sessionId) !== null) {
                $due++;
            }
            $nearby = BglInnerLife::nearbyEncounterDue($sessionId, $playthroughId, 1);
            if ($nearby !== null && ($nearby['npcs'] ?? []) !== []) {
                $due++;
            }
            $due += count(BglInnerLife::due($sessionId, $playthroughId, BglInnerLife::npcsPerRun())['npcs'] ?? []);
            $due += BglConversation::enabled() && BglConversation::due($sessionId, $playthroughId) !== null ? 1 : 0;
        }

        return min($due, BglInnerLife::budgetLeft());
    }

    protected function runUnit(object $db): int
    {
        if ($this->runs >= BglInnerLife::npcsPerRun() || !$this->ready()) {
            return 0;
        }
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            if ($this->paused($sessionId)) {
                continue;
            }

            // 1. Resume any reserved/resolving/loot_pending/applied(available) combat encounter on this active session first.
            $resumable = BglCombatEncounter::nextResumable(null, $playthroughId, $sessionId);
            if ($resumable !== null) {
                $this->runs++;
                $outcome = $this->resumeEncounter($playthroughId, $sessionId, $resumable);
                \Logger::info("[bgl-life] combat encounter {$resumable['encounter_key']}: resume {$outcome}.");

                return 1;
            }

            // 2. Scheduled nearby encounter path: skip normal away tasks when a nearby opted-in pair is verified.
            $nearbyDue = BglInnerLife::nearbyEncounterDue($sessionId, $playthroughId, 1);
            $nearbyNpc = $nearbyDue['npcs'][0] ?? null;
            if ($nearbyNpc !== null) {
                $handled = $this->runNearbyEncounterCheck($db, $playthroughId, $nearbyDue['load'], $nearbyDue['slot'], $nearbyDue['schedule'], $nearbyNpc);
                if ($handled) {
                    $this->runs++;

                    return 1;
                }
            }

            // 3. Normal away inner-life & conversations.
            $due = BglInnerLife::due($sessionId, $playthroughId, 1);
            $npc = $due['npcs'][0] ?? null;
            $talk = $npc === null && BglConversation::enabled() ? BglConversation::due($sessionId, $playthroughId) : null;
            if ($npc === null && $talk === null) {
                continue;
            }
            if ($talk !== null) {
                $this->runs++;
                $outcome = $this->conversation()->run($playthroughId, $talk['load'], $talk['encounter']);
                if ($outcome === 'no_connector') {
                    return 0;
                }
                \Logger::info("[bgl-life] {$talk['encounter']['npc_name']} and {$talk['encounter']['other_name']}: conversation {$outcome}.");

                return 1;
            }
            $this->runs++;
            $outcome = $this->life()->run(
                $playthroughId,
                $due['load'],
                $due['slot'],
                $npc,
                static fn (Closure $write): bool => (bool) $db->withManagementTransaction(static fn (): bool => $write()),
                $due['schedule']
            );
            if ($outcome === 'no_connector') {
                return 0;
            }
            $for = isset($npc['request_id']) ? "Run now request {$npc['request_id']}" : "slot {$due['slot']}";
            \Logger::info("[bgl-life] {$npc['npc_name']} ({$npc['npc_form_id']}): {$outcome} for {$for}.");

            return 1;
        }

        return 0;
    }

    /**
     * Resumes one reserved, resolving, loot_pending, or loot-available encounter on the active session.
     *
     * @param array<string, mixed> $encounter
     */
    private function resumeEncounter(string $playthroughId, string $sessionId, array $encounter): string
    {
        $load = BglLife::load(null, $sessionId, $playthroughId);
        if ($load === null || $load['gamets'] <= 0) {
            return 'no_load';
        }
        $ledger = BglCombatEncounterDao::current(null);
        $state = (string) $encounter['state'];
        if (in_array($state, [BglCombatEncounterDao::STATE_RESERVED, BglCombatEncounterDao::STATE_RESOLVING], true)) {
            return $this->resumeEncounterOutcomes($ledger, $playthroughId, $sessionId, $encounter);
        }
        if ($state === BglCombatEncounterDao::STATE_LOOT_PENDING) {
            return $this->resumeEncounterLoot($ledger, $playthroughId, $sessionId, $encounter);
        }
        if ($state === BglCombatEncounterDao::STATE_APPLIED && ($encounter['loot_status'] ?? null) === 'available') {
            return $this->proposeEncounterLoot($ledger, $playthroughId, $sessionId, $load, $encounter);
        }

        return 'skipped';
    }

    /** @param array<string, mixed> $encounter */
    private function resumeEncounterOutcomes(BglCombatEncounterDao $ledger, string $playthroughId, string $sessionId, array $encounter): string
    {
        $forms = array_column($encounter['participants'], 'npc_form_id');
        $bindings = BglInnerLife::encounterBindings($playthroughId, $forms);
        if ($bindings === null) {
            return 'missing_bindings';
        }
        $broker = $this->brokerFor($playthroughId, $sessionId, $forms, $bindings);
        $result = $broker->dispatchOutcomes(
            $ledger,
            $playthroughId,
            $sessionId,
            (string) $encounter['encounter_key'],
            (string) $encounter['outcome_operation_id'],
            fn (array $current, ?string $recipient): bool => $this->encounterAllowed($playthroughId, $current, $recipient),
        );

        return (string) ($result['state'] ?? 'unavailable');
    }

    /** @param array<string, mixed> $encounter */
    private function resumeEncounterLoot(BglCombatEncounterDao $ledger, string $playthroughId, string $sessionId, array $encounter): string
    {
        $forms = array_column($encounter['participants'], 'npc_form_id');
        $bindings = BglInnerLife::encounterBindings($playthroughId, $forms);
        if ($bindings === null) {
            return 'missing_bindings';
        }
        $broker = $this->brokerFor($playthroughId, $sessionId, $forms, $bindings);
        $result = $broker->dispatchLoot(
            $ledger,
            $playthroughId,
            $sessionId,
            $encounter,
            fn (array $current, ?string $recipient): bool => $this->encounterAllowed($playthroughId, $current, $recipient),
        );

        return (string) ($result['state'] ?? 'unavailable');
    }

    /**
     * Proposes post-combat loot transfers from observed defeated actor inventory to opted-in winners.
     *
     * @param array<string, mixed> $load
     * @param array<string, mixed> $encounter
     */
    private function proposeEncounterLoot(
        BglCombatEncounterDao $ledger,
        string $playthroughId,
        string $sessionId,
        array $load,
        array $encounter,
    ): string {
        $clock = max((int) $load['gamets'], (int) ($encounter['latest_gamets'] ?? 0));
        $key = (string) $encounter['encounter_key'];
        $winners = [];
        foreach ($encounter['participants'] as $participant) {
            $formId = (string) $participant['npc_form_id'];
            $prefs = $this->readConsent($playthroughId, $formId, (string) ($participant['npc_name'] ?? ''));
            if ($participant['side'] === $encounter['winning_side'] && $prefs[BglEncounterAdmission::LOOT]) {
                $winners[$formId] = true;
            }
        }
        if ($winners === [] || !$this->encounterAllowed($playthroughId, $encounter, null)) {
            $ledger->declineLoot($playthroughId, $sessionId, $key, $clock);

            return 'loot_declined';
        }
        $forms = array_column($encounter['participants'], 'npc_form_id');
        $bindings = BglInnerLife::encounterBindings($playthroughId, $forms);
        if ($bindings === null) {
            return 'missing_bindings';
        }
        $broker = $this->brokerFor($playthroughId, $sessionId, $forms, $bindings);
        $extractOffer = static function (array $sample) use ($encounter, $winners): ?array {
            if (($sample['state'] ?? null) !== BglEncounterBroker::ACCEPTED) {
                return null;
            }
            $rowsByRid = [];
            foreach ($sample['actors'] as $row) {
                if (isset($row['rid'])) {
                    $rowsByRid[$row['rid']] = $row;
                }
            }
            $participants = [];
            $sources = [];
            $recipients = [];
            foreach ($encounter['participants'] as $participant) {
                $formId = (string) $participant['npc_form_id'];
                $row = $rowsByRid[$formId] ?? [];
                $allowsLoot = isset($winners[$formId])
                    && ($row['is_dead'] ?? null) === false
                    && ($row['in_party'] ?? null) === false;
                if ($allowsLoot) {
                    $recipients[] = $formId;
                }
                $outcome = (string) ($participant['applied_outcome'] ?? '');
                if ($participant['side'] !== $encounter['winning_side']
                    && in_array($outcome, BglEncounterResolution::LOOT_SOURCE_OUTCOMES, true)
                ) {
                    $items = BglEncounterResolution::eligibleObservedLoot($row);
                    if ($items === null) {
                        return null;
                    }
                    if ($items !== []) {
                        $sources[$formId] = $items;
                    }
                }
                $participants[] = [
                    'npc_form_id' => $formId,
                    'npc_name' => (string) ($participant['npc_name'] ?? ''),
                    'side' => (string) $participant['side'],
                    'outcome' => $outcome,
                    'allows_loot' => $allowsLoot,
                    'observation' => $row,
                ];
            }

            return ['participants' => $participants, 'sources' => $sources, 'recipients' => $recipients];
        };

        $offer = $extractOffer($broker->observe($playthroughId, $sessionId));
        if ($offer === null || $offer['sources'] === [] || $offer['recipients'] === []) {
            $ledger->declineLoot($playthroughId, $sessionId, $key, $clock);

            return 'loot_declined';
        }
        $connectorId = BglInnerLife::connectorId();
        if ($connectorId === null || BglInnerLife::budgetLeft() <= 0) {
            return 'no_connector';
        }
        try {
            $raw = $this->complete($connectorId, [
                ['role' => 'system', 'content' => BglEncounterResolution::lootSystemPrompt()],
                ['role' => 'user', 'content' => json_encode([
                    'encounter_id' => $key,
                    'sources' => $offer['sources'],
                    'recipient_refids' => $offer['recipients'],
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
            ], BglInnerLife::PURPOSE);
            $proposal = BglEncounterResolution::decodeJsonObject($raw);
        } catch (\Throwable $error) {
            \Logger::info('[bgl-life] combat loot proposal unavailable: ' . $error->getMessage());

            return 'loot_deferred';
        }
        if ($proposal === null || ($proposal['encounter_id'] ?? null) !== $key) {
            return 'loot_invalid';
        }
        if (($proposal['transfers'] ?? null) === []) {
            $ledger->declineLoot($playthroughId, $sessionId, $key, $clock);

            return 'loot_declined';
        }

        // Re-observe fresh inventory and re-verify winner consent before reserving loot.
        $fresh = $extractOffer($broker->observe($playthroughId, $sessionId));
        if ($fresh === null) {
            return 'loot_stale';
        }
        foreach ($fresh['participants'] as &$participant) {
            $formId = (string) $participant['npc_form_id'];
            $prefs = $this->readConsent($playthroughId, $formId, (string) ($participant['npc_name'] ?? ''));
            $participant['allows_loot'] = $participant['allows_loot'] && $prefs[BglEncounterAdmission::LOOT];
        }
        unset($participant);

        $normalized = BglEncounterResolution::normalizeLoot([
            'id' => $key,
            'winning_side' => (string) $encounter['winning_side'],
            'participants' => $offer['participants'],
        ], $proposal);
        $verified = BglEncounterResolution::normalizeLoot([
            'id' => $key,
            'winning_side' => (string) $encounter['winning_side'],
            'participants' => $fresh['participants'],
        ], $proposal);
        if ($normalized === null || $verified !== $normalized) {
            return 'loot_rejected';
        }

        $reserved = $ledger->reserveLoot(
            $playthroughId,
            $sessionId,
            $key,
            $clock,
            array_map(static fn (array $line): array => [
                'source_form_id' => $line['source_form_id'],
                'recipient_form_id' => $line['recipient_form_id'],
                'item_plugin' => $line['item_plugin'],
                'item_base_id' => $line['item_base_id'],
                'item_name' => $line['name'],
                'count' => $line['count'],
            ], $verified['requests'])
        );

        return $reserved['outcome'] === BglCombatEncounterDao::ACCEPTED ? 'loot_reserved' : 'loot_rejected';
    }

    /**
     * Scheduled nearby encounter check: observes nearby opted-in pair, skips ordinary away tasks,
     * runs a peace-preferring confrontation check, and if `attack_npc` is chosen, resolves and
     * re-observes the exact 2-actor pair before reserving with the final `observation_id`.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @param array<string, mixed> $npc
     */
    private function runNearbyEncounterCheck(
        object $db,
        string $playthroughId,
        array $load,
        int $slot,
        string $schedule,
        array $npc,
    ): bool {
        $initiatorFormId = (string) $npc['npc_form_id'];
        $offer = $this->encounterOffer($playthroughId, $load, $initiatorFormId);
        if ($offer === null) {
            return false;
        }
        $connectorId = BglInnerLife::connectorId();
        if ($connectorId === null || BglInnerLife::budgetLeft() <= 0) {
            return false;
        }
        $targets = array_diff_key($offer['roster'], [$initiatorFormId => true]);
        if ($targets === []) {
            return false;
        }

        try {
            $raw = $this->complete(
                $connectorId,
                BglInnerLife::confrontationMessages($playthroughId, $load, $npc, $targets),
                BglInnerLife::PURPOSE
            );
        } catch (\Throwable $error) {
            \Logger::info("[bgl-life] nearby confrontation check failed for {$initiatorFormId}: {$error->getMessage()}");

            return false;
        }
        $parsed = BglInnerLife::parseConfrontation($raw, array_keys($targets));
        if ($parsed === null) {
            BglLife::recordFailure(null, $playthroughId, $initiatorFormId, $load, $slot, 'invalid', 'invalid_answer', null, $schedule);

            return true;
        }

        // Store only the thought for the nearby slot (skipping normal away drive/economy/diary/letters).
        $placeName = trim((string) ($npc['location_name'] ?? '')) ?: trim((string) ($npc['cell_name'] ?? ''));
        $stored = (bool) $db->withManagementTransaction(static fn (): bool => BglLife::storeRun(
            null,
            $playthroughId,
            $initiatorFormId,
            (string) $npc['npc_name'],
            $load,
            $slot,
            $placeName,
            [['kind' => 'thought', 'title' => null, 'recipient' => null, 'body' => $parsed['thought']]],
            [],
            null,
            $schedule
        ) !== null);
        if (!$stored) {
            return true;
        }

        $targetFormId = $parsed['attack_target'];
        if ($targetFormId === null || !isset($targets[$targetFormId]) || BglInnerLife::budgetLeft() <= 0) {
            return true;
        }

        // Resolve 2-actor combat story.
        $evidence = [
            [
                'refid' => $initiatorFormId,
                'name' => $offer['roster'][$initiatorFormId]['name'],
                'observation' => $offer['roster'][$initiatorFormId]['evidence'],
            ],
            [
                'refid' => $targetFormId,
                'name' => $targets[$targetFormId]['name'],
                'observation' => $targets[$targetFormId]['evidence'],
            ],
        ];
        try {
            $rawResolution = $this->complete($connectorId, [
                ['role' => 'system', 'content' => BglEncounterResolution::combatSystemPrompt()],
                ['role' => 'user', 'content' => json_encode([
                    'initiator' => $initiatorFormId,
                    'target' => $targetFormId,
                    'actors' => $evidence,
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
            ], BglInnerLife::PURPOSE);
            $proposal = BglEncounterResolution::decodeJsonObject($rawResolution);
        } catch (\Throwable $error) {
            \Logger::info("[bgl-life] combat story resolution failed for {$initiatorFormId} vs {$targetFormId}: {$error->getMessage()}");

            return true;
        }
        if ($proposal === null) {
            return true;
        }

        // Re-observe the EXACT 2-actor pair before reserving so outcome_operation_id binds deterministically
        // to the final observation_id UUID string across worker restarts.
        $fresh = $this->encounterOffer($playthroughId, $load, $initiatorFormId, $targetFormId);
        if ($fresh === null
            || $fresh['scope']['session_id'] !== $offer['scope']['session_id']
            || !isset($fresh['roster'][$initiatorFormId], $fresh['roster'][$targetFormId])
        ) {
            return true;
        }
        if (!$this->readAutoActions($playthroughId, $initiatorFormId)) {
            return true;
        }
        $pairRoster = [
            $fresh['roster'][$initiatorFormId],
            $fresh['roster'][$targetFormId],
        ];
        $normalized = BglEncounterResolution::normalizeCombat($proposal, $pairRoster, $initiatorFormId, $targetFormId);
        if ($normalized === null) {
            return true;
        }

        $reserveLoad = $load;
        $reserveLoad['gamets'] = max((int) $load['gamets'], (int) $fresh['gamets']);
        $participants = array_values(array_map(static fn (array $p): array => [
            'npc_form_id' => $p['npc_form_id'],
            'npc_plugin' => $p['npc_plugin'],
            'npc_name' => $p['npc_name'],
            'side' => $p['side'],
            'intended_outcome' => $p['outcome'],
        ], $normalized['participants']));

        $reserved = BglCombatEncounter::reserveOutcome(
            null,
            $playthroughId,
            $reserveLoad,
            $initiatorFormId,
            $targetFormId,
            $normalized['result'],
            $normalized['winning_side'],
            $participants,
            $fresh['observation_id'],
            $normalized['narrative'],
        );
        if ($reserved['outcome'] === BglCombatEncounterDao::ACCEPTED) {
            \Logger::info("[bgl-life] reserved combat encounter {$reserved['encounter']['encounter_key']} ({$initiatorFormId} vs {$targetFormId}) bound to observation {$fresh['observation_id']}.");
        }

        return true;
    }

    /**
     * Observes nearby opted-in roster candidates and applies BglEncounterAdmission::admitObservedInitiation().
     * When $targetFormId is supplied, observes the exact 2-actor pair [initiator, target] alone.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int, player: string} $load
     * @return array{scope: array{playthrough_id: string, session_id: string, gamets: int}, gamets: int, observation_id: string, roster: array<string, array<string, mixed>>}|null
     */
    private function encounterOffer(string $playthroughId, array $load, string $initiatorFormId, ?string $targetFormId = null): ?array
    {
        if (!$this->readAutoActions($playthroughId, $initiatorFormId)) {
            return null;
        }
        $candidateForms = BglInnerLife::encounterCandidates($playthroughId, $initiatorFormId, $this->consentReader);
        if (count($candidateForms) < 2) {
            return null;
        }
        if ($targetFormId !== null) {
            if (!in_array($targetFormId, $candidateForms, true)) {
                return null;
            }
            $candidateForms = [$initiatorFormId, $targetFormId];
        }
        $bindings = BglInnerLife::encounterBindings($playthroughId, $candidateForms);
        if ($bindings === null) {
            return null;
        }
        $sessionId = (string) $load['session_id'];
        $broker = $this->brokerFor($playthroughId, $sessionId, $candidateForms, $bindings);
        $sample = $broker->observe($playthroughId, $sessionId);
        if ($sample['state'] !== BglEncounterBroker::ACCEPTED) {
            return null;
        }

        $facts = [];
        foreach ($candidateForms as $formId) {
            $binding = $bindings[$formId];
            $prefs = $this->readConsent($playthroughId, $formId, $binding['npc_name']);
            $meta = [
                BglEncounterAdmission::KEY_PARTICIPATE => $prefs[BglEncounterAdmission::PARTICIPATE],
                BglEncounterAdmission::KEY_INITIATE => $prefs[BglEncounterAdmission::INITIATE],
                BglEncounterAdmission::KEY_LETHAL => $prefs[BglEncounterAdmission::LETHAL],
                BglEncounterAdmission::KEY_LOOT => $prefs[BglEncounterAdmission::LOOT],
            ];
            $facts[$formId] = [
                'npc_form_id' => $formId,
                'name' => $binding['npc_name'],
                'playthrough_id' => $playthroughId,
                'bgl_enabled' => true,
                'auto_actions' => $this->readAutoActions($playthroughId, $formId),
                'metadata' => $meta,
                'dead' => false,
                'essential' => false,
                'protected' => false,
                'stats_known' => false,
                'encounter_state' => BglCombatEncounter::isNpcBusy(null, $playthroughId, $formId) ? 'reserved' : null,
                'in_party' => false,
                'schedule_phase' => null,
                'schedule_pending' => null,
                'inventory_gamets' => 0,
                'equipment_gamets' => 0,
                'stats_gamets' => 0,
            ];
        }

        $admission = new BglEncounterAdmission();
        $playerName = trim((string) ($load['player'] ?? '')) !== '' ? trim((string) $load['player']) : 'Sole Survivor';
        $admittedTargets = [];
        foreach (array_slice($candidateForms, 1) as $candidateForm) {
            $decision = $admission->admitObservedInitiation([
                'step' => BglEncounterAdmission::INITIATE,
                'playthrough_id' => $playthroughId,
                'session_id' => $sessionId,
                'gamets' => (int) $sample['gamets'],
                'observed_gamets' => (int) $sample['gamets'],
                'player_name' => $playerName,
                'actor' => $facts[$initiatorFormId],
                'target' => $facts[$candidateForm],
            ], $sample);
            if ($decision['admitted']) {
                $admittedTargets[$candidateForm] = $facts[$candidateForm];
            }
        }
        if ($admittedTargets === []) {
            return null;
        }

        $roster = [$initiatorFormId => $facts[$initiatorFormId]] + $admittedTargets;
        foreach ($roster as $ridKey => &$entry) {
            $entry['npc_plugin'] = $bindings[$ridKey]['plugin'];
            $entry['npc_name'] = $bindings[$ridKey]['npc_name'];
        }
        unset($entry);
        foreach ($sample['actors'] as $row) {
            $rid = $row['rid'] ?? null;
            if (is_string($rid) && isset($roster[$rid])) {
                $roster[$rid]['stats'] = [
                    'is_essential' => $row['is_essential'] ?? true,
                    'is_protected' => $row['is_protected'] ?? true,
                ];
                $roster[$rid]['allows_lethal'] = ($roster[$rid]['metadata'][BglEncounterAdmission::KEY_LETHAL] ?? false) === true;
                $roster[$rid]['evidence'] = array_intersect_key(
                    $row,
                    array_flip(['health', 'ap', 'stamina', 'rads', 'level', 'inventory', 'equipment'])
                );
            }
        }

        return [
            'scope' => ['playthrough_id' => $playthroughId, 'session_id' => $sessionId, 'gamets' => (int) $load['gamets']],
            'gamets' => (int) $sample['gamets'],
            'observation_id' => (string) $sample['request_id'],
            'roster' => $roster,
        ];
    }

    /**
     * Re-checks live per-NPC consent for every participant before dispatching a write RPC.
     * Revoked consent yields `false` so the client can only retrieve an existing receipt and never starts a new mutation.
     *
     * @param array<string, mixed> $encounter
     */
    private function encounterAllowed(string $playthroughId, array $encounter, ?string $recipientFormId = null): bool
    {
        if (!BglInnerLife::enabled() || count($encounter['participants'] ?? []) !== 2) {
            return false;
        }
        $enrolled = array_column(
            BglEnrollment::roster(null, $playthroughId, false, 200),
            'npc_name',
            'npc_form_id'
        );
        foreach ($encounter['participants'] as $participant) {
            $formId = (string) $participant['npc_form_id'];
            if (!isset($enrolled[$formId])) {
                return false;
            }
            $prefs = $this->readConsent($playthroughId, $formId, (string) $enrolled[$formId]);
            if (!$prefs[BglEncounterAdmission::PARTICIPATE]) {
                return false;
            }
            if ($formId === $encounter['initiator_form_id']) {
                if (!$prefs[BglEncounterAdmission::INITIATE] || !$this->readAutoActions($playthroughId, $formId)) {
                    return false;
                }
            }
            if (($participant['intended_outcome'] ?? null) === 'dead' && !$prefs[BglEncounterAdmission::LETHAL]) {
                return false;
            }
            if ($recipientFormId !== null && $formId === $recipientFormId && !$prefs[BglEncounterAdmission::LOOT]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $forms
     * @param array<string, array{plugin: string, refid: string, rid: string, npc_name: string}> $bindings
     */
    private function brokerFor(string $playthroughId, string $sessionId, array $forms, array $bindings): BglEncounterBroker
    {
        $scope = static function () use ($playthroughId, $sessionId): ?array {
            $load = BglLife::load(null, $sessionId, $playthroughId);

            return $load === null || $load['gamets'] <= 0 ? null : [
                'playthrough_id' => $playthroughId,
                'session_id' => (string) $load['session_id'],
                'gamets' => (int) $load['gamets'],
            ];
        };
        $expectedRows = array_values(array_map(static fn (array $b): array => [
            'plugin' => $b['plugin'],
            'refid' => $b['refid'],
            'rid' => $b['rid'],
        ], $bindings));
        $roster = static function () use ($playthroughId, $forms, $expectedRows): ?array {
            $latest = BglInnerLife::encounterBindings($playthroughId, $forms);
            if ($latest === null) {
                return null;
            }
            $rows = array_values(array_map(static fn (array $b): array => [
                'plugin' => $b['plugin'],
                'refid' => $b['refid'],
                'rid' => $b['rid'],
            ], $latest));

            return $rows === $expectedRows ? $rows : null;
        };

        if ($this->encounterRpc !== null) {
            $rpc = $this->encounterRpc;

            return new BglEncounterBroker(
                static fn (string $method, array $params, int $timeoutMs): array => $rpc($sessionId, $method, $params, $timeoutMs),
                $scope,
                $roster,
            );
        }

        return BglEncounterBroker::forSession($sessionId, $scope, $roster);
    }

    /** @return array{participate: bool, initiate: bool, lethal: bool, loot: bool} */
    private function readConsent(string $playthroughId, string $formId, string $npcName): array
    {
        if ($this->consentReader !== null) {
            return ($this->consentReader)($playthroughId, $formId, $npcName);
        }

        return BglInnerLife::npcEncounterPreferences($playthroughId, $formId, $npcName);
    }

    private function readAutoActions(string $playthroughId, string $formId): bool
    {
        if ($this->autoActionsReader !== null) {
            return ($this->autoActionsReader)($playthroughId, $formId);
        }

        return BglInnerLife::npcAutoActions($playthroughId, $formId);
    }

    /** @param list<array{role: string, content: string}> $messages */
    private function complete(int $connectorId, array $messages, string $purpose): string
    {
        if ($this->encounterCompletion !== null) {
            return ($this->encounterCompletion)($connectorId, $messages, $purpose);
        }

        return BglInnerLife::connectorCompletion($connectorId, $messages, $purpose);
    }

    /** Switched on, a connector set and calls left in this hour. */
    private function ready(): bool
    {
        return BglInnerLife::enabled() && BglInnerLife::connectorId() !== null && BglInnerLife::budgetLeft() > 0;
    }

    /**
     * The games bound to the channel now, with their playthroughs. @return list<array{0: string, 1: string}>
     */
    private function games(): array
    {
        if ($this->gamesProvider !== null) {
            return ($this->gamesProvider)();
        }
        $games = [];
        foreach (array_slice(RpcLoopback::boundSessions(), 0, RpcBridge::MAX_SESSIONS) as $sessionId) {
            $playthroughId = BglEnrollment::playthroughOfSession(null, $sessionId);
            if ($playthroughId !== null && $playthroughId !== '') {
                $games[] = [$sessionId, $playthroughId];
            }
        }

        return $games;
    }

    /** Whether that game is paused (game.state), asked once per run; a paused game's NPCs wait. */
    private function paused(string $sessionId): bool
    {
        if ($this->pauseChecker !== null) {
            return ($this->pauseChecker)($sessionId);
        }
        if (!isset($this->paused[$sessionId])) {
            $client = new NotifyGameRpcClient($sessionId);
            $guard = new GameStateGuard(static fn (): array => [$sessionId], static fn (string $session): GameRpcClient => $client);
            $this->paused[$sessionId] = $guard->shouldWait();
        }

        return $this->paused[$sessionId];
    }

    private function life(): BglInnerLife
    {
        return $this->life ??= new BglInnerLife();
    }

    private function conversation(): BglConversation
    {
        return $this->conversation ??= new BglConversation();
    }
}

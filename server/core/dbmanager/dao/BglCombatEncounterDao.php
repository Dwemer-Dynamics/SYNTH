<?php

/**
 * Keeps the server ledger for Background Life combat encounters and loot transfers.
 *
 * Uses dedicated public.core_bgl_combat_* tables exclusively, keeping public.core_bgl_encounter
 * (social meetings and BGL NPC-to-NPC conversations) untouched.
 *
 * State machine:
 *   reserved -> resolving -> applied -> loot_pending -> complete
 *   reserved|resolving -> abandoned (failed outcome or session abandon)
 *   loot_pending -> applied (loot_status='available' on fail_loot before any applied line,
 *                            or loot_status='not_available' on stop_loot/partial/unknown/abandon)
 *
 * Every mutation validates operation UUIDs, session bindings, monotonic gamets, and idempotent
 * receipt deduplication. Every gamets/generation/sequence parameter uses 64-bit safe bigint SQL casts.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use RuntimeException;

final class BglCombatEncounterDao
{
    use UsesEntityManager;

    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    public const STATE_RESERVED = 'reserved';
    public const STATE_RESOLVING = 'resolving';
    public const STATE_APPLIED = 'applied';
    public const STATE_LOOT_PENDING = 'loot_pending';
    public const STATE_COMPLETE = 'complete';
    public const STATE_ABANDONED = 'abandoned';

    public const GATE_DISPATCH = 'dispatch_outcome';
    public const GATE_APPLY_OUTCOME = 'apply_outcome';
    public const GATE_FAIL_OUTCOME = 'fail_outcome';
    public const GATE_RESERVE_LOOT = 'reserve_loot';
    public const GATE_APPLY_LOOT = 'apply_loot';
    public const GATE_FAIL_LOOT = 'fail_loot';
    public const GATE_STOP_LOOT = 'stop_loot';
    public const GATE_DECLINE_LOOT = 'decline_loot';
    public const GATE_ABANDON = 'abandon';

    public const MAX_PARTICIPANTS = 6;
    public const MAX_LOOT_LINES = 8;
    public const MAX_TERMINAL = 32;

    public const OUTCOMES = ['unhurt', 'minor_wound', 'serious_wound', 'incapacitated', 'surrendered', 'escaped', 'dead'];
    public const RESULTS = ['victory', 'draw', 'interrupted'];
    public const WINNERS = ['aggressor', 'defender', 'none'];
    public const DEFEATED = ['dead', 'incapacitated', 'surrendered'];
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const FORM_ID = '/\A0x(?!00000000|00000014|FF)[0-9A-F]{8}\z/';
    private const LOCAL_REF = '/\A00(?!000000)[0-9A-F]{6}\z/';
    private const PLUGIN = '/\A[^\/\\\\\x00-\x1f\x7f]+\.[eE][sS][mMpPlL]\z/';
    private const GAMETS_MAX = 9007199254740991;

    /**
     * Reserves a new combat encounter and holds every named participant in state `reserved`.
     *
     * When $observationId is provided, `outcome_operation_id` binds deterministically to that UUID
     * so worker restarts replay the exact same operation ID.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{npc_form_id: string, npc_plugin?: string, npc_name?: string, side: string, intended_outcome: string}> $participants
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function reserveOutcome(
        string $playthroughId,
        array $load,
        string $initiatorFormId,
        string $targetFormId,
        string $plannedResult,
        string $plannedWinningSide,
        array $participants,
        ?string $observationId = null,
        ?string $narrative = null,
    ): array {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($load['session_id'] ?? null, 'session_id');
        $generation = $this->requirePositiveInt($load['generation'] ?? null, 'generation');
        $sequence = $this->requirePositiveInt($load['sequence'] ?? null, 'sequence');
        $gamets = $this->requireGamets($load['gamets'] ?? null);
        $initiatorFormId = $this->requireFormId($initiatorFormId, 'initiator_form_id');
        $targetFormId = $this->requireFormId($targetFormId, 'target_form_id');
        if ($initiatorFormId === $targetFormId) {
            throw new InvalidArgumentException('The initiator and the target must be different NPCs.');
        }
        if (!in_array($plannedResult, self::RESULTS, true)) {
            throw new InvalidArgumentException('The planned result must be victory, draw, or interrupted.');
        }
        if (!in_array($plannedWinningSide, self::WINNERS, true)) {
            throw new InvalidArgumentException('The planned winning side must be aggressor, defender, or none.');
        }
        $roster = $this->normalizeRoster($participants, $initiatorFormId, $targetFormId);
        $operationId = $observationId === null ? self::newUuid() : $this->requireUuid($observationId, 'observation_id');
        $cleanNarrative = is_string($narrative) && trim($narrative) !== ''
            ? mb_substr(trim($narrative), 0, 1000, 'UTF-8') : null;

        return $this->inTransaction(function () use (
            $playthroughId,
            $sessionId,
            $generation,
            $sequence,
            $gamets,
            $initiatorFormId,
            $targetFormId,
            $plannedResult,
            $plannedWinningSide,
            $roster,
            $operationId,
            $cleanNarrative,
        ): array {
            $forms = array_column($roster, 'npc_form_id');
            $this->lockParticipants($playthroughId, $forms);

            $existing = $this->connection()->fetchAssociative(
                'SELECT * FROM public.core_bgl_combat_encounter
                  WHERE playthrough_id = :playthrough AND outcome_operation_id = CAST(:op AS uuid) LIMIT 1',
                ['playthrough' => $playthroughId, 'op' => $operationId]
            );
            if ($existing !== false) {
                $same = (string) $existing['initiator_form_id'] === $initiatorFormId
                    && (string) $existing['target_form_id'] === $targetFormId
                    && (string) $existing['bound_session'] === $sessionId;

                return $same
                    ? ['outcome' => self::ACCEPTED, 'changed' => false, 'encounter' => $this->view($this->typed($existing))]
                    : $this->refused('duplicate_operation', $this->typed($existing));
            }

            if ($this->anyBusy($playthroughId, $forms)) {
                return $this->refused('participant_busy');
            }

            $encounterKey = self::newUuid();
            $encounterId = (int) $this->connection()->fetchOne(
                'INSERT INTO public.core_bgl_combat_encounter (
                    playthrough_id, encounter_key, gamets, state, initiator_form_id, target_form_id,
                    planned_result, planned_winning_side, loot_status, outcome_operation_id,
                    expected_transition, bound_session, session_id, generation, context_sequence, narrative
                 ) VALUES (
                    :playthrough, CAST(:key AS uuid), CAST(:gamets AS bigint), :state, :initiator, :target,
                    :planned_result, :planned_winning, :loot_status, CAST(:op AS uuid),
                    :expected, :bound_session, :session, CAST(:generation AS bigint), CAST(:sequence AS bigint), :narrative
                 ) RETURNING encounter_id',
                [
                    'playthrough' => $playthroughId,
                    'key' => $encounterKey,
                    'gamets' => (string) $gamets,
                    'state' => self::STATE_RESERVED,
                    'initiator' => $initiatorFormId,
                    'target' => $targetFormId,
                    'planned_result' => $plannedResult,
                    'planned_winning' => $plannedWinningSide,
                    'loot_status' => 'locked',
                    'op' => $operationId,
                    'expected' => self::GATE_DISPATCH,
                    'bound_session' => $sessionId,
                    'session' => $sessionId,
                    'generation' => (string) $generation,
                    'sequence' => (string) $sequence,
                    'narrative' => $cleanNarrative,
                ]
            );

            foreach ($roster as $participant) {
                $this->connection()->executeStatement(
                    'INSERT INTO public.core_bgl_combat_participant (
                        encounter_id, playthrough_id, npc_form_id, npc_plugin, npc_name, side, intended_outcome, status
                     ) VALUES (
                        CAST(:id AS bigint), :playthrough, :form, :plugin, :name, :side, :intended, :status
                     )',
                    [
                        'id' => (string) $encounterId,
                        'playthrough' => $playthroughId,
                        'form' => $participant['npc_form_id'],
                        'plugin' => $participant['npc_plugin'],
                        'name' => $participant['npc_name'],
                        'side' => $participant['side'],
                        'intended' => $participant['intended_outcome'],
                        'status' => 'pending',
                    ]
                );
            }

            $this->appendTransition(
                $encounterId,
                $playthroughId,
                $gamets,
                $sessionId,
                $operationId,
                'reserve_outcome',
                null,
                self::STATE_RESERVED,
                [
                    'participants' => $roster,
                    'planned_result' => $plannedResult,
                    'planned_winning_side' => $plannedWinningSide,
                ]
            );
            $this->pruneTerminal($playthroughId);

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Completes the dispatch_outcome gate, transitioning `reserved` -> `resolving` on the bound session.
     * Idempotent when already `resolving` on the exact same session and operation.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function advance(
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        string $expectedTransition,
        int $gamets,
    ): array {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $encounterKey = $this->requireUuid($encounterKey, 'encounter_key');
        $operationId = $this->requireUuid($operationId, 'operation_id');
        $gamets = $this->requireGamets($gamets);
        if ($expectedTransition !== self::GATE_DISPATCH) {
            throw new InvalidArgumentException('The advance gate must be dispatch_outcome.');
        }

        return $this->inTransaction(function () use ($playthroughId, $sessionId, $encounterKey, $operationId, $gamets): array {
            $row = $this->findForUpdate($playthroughId, $encounterKey);
            if ($row === null) {
                return $this->refused('not_found');
            }
            if ($operationId !== $row['outcome_operation_id']) {
                return $this->refused($operationId === $row['loot_operation_id'] ? 'crossed' : 'stale_operation', $row);
            }
            if (!in_array($row['state'], [self::STATE_RESERVED, self::STATE_RESOLVING], true)) {
                return $this->refused('closed', $row);
            }
            if ($row['bound_session'] !== $sessionId) {
                return $this->refused('stale_session', $row);
            }
            if ($row['state'] === self::STATE_RESOLVING && $row['dispatch_session'] === $sessionId) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'encounter' => $this->view($row)];
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }

            $this->connection()->executeStatement(
                'UPDATE public.core_bgl_combat_encounter
                    SET state = :state, dispatch_session = :session, expected_transition = :expected, updated_at = now()
                  WHERE encounter_id = CAST(:id AS bigint)',
                [
                    'state' => self::STATE_RESOLVING,
                    'session' => $sessionId,
                    'expected' => self::GATE_APPLY_OUTCOME,
                    'id' => (string) $row['encounter_id'],
                ]
            );
            $this->appendTransition(
                $row['encounter_id'],
                $playthroughId,
                $gamets,
                $sessionId,
                $operationId,
                self::GATE_DISPATCH,
                $row['state'],
                self::STATE_RESOLVING,
                []
            );

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Records one participant outcome receipt. Once every participant has a confirmed `applied` receipt,
     * transitions `resolving` -> `applied` and computes `loot_status`. A failure abandons the encounter
     * without recording an applied outcome or encounter result.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function acknowledgeOutcome(
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        string $expectedTransition,
        string $npcFormId,
        string $status,
        string $intendedOutcome,
        ?string $appliedOutcome,
        int $gamets,
    ): array {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $encounterKey = $this->requireUuid($encounterKey, 'encounter_key');
        $operationId = $this->requireUuid($operationId, 'operation_id');
        $npcFormId = $this->requireFormId($npcFormId, 'npc_form_id');
        $gamets = $this->requireGamets($gamets);
        if (!in_array($expectedTransition, [self::GATE_APPLY_OUTCOME, self::GATE_FAIL_OUTCOME], true)) {
            throw new InvalidArgumentException('Outcome acknowledgement gate must be apply_outcome or fail_outcome.');
        }
        if (!in_array($status, ['applied', 'failed', 'refused', 'unknown'], true)) {
            throw new InvalidArgumentException('Outcome receipt status must be applied, failed, refused, or unknown.');
        }
        if (!in_array($intendedOutcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('Intended outcome must be a valid encounter outcome.');
        }
        if ($status === 'applied' && ($appliedOutcome === null || !in_array($appliedOutcome, self::OUTCOMES, true))) {
            throw new InvalidArgumentException('An applied outcome receipt must carry a valid applied_outcome.');
        }

        return $this->inTransaction(function () use (
            $playthroughId,
            $sessionId,
            $encounterKey,
            $operationId,
            $expectedTransition,
            $npcFormId,
            $status,
            $intendedOutcome,
            $appliedOutcome,
            $gamets,
        ): array {
            $row = $this->findForUpdate($playthroughId, $encounterKey);
            if ($row === null) {
                return $this->refused('not_found');
            }
            if ($operationId !== $row['outcome_operation_id']) {
                return $this->refused($operationId === $row['loot_operation_id'] ? 'crossed' : 'stale_operation', $row);
            }
            $participants = $this->participantRows($row['encounter_id']);
            $participant = null;
            foreach ($participants as $candidate) {
                if ($candidate['npc_form_id'] === $npcFormId) {
                    $participant = $candidate;
                    break;
                }
            }
            if ($participant === null) {
                return $this->refused('not_participant', $row);
            }
            if ($participant['intended_outcome'] !== $intendedOutcome) {
                return $this->refused('unexpected_outcome', $row);
            }

            $detail = $status === 'applied' ? (string) $appliedOutcome : $status;
            $duplicate = $this->duplicateReceipt($row, $operationId, 'outcome', $npcFormId, $status, $detail);
            if ($duplicate !== null) {
                return $duplicate;
            }
            if (!in_array($row['state'], [self::STATE_RESERVED, self::STATE_RESOLVING], true)) {
                return $this->refused('closed', $row);
            }
            if ($row['bound_session'] !== $sessionId) {
                return $this->refused('stale_session', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }

            if ($expectedTransition === self::GATE_FAIL_OUTCOME) {
                if ($status === 'applied') {
                    return $this->refused('crossed', $row);
                }
                $this->insertReceipt($row['encounter_id'], $playthroughId, $operationId, 'outcome', $npcFormId, $status, $detail, $gamets, $sessionId);
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_participant
                        SET status = CASE WHEN npc_form_id = :form THEN 'failed' WHEN status = 'pending' THEN 'abandoned' ELSE status END
                      WHERE encounter_id = CAST(:id AS bigint)",
                    ['form' => $npcFormId, 'id' => (string) $row['encounter_id']]
                );
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_encounter
                        SET state = :state, loot_status = 'locked', expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)",
                    ['state' => self::STATE_ABANDONED, 'id' => (string) $row['encounter_id']]
                );
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    $gamets,
                    $sessionId,
                    $operationId,
                    self::GATE_FAIL_OUTCOME,
                    $row['state'],
                    self::STATE_ABANDONED,
                    ['npc_form_id' => $npcFormId, 'status' => $status]
                );

                return [
                    'outcome' => self::ACCEPTED,
                    'changed' => true,
                    'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
                ];
            }

            if ($row['state'] !== self::STATE_RESOLVING || $status !== 'applied') {
                return $this->refused($row['state'] === self::STATE_RESOLVING ? 'crossed' : 'stale_transition', $row);
            }
            $validDowngrade = $intendedOutcome === 'dead' && $appliedOutcome === 'incapacitated';
            if ($appliedOutcome !== $intendedOutcome && !$validDowngrade) {
                return $this->refused('unexpected_outcome', $row);
            }

            $this->insertReceipt($row['encounter_id'], $playthroughId, $operationId, 'outcome', $npcFormId, 'applied', (string) $appliedOutcome, $gamets, $sessionId);
            $this->connection()->executeStatement(
                "UPDATE public.core_bgl_combat_participant
                    SET applied_outcome = :applied, status = 'applied'
                  WHERE encounter_id = CAST(:id AS bigint) AND npc_form_id = :form",
                ['applied' => $appliedOutcome, 'id' => (string) $row['encounter_id'], 'form' => $npcFormId]
            );

            $updatedParticipants = $this->participantRows($row['encounter_id']);
            $allApplied = true;
            foreach ($updatedParticipants as $entry) {
                if ($entry['status'] !== 'applied' || $entry['applied_outcome'] === null) {
                    $allApplied = false;
                    break;
                }
            }
            if ($allApplied) {
                $lootStatus = $this->computeLootAvailability($updatedParticipants, $row['planned_winning_side']);
                $this->connection()->executeStatement(
                    'UPDATE public.core_bgl_combat_encounter
                        SET state = :state, result = planned_result, winning_side = planned_winning_side,
                            loot_status = :loot_status, expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)',
                    [
                        'state' => self::STATE_APPLIED,
                        'loot_status' => $lootStatus,
                        'id' => (string) $row['encounter_id'],
                    ]
                );
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    $gamets,
                    $sessionId,
                    $operationId,
                    self::GATE_APPLY_OUTCOME,
                    $row['state'],
                    self::STATE_APPLIED,
                    ['loot_status' => $lootStatus]
                );
            }

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Reserves loot lines on an applied encounter and transitions `applied` -> `loot_pending`.
     *
     * @param list<array{source_form_id: string, recipient_form_id: string, item_plugin: string, item_base_id: string, item_name?: string, count: int}> $lines
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function reserveLoot(
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        int $gamets,
        array $lines,
        ?string $operationId = null,
    ): array {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $encounterKey = $this->requireUuid($encounterKey, 'encounter_key');
        $gamets = $this->requireGamets($gamets);
        $parsedLines = $this->normalizeLootLines($lines);
        $lootOpId = $operationId === null ? self::newUuid() : $this->requireUuid($operationId, 'operation_id');

        return $this->inTransaction(function () use ($playthroughId, $sessionId, $encounterKey, $gamets, $parsedLines, $lootOpId): array {
            $row = $this->findForUpdate($playthroughId, $encounterKey);
            if ($row === null) {
                return $this->refused('not_found');
            }
            if ($row['state'] !== self::STATE_APPLIED || $row['loot_status'] !== 'available') {
                return $this->refused('loot_unavailable', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $participants = $this->participantRows($row['encounter_id']);
            if (!$this->lootLinesEligible($participants, (string) $row['winning_side'], $parsedLines)) {
                return $this->refused('loot_unavailable', $row);
            }
            $forms = array_column($participants, 'npc_form_id');
            $this->lockParticipants($playthroughId, $forms);
            if ($this->anyBusy($playthroughId, $forms, $row['encounter_id'])) {
                return $this->refused('participant_busy', $row);
            }

            foreach ($parsedLines as $line) {
                $this->connection()->executeStatement(
                    'INSERT INTO public.core_bgl_combat_loot (
                        encounter_id, playthrough_id, operation_id, source_form_id, recipient_form_id,
                        item_plugin, item_base_id, item_name, requested_count, applied_count, status, gamets
                     ) VALUES (
                        CAST(:id AS bigint), :playthrough, CAST(:op AS uuid), :source, :recipient,
                        :plugin, :base_id, :item_name, :requested, 0, :status, CAST(:gamets AS bigint)
                     )',
                    [
                        'id' => (string) $row['encounter_id'],
                        'playthrough' => $playthroughId,
                        'op' => $lootOpId,
                        'source' => $line['source_form_id'],
                        'recipient' => $line['recipient_form_id'],
                        'plugin' => $line['item_plugin'],
                        'base_id' => $line['item_base_id'],
                        'item_name' => $line['item_name'],
                        'requested' => $line['count'],
                        'status' => 'pending',
                        'gamets' => (string) $gamets,
                    ],
                    ['requested' => ParameterType::INTEGER]
                );
            }

            $this->connection()->executeStatement(
                "UPDATE public.core_bgl_combat_encounter
                    SET state = :state, loot_status = 'reserved', loot_operation_id = CAST(:op AS uuid),
                        expected_transition = :expected, bound_session = :session, updated_at = now()
                  WHERE encounter_id = CAST(:id AS bigint)",
                [
                    'state' => self::STATE_LOOT_PENDING,
                    'op' => $lootOpId,
                    'expected' => self::GATE_APPLY_LOOT,
                    'session' => $sessionId,
                    'id' => (string) $row['encounter_id'],
                ]
            );
            $this->appendTransition(
                $row['encounter_id'],
                $playthroughId,
                $gamets,
                $sessionId,
                $lootOpId,
                self::GATE_RESERVE_LOOT,
                $row['state'],
                self::STATE_LOOT_PENDING,
                ['lines' => $parsedLines]
            );

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Records one loot receipt.
     * - `apply_loot`: marks line applied; when all reserved lines are applied, transitions `loot_pending` -> `complete`.
     * - `stop_loot` (`partial` or `unknown`): marks line partial/unknown and transitions `loot_pending` -> `applied`
     *   with `loot_status = 'not_available'` so an uncertain/unknown transfer is NEVER re-offered.
     * - `fail_loot` (`failed` or `refused` before any applied line): returns `loot_pending` -> `applied` with `loot_status = 'available'`.
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function acknowledgeLoot(
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        string $expectedTransition,
        string $sourceFormId,
        string $recipientFormId,
        string $itemPlugin,
        string $itemBaseId,
        string $status,
        ?int $appliedCount,
        int $gamets,
    ): array {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $encounterKey = $this->requireUuid($encounterKey, 'encounter_key');
        $operationId = $this->requireUuid($operationId, 'operation_id');
        $sourceFormId = $this->requireFormId($sourceFormId, 'source_form_id');
        $recipientFormId = $this->requireFormId($recipientFormId, 'recipient_form_id');
        $itemPlugin = $this->requirePlugin($itemPlugin);
        $itemBaseId = $this->requireLocalRef($itemBaseId);
        $gamets = $this->requireGamets($gamets);

        if (!in_array($expectedTransition, [self::GATE_APPLY_LOOT, self::GATE_FAIL_LOOT, self::GATE_STOP_LOOT], true)) {
            throw new InvalidArgumentException('Invalid loot acknowledgement gate.');
        }
        if ($expectedTransition === self::GATE_APPLY_LOOT && ($status !== 'applied' || $appliedCount === null || $appliedCount < 1 || $appliedCount > 999)) {
            throw new InvalidArgumentException('An applied loot receipt requires status=applied and count 1..999.');
        }
        if ($expectedTransition === self::GATE_STOP_LOOT) {
            if (($status === 'partial' && ($appliedCount === null || $appliedCount < 1 || $appliedCount > 999))
                || ($status === 'unknown' && $appliedCount !== null)
                || !in_array($status, ['partial', 'unknown'], true)) {
                throw new InvalidArgumentException('A stop_loot receipt requires partial (count 1..999) or unknown (null count).');
            }
        }
        if ($expectedTransition === self::GATE_FAIL_LOOT && !in_array($status, ['failed', 'refused'], true)) {
            throw new InvalidArgumentException('A fail_loot receipt requires status failed or refused.');
        }

        return $this->inTransaction(function () use (
            $playthroughId,
            $sessionId,
            $encounterKey,
            $operationId,
            $expectedTransition,
            $sourceFormId,
            $recipientFormId,
            $itemPlugin,
            $itemBaseId,
            $status,
            $appliedCount,
            $gamets,
        ): array {
            $row = $this->findForUpdate($playthroughId, $encounterKey);
            if ($row === null) {
                return $this->refused('not_found');
            }
            $subject = self::lootSubjectKey($sourceFormId, $recipientFormId, $itemPlugin, $itemBaseId);
            $detail = match ($status) {
                'applied', 'partial' => (string) $appliedCount,
                'unknown' => 'unknown',
                default => '0',
            };
            $duplicate = $this->duplicateReceipt($row, $operationId, 'loot', $subject, $status, $detail);
            if ($duplicate !== null) {
                return $duplicate;
            }
            if ($operationId !== $row['loot_operation_id']) {
                return $this->refused($operationId === $row['outcome_operation_id'] ? 'crossed' : 'stale_operation', $row);
            }
            if ($row['state'] !== self::STATE_LOOT_PENDING) {
                return $this->refused('closed', $row);
            }
            if ($row['bound_session'] !== $sessionId) {
                return $this->refused('stale_session', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }

            $line = $this->findLootLine($row['encounter_id'], $operationId, $sourceFormId, $recipientFormId, $itemPlugin, $itemBaseId);
            if ($line === null) {
                return $this->refused('not_participant', $row);
            }

            if ($expectedTransition === self::GATE_STOP_LOOT) {
                if ($status === 'partial' && $appliedCount === $line['requested_count']) {
                    return $this->refused('unexpected_count', $row);
                }
                $this->insertReceipt($row['encounter_id'], $playthroughId, $operationId, 'loot', $subject, $status, $detail, $gamets, $sessionId);
                $this->connection()->executeStatement(
                    'UPDATE public.core_bgl_combat_loot
                        SET status = :status, applied_count = :applied
                      WHERE loot_id = CAST(:loot_id AS bigint)',
                    [
                        'status' => $status,
                        'applied' => $status === 'partial' ? (int) $appliedCount : 0,
                        'loot_id' => (string) $line['loot_id'],
                    ],
                    ['applied' => ParameterType::INTEGER]
                );
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_encounter
                        SET state = :state, loot_status = 'not_available', expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)",
                    ['state' => self::STATE_APPLIED, 'id' => (string) $row['encounter_id']]
                );
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    $gamets,
                    $sessionId,
                    $operationId,
                    self::GATE_STOP_LOOT,
                    $row['state'],
                    self::STATE_APPLIED,
                    ['subject' => $subject, 'status' => $status]
                );

                return [
                    'outcome' => self::ACCEPTED,
                    'changed' => true,
                    'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
                ];
            }

            if ($expectedTransition === self::GATE_FAIL_LOOT) {
                $alreadyApplied = $this->connection()->fetchOne(
                    "SELECT 1 FROM public.core_bgl_combat_receipt
                      WHERE operation_id = CAST(:op AS uuid) AND kind = 'loot' AND status = 'applied' LIMIT 1",
                    ['op' => $operationId]
                );
                if ($alreadyApplied !== false) {
                    return $this->refused('crossed', $row);
                }
                $this->insertReceipt($row['encounter_id'], $playthroughId, $operationId, 'loot', $subject, $status, '0', $gamets, $sessionId);
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_loot SET status = 'failed' WHERE loot_id = CAST(:loot_id AS bigint)",
                    ['loot_id' => (string) $line['loot_id']]
                );
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_encounter
                        SET state = :state, loot_status = 'available', expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)",
                    ['state' => self::STATE_APPLIED, 'id' => (string) $row['encounter_id']]
                );
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    $gamets,
                    $sessionId,
                    $operationId,
                    self::GATE_FAIL_LOOT,
                    $row['state'],
                    self::STATE_APPLIED,
                    ['subject' => $subject, 'status' => $status]
                );

                return [
                    'outcome' => self::ACCEPTED,
                    'changed' => true,
                    'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
                ];
            }

            if ($appliedCount !== $line['requested_count']) {
                return $this->refused('unexpected_count', $row);
            }
            $this->insertReceipt($row['encounter_id'], $playthroughId, $operationId, 'loot', $subject, 'applied', (string) $appliedCount, $gamets, $sessionId);
            $this->connection()->executeStatement(
                "UPDATE public.core_bgl_combat_loot
                    SET status = 'applied', applied_count = :applied
                  WHERE loot_id = CAST(:loot_id AS bigint)",
                ['applied' => $appliedCount, 'loot_id' => (string) $line['loot_id']],
                ['applied' => ParameterType::INTEGER]
            );

            $remaining = $this->connection()->fetchOne(
                "SELECT 1 FROM public.core_bgl_combat_loot
                  WHERE encounter_id = CAST(:id AS bigint) AND operation_id = CAST(:op AS uuid) AND status <> 'applied' LIMIT 1",
                ['id' => (string) $row['encounter_id'], 'op' => $operationId]
            );
            if ($remaining === false) {
                $this->connection()->executeStatement(
                    "UPDATE public.core_bgl_combat_encounter
                        SET state = :state, loot_status = 'complete', expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)",
                    ['state' => self::STATE_COMPLETE, 'id' => (string) $row['encounter_id']]
                );
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    $gamets,
                    $sessionId,
                    $operationId,
                    self::GATE_APPLY_LOOT,
                    $row['state'],
                    self::STATE_COMPLETE,
                    []
                );
            }

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Marks an available loot offer as declined (`loot_status = 'not_available'`).
     *
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public function declineLoot(string $playthroughId, string $sessionId, string $encounterKey, int $gamets): array
    {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $encounterKey = $this->requireUuid($encounterKey, 'encounter_key');
        $gamets = $this->requireGamets($gamets);

        return $this->inTransaction(function () use ($playthroughId, $sessionId, $encounterKey, $gamets): array {
            $row = $this->findForUpdate($playthroughId, $encounterKey);
            if ($row === null) {
                return $this->refused('not_found');
            }
            if ($row['state'] !== self::STATE_APPLIED || $row['loot_status'] !== 'available') {
                return $this->refused('loot_unavailable', $row);
            }
            if ($gamets < $this->latestEvidence($row['encounter_id'])) {
                return $this->refused('stale_gamets', $row);
            }
            $this->connection()->executeStatement(
                "UPDATE public.core_bgl_combat_encounter SET loot_status = 'not_available', updated_at = now()
                  WHERE encounter_id = CAST(:id AS bigint)",
                ['id' => (string) $row['encounter_id']]
            );
            $this->appendTransition(
                $row['encounter_id'],
                $playthroughId,
                $gamets,
                $sessionId,
                $row['outcome_operation_id'],
                self::GATE_DECLINE_LOOT,
                $row['state'],
                $row['state'],
                []
            );

            return [
                'outcome' => self::ACCEPTED,
                'changed' => true,
                'encounter' => $this->view($this->mustFind($playthroughId, $encounterKey)),
            ];
        });
    }

    /**
     * Abandons in-flight encounters for a playthrough (optionally excluding $exceptSession).
     * `reserved`/`resolving` become `abandoned`; `loot_pending` becomes `applied` with `loot_status = 'not_available'`
     * so uncertain transfers from a prior load are never re-offered.
     */
    public function abandonInFlight(string $playthroughId, string $sessionId, int $gamets, ?string $exceptSession = null): int
    {
        $playthroughId = $this->requireScopeString($playthroughId, 'playthrough_id');
        $sessionId = $this->requireScopeString($sessionId, 'session_id');
        $gamets = $this->requireGamets($gamets);

        return $this->inTransaction(function () use ($playthroughId, $sessionId, $gamets, $exceptSession): int {
            $rows = $this->connection()->fetchAllAssociative(
                "SELECT * FROM public.core_bgl_combat_encounter
                  WHERE playthrough_id = :playthrough
                    AND state IN ('reserved', 'resolving', 'loot_pending')
                    AND (CAST(:except_session AS text) IS NULL OR bound_session IS DISTINCT FROM :except_session)
                  ORDER BY encounter_id FOR UPDATE",
                ['playthrough' => $playthroughId, 'except_session' => $exceptSession]
            );
            $count = 0;
            foreach ($rows as $raw) {
                $row = $this->typed($raw);
                $isLoot = $row['state'] === self::STATE_LOOT_PENDING;
                $nextState = $isLoot ? self::STATE_APPLIED : self::STATE_ABANDONED;
                $nextLoot = $isLoot ? 'not_available' : 'locked';
                $opId = $isLoot && $row['loot_operation_id'] !== null ? $row['loot_operation_id'] : $row['outcome_operation_id'];
                $this->connection()->executeStatement(
                    'UPDATE public.core_bgl_combat_encounter
                        SET state = :state, loot_status = :loot_status, expected_transition = NULL, bound_session = NULL, updated_at = now()
                      WHERE encounter_id = CAST(:id AS bigint)',
                    ['state' => $nextState, 'loot_status' => $nextLoot, 'id' => (string) $row['encounter_id']]
                );
                if (!$isLoot) {
                    $this->connection()->executeStatement(
                        "UPDATE public.core_bgl_combat_participant SET status = 'abandoned'
                          WHERE encounter_id = CAST(:id AS bigint) AND status = 'pending'",
                        ['id' => (string) $row['encounter_id']]
                    );
                }
                $this->appendTransition(
                    $row['encounter_id'],
                    $playthroughId,
                    max($gamets, $this->latestEvidence($row['encounter_id'])),
                    $sessionId,
                    $opId,
                    self::GATE_ABANDON,
                    $row['state'],
                    $nextState,
                    ['reason' => 'session_abandoned']
                );
                $count++;
            }

            return $count;
        });
    }

    /**
     * Returns the next resumable encounter on the active session:
     * 1. `reserved` or `resolving` bound to $sessionId
     * 2. `loot_pending` bound to $sessionId
     * 3. `applied` dispatched on $sessionId with `loot_status = 'available'`
     *
     * @return array<string, mixed>|null
     */
    public function nextResumable(string $playthroughId, string $sessionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT * FROM public.core_bgl_combat_encounter
              WHERE playthrough_id = :playthrough
                AND (
                    (state IN ('reserved', 'resolving') AND bound_session = :session)
                    OR (state = 'loot_pending' AND bound_session = :session)
                    OR (state = 'applied' AND dispatch_session = :session AND loot_status = 'available')
                )
              ORDER BY CASE state
                  WHEN 'reserved' THEN 0
                  WHEN 'resolving' THEN 1
                  WHEN 'loot_pending' THEN 2
                  ELSE 3
              END, encounter_id LIMIT 1",
            ['playthrough' => $playthroughId, 'session' => $sessionId]
        );

        return $row === false ? null : $this->view($this->typed($row));
    }

    /** @return array<string, mixed>|null */
    public function findByKey(string $playthroughId, string $encounterKey): ?array
    {
        $row = $this->findRow($playthroughId, $encounterKey);

        return $row === null ? null : $this->view($row);
    }

    /** Whether an NPC is currently held in any in-flight combat encounter in this playthrough. */
    public function isNpcBusy(string $playthroughId, string $npcFormId): bool
    {
        return $this->anyBusy($playthroughId, [$npcFormId]);
    }

    /**
     * Returns confirmed combat encounter journal rows surviving the active save lineage.
     * Only confirmed `applied` receipts are ever emitted; unconfirmed/abandoned fights are omitted.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<string> $forms
     * @return list<array<string, mixed>>
     */
    public function visibleJournalRows(string $playthroughId, array $load, array $forms, int $limit = 100): array
    {
        if ($forms === []) {
            return [];
        }
        $visible = BglLifeDao::visible('ce');

        return $this->connection()->fetchAllAssociative(
            BglLifeDao::lineage() . ",
            selected AS (
                SELECT unnest(CAST(:forms AS text[])) AS npc_form_id
            ),
            confirmed AS (
                SELECT ce.encounter_id, ce.gamets, ce.created_at, ce.initiator_form_id, ce.target_form_id,
                       ce.result, ce.winning_side, ce.narrative,
                       COALESCE(MAX(pi.npc_name), ce.initiator_form_id) AS initiator_name,
                       COALESCE(MAX(pt.npc_name), ce.target_form_id) AS target_name,
                       MAX(r.gamets) AS receipt_gamets,
                       MAX(r.created_at) AS receipt_created_at,
                       MAX(r.detail) FILTER (WHERE r.kind = 'outcome' AND r.subject_key = ce.initiator_form_id) AS initiator_outcome,
                       MAX(r.detail) FILTER (WHERE r.kind = 'outcome' AND r.subject_key = ce.target_form_id) AS target_outcome,
                       COALESCE(SUM(CASE WHEN r.kind = 'loot' AND r.detail ~ '^[0-9]+$' THEN r.detail::int ELSE 0 END), 0) AS items_taken
                  FROM public.core_bgl_combat_encounter ce
                  JOIN public.core_bgl_combat_receipt r
                    ON r.encounter_id = ce.encounter_id AND r.status = 'applied'
                  LEFT JOIN public.core_bgl_combat_participant pi
                    ON pi.encounter_id = ce.encounter_id AND pi.npc_form_id = ce.initiator_form_id
                  LEFT JOIN public.core_bgl_combat_participant pt
                    ON pt.encounter_id = ce.encounter_id AND pt.npc_form_id = ce.target_form_id
                 WHERE ce.playthrough_id = :playthrough AND {$visible}
                   AND (
                       EXISTS (SELECT 1 FROM selected s WHERE s.npc_form_id = ce.initiator_form_id)
                       OR EXISTS (SELECT 1 FROM selected s WHERE s.npc_form_id = ce.target_form_id)
                   )
                 GROUP BY ce.encounter_id
            )
            SELECT encounter_id AS id,
                   GREATEST(gamets, receipt_gamets) AS gamets,
                   GREATEST(created_at, receipt_created_at) AS created_at,
                   CASE
                       WHEN EXISTS (SELECT 1 FROM selected s WHERE s.npc_form_id = initiator_form_id) THEN initiator_form_id
                       ELSE target_form_id
                   END AS npc_form_id,
                   'encounter' AS kind,
                   jsonb_build_object(
                       'initiator_form_id', initiator_form_id,
                       'target_form_id', target_form_id,
                       'initiator_name', initiator_name,
                       'target_name', target_name,
                       'initiator_outcome', initiator_outcome,
                       'target_outcome', target_outcome,
                       'result', result,
                       'winning_side', winning_side,
                       'items_taken', items_taken,
                       'narrative', narrative
                   )::text AS detail
              FROM confirmed
             ORDER BY gamets DESC, created_at DESC, id DESC
             LIMIT :limit",
            BglLifeDao::loadParameters($playthroughId, $load) + [
                'forms' => '{' . implode(',', $forms) . '}',
                'limit' => max(1, $limit),
            ],
            ['limit' => ParameterType::INTEGER]
        );
    }

    /** @return list<array<string, mixed>> */
    public function transitions(int $encounterId): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT transition_id, encounter_id, gamets, session_id, operation_id, gate, from_state, to_state, payload, created_at
               FROM public.core_bgl_combat_transition
              WHERE encounter_id = CAST(:id AS bigint)
              ORDER BY transition_id',
            ['id' => (string) $encounterId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function receipts(int $encounterId): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT receipt_id, encounter_id, operation_id, kind, subject_key, status, detail, gamets, session_id, created_at
               FROM public.core_bgl_combat_receipt
              WHERE encounter_id = CAST(:id AS bigint)
              ORDER BY receipt_id',
            ['id' => (string) $encounterId]
        );
    }

    public static function lootSubjectKey(string $sourceFormId, string $recipientFormId, string $itemPlugin, string $itemBaseId): string
    {
        return $sourceFormId . ':' . $recipientFormId . ':' . strtolower($itemPlugin) . ':' . strtoupper($itemBaseId);
    }

    public static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @param list<string> $forms */
    private function lockParticipants(string $playthroughId, array $forms): void
    {
        $sorted = array_values(array_unique($forms));
        sort($sorted, SORT_STRING);
        foreach ($sorted as $formId) {
            $this->connection()->executeQuery(
                "SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-combat:' || ? || ':' || ?, 0))",
                [$playthroughId, $formId]
            );
        }
    }

    /** @param list<string> $forms */
    private function anyBusy(string $playthroughId, array $forms, ?int $excludeEncounterId = null): bool
    {
        if ($forms === []) {
            return false;
        }
        $row = $this->connection()->fetchOne(
            "SELECT 1
               FROM public.core_bgl_combat_participant p
               JOIN public.core_bgl_combat_encounter e ON e.encounter_id = p.encounter_id
              WHERE e.playthrough_id = :playthrough
                AND e.state IN ('reserved', 'resolving', 'loot_pending')
                AND p.npc_form_id = ANY(CAST(:forms AS text[]))
                AND (CAST(:exclude AS bigint) IS NULL OR e.encounter_id <> CAST(:exclude AS bigint))
              LIMIT 1",
            [
                'playthrough' => $playthroughId,
                'forms' => '{' . implode(',', $forms) . '}',
                'exclude' => $excludeEncounterId === null ? null : (string) $excludeEncounterId,
            ]
        );

        return $row !== false;
    }

    /** @return array<string, mixed>|null */
    private function duplicateReceipt(array $row, string $operationId, string $kind, string $subject, string $status, string $detail): ?array
    {
        $stored = $this->connection()->fetchAssociative(
            'SELECT encounter_id, status, detail FROM public.core_bgl_combat_receipt
              WHERE operation_id = CAST(:op AS uuid) AND kind = :kind AND subject_key = :subject',
            ['op' => $operationId, 'kind' => $kind, 'subject' => $subject]
        );
        if ($stored === false) {
            return null;
        }
        $same = (int) $stored['encounter_id'] === $row['encounter_id']
            && (string) $stored['status'] === $status
            && (string) $stored['detail'] === $detail;

        return $same
            ? ['outcome' => self::ACCEPTED, 'changed' => false, 'encounter' => $this->view($row)]
            : $this->refused('mismatch', $row);
    }

    private function insertReceipt(
        int $encounterId,
        string $playthroughId,
        string $operationId,
        string $kind,
        string $subjectKey,
        string $status,
        string $detail,
        int $gamets,
        string $sessionId,
    ): void {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_bgl_combat_receipt (
                encounter_id, playthrough_id, operation_id, kind, subject_key, status, detail, gamets, session_id
             ) VALUES (
                CAST(:id AS bigint), :playthrough, CAST(:op AS uuid), :kind, :subject, :status, :detail, CAST(:gamets AS bigint), :session
             )',
            [
                'id' => (string) $encounterId,
                'playthrough' => $playthroughId,
                'op' => $operationId,
                'kind' => $kind,
                'subject' => $subjectKey,
                'status' => $status,
                'detail' => $detail,
                'gamets' => (string) $gamets,
                'session' => $sessionId,
            ]
        );
    }

    /** @param array<string, mixed> $payload */
    private function appendTransition(
        int $encounterId,
        string $playthroughId,
        int $gamets,
        string $sessionId,
        string $operationId,
        string $gate,
        ?string $fromState,
        string $toState,
        array $payload,
    ): void {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_bgl_combat_transition (
                encounter_id, playthrough_id, gamets, session_id, operation_id, gate, from_state, to_state, payload
             ) VALUES (
                CAST(:id AS bigint), :playthrough, CAST(:gamets AS bigint), :session, CAST(:op AS uuid),
                :gate, :from_state, :to_state, CAST(:payload AS jsonb)
             )',
            [
                'id' => (string) $encounterId,
                'playthrough' => $playthroughId,
                'gamets' => (string) $gamets,
                'session' => $sessionId,
                'op' => $operationId,
                'gate' => $gate,
                'from_state' => $fromState,
                'to_state' => $toState,
                'payload' => json_encode((object) $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]
        );
    }

    private function latestEvidence(int $encounterId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT GREATEST(
                COALESCE((SELECT MAX(gamets) FROM public.core_bgl_combat_transition WHERE encounter_id = CAST(:id AS bigint)), 0),
                COALESCE((SELECT MAX(gamets) FROM public.core_bgl_combat_receipt WHERE encounter_id = CAST(:id AS bigint)), 0)
             )',
            ['id' => (string) $encounterId]
        );
    }

    private function pruneTerminal(string $playthroughId): void
    {
        $this->connection()->executeStatement(
            "DELETE FROM public.core_bgl_combat_encounter
              WHERE encounter_id IN (
                  SELECT encounter_id FROM public.core_bgl_combat_encounter
                   WHERE playthrough_id = :playthrough AND state IN ('complete', 'abandoned')
                   ORDER BY gamets DESC, encounter_id DESC
                   OFFSET " . self::MAX_TERMINAL . '
              )',
            ['playthrough' => $playthroughId]
        );
    }

    /** @return array<string, mixed>|null */
    private function findRow(string $playthroughId, string $encounterKey): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT * FROM public.core_bgl_combat_encounter
              WHERE playthrough_id = :playthrough AND encounter_key = CAST(:key AS uuid)',
            ['playthrough' => $playthroughId, 'key' => $encounterKey]
        );

        return $row === false ? null : $this->typed($row);
    }

    /** @return array<string, mixed>|null */
    private function findForUpdate(string $playthroughId, string $encounterKey): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT * FROM public.core_bgl_combat_encounter
              WHERE playthrough_id = :playthrough AND encounter_key = CAST(:key AS uuid) FOR UPDATE',
            ['playthrough' => $playthroughId, 'key' => $encounterKey]
        );

        return $row === false ? null : $this->typed($row);
    }

    /** @return array<string, mixed> */
    private function mustFind(string $playthroughId, string $encounterKey): array
    {
        return $this->findRow($playthroughId, $encounterKey)
            ?? throw new RuntimeException('Combat encounter row disappeared after write.');
    }

    /** @return array<string, mixed> */
    private function typed(array $row): array
    {
        return [
            'encounter_id' => (int) $row['encounter_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'encounter_key' => (string) $row['encounter_key'],
            'gamets' => (int) $row['gamets'],
            'state' => (string) $row['state'],
            'initiator_form_id' => (string) $row['initiator_form_id'],
            'target_form_id' => (string) $row['target_form_id'],
            'planned_result' => (string) $row['planned_result'],
            'planned_winning_side' => (string) $row['planned_winning_side'],
            'result' => $row['result'] === null ? null : (string) $row['result'],
            'winning_side' => $row['winning_side'] === null ? null : (string) $row['winning_side'],
            'loot_status' => (string) $row['loot_status'],
            'outcome_operation_id' => (string) $row['outcome_operation_id'],
            'loot_operation_id' => $row['loot_operation_id'] === null ? null : (string) $row['loot_operation_id'],
            'expected_transition' => $row['expected_transition'] === null ? null : (string) $row['expected_transition'],
            'dispatch_session' => $row['dispatch_session'] === null ? null : (string) $row['dispatch_session'],
            'bound_session' => $row['bound_session'] === null ? null : (string) $row['bound_session'],
            'session_id' => (string) $row['session_id'],
            'generation' => (int) $row['generation'],
            'context_sequence' => (int) $row['context_sequence'],
            'narrative' => $row['narrative'] === null ? null : (string) $row['narrative'],
        ];
    }

    /** @return array<string, mixed> */
    private function view(array $row): array
    {
        return $row + [
            'latest_gamets' => $this->latestEvidence($row['encounter_id']),
            'participants' => $this->participantRows($row['encounter_id']),
            'loot' => $this->lootRows($row['encounter_id']),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function participantRows(int $encounterId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT npc_form_id, npc_plugin, npc_name, side, intended_outcome, applied_outcome, status
               FROM public.core_bgl_combat_participant
              WHERE encounter_id = CAST(:id AS bigint)
              ORDER BY participant_id',
            ['id' => (string) $encounterId]
        );

        return array_map(static fn (array $r): array => [
            'npc_form_id' => (string) $r['npc_form_id'],
            'npc_plugin' => (string) $r['npc_plugin'],
            'npc_name' => (string) $r['npc_name'],
            'side' => (string) $r['side'],
            'intended_outcome' => (string) $r['intended_outcome'],
            'applied_outcome' => $r['applied_outcome'] === null ? null : (string) $r['applied_outcome'],
            'status' => (string) $r['status'],
        ], $rows);
    }

    /** @return list<array<string, mixed>> */
    private function lootRows(int $encounterId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT loot_id, operation_id, source_form_id, recipient_form_id, item_plugin, item_base_id,
                    item_name, requested_count, applied_count, status, gamets
               FROM public.core_bgl_combat_loot
              WHERE encounter_id = CAST(:id AS bigint)
              ORDER BY loot_id',
            ['id' => (string) $encounterId]
        );

        return array_map(static fn (array $r): array => [
            'loot_id' => (int) $r['loot_id'],
            'operation_id' => (string) $r['operation_id'],
            'source_form_id' => (string) $r['source_form_id'],
            'recipient_form_id' => (string) $r['recipient_form_id'],
            'item_plugin' => (string) $r['item_plugin'],
            'item_base_id' => (string) $r['item_base_id'],
            'item_name' => (string) $r['item_name'],
            'requested_count' => (int) $r['requested_count'],
            'applied_count' => (int) $r['applied_count'],
            'status' => (string) $r['status'],
            'gamets' => (int) $r['gamets'],
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    private function findLootLine(
        int $encounterId,
        string $operationId,
        string $sourceFormId,
        string $recipientFormId,
        string $itemPlugin,
        string $itemBaseId,
    ): ?array {
        $row = $this->connection()->fetchAssociative(
            'SELECT loot_id, requested_count, applied_count, status
               FROM public.core_bgl_combat_loot
              WHERE encounter_id = CAST(:id AS bigint) AND operation_id = CAST(:op AS uuid)
                AND source_form_id = :source AND recipient_form_id = :recipient
                AND lower(item_plugin) = lower(:plugin) AND upper(item_base_id) = upper(:base_id)',
            [
                'id' => (string) $encounterId,
                'op' => $operationId,
                'source' => $sourceFormId,
                'recipient' => $recipientFormId,
                'plugin' => $itemPlugin,
                'base_id' => $itemBaseId,
            ]
        );
        if ($row === false) {
            return null;
        }

        return [
            'loot_id' => (int) $row['loot_id'],
            'requested_count' => (int) $row['requested_count'],
            'applied_count' => (int) $row['applied_count'],
            'status' => (string) $row['status'],
        ];
    }

    /** @param list<array<string, mixed>> $participants */
    private function computeLootAvailability(array $participants, string $winningSide): string
    {
        if (!in_array($winningSide, ['aggressor', 'defender'], true)) {
            return 'not_available';
        }
        foreach ($participants as $participant) {
            if ($participant['side'] !== $winningSide && in_array($participant['applied_outcome'], self::DEFEATED, true)) {
                return 'available';
            }
        }

        return 'not_available';
    }

    /**
     * @param list<array<string, mixed>> $participants
     * @param list<array{source_form_id: string, recipient_form_id: string, item_plugin: string, item_base_id: string, item_name: string, count: int}> $lines
     */
    private function lootLinesEligible(array $participants, string $winningSide, array $lines): bool
    {
        if (!in_array($winningSide, ['aggressor', 'defender'], true)) {
            return false;
        }
        $byForm = [];
        foreach ($participants as $participant) {
            $byForm[$participant['npc_form_id']] = $participant;
        }
        foreach ($lines as $line) {
            $source = $byForm[$line['source_form_id']] ?? null;
            $recipient = $byForm[$line['recipient_form_id']] ?? null;
            if ($source === null || $recipient === null) {
                return false;
            }
            if ($source['side'] === $winningSide || !in_array($source['applied_outcome'], self::DEFEATED, true)) {
                return false;
            }
            if ($recipient['side'] !== $winningSide) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $participants
     * @return list<array{npc_form_id: string, npc_plugin: string, npc_name: string, side: string, intended_outcome: string}>
     */
    private function normalizeRoster(array $participants, string $initiatorFormId, string $targetFormId): array
    {
        if (count($participants) < 2 || count($participants) > self::MAX_PARTICIPANTS) {
            throw new InvalidArgumentException('An encounter requires between 2 and ' . self::MAX_PARTICIPANTS . ' participants.');
        }
        $byForm = [];
        $sides = [];
        foreach ($participants as $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Each participant must be an array.');
            }
            $form = $this->requireFormId($entry['npc_form_id'] ?? null, 'npc_form_id');
            if (isset($byForm[$form])) {
                throw new InvalidArgumentException('Duplicate participant form ID.');
            }
            $side = $entry['side'] ?? null;
            if ($side !== 'aggressor' && $side !== 'defender') {
                throw new InvalidArgumentException('Participant side must be aggressor or defender.');
            }
            $intended = $entry['intended_outcome'] ?? null;
            if (!is_string($intended) || !in_array($intended, self::OUTCOMES, true)) {
                throw new InvalidArgumentException('Participant intended_outcome is invalid.');
            }
            $plugin = is_string($entry['npc_plugin'] ?? null) && $entry['npc_plugin'] !== ''
                ? $this->requirePlugin($entry['npc_plugin']) : 'Fallout4.esm';
            $name = is_string($entry['npc_name'] ?? null) ? mb_substr(trim($entry['npc_name']), 0, 128, 'UTF-8') : '';
            $byForm[$form] = [
                'npc_form_id' => $form,
                'npc_plugin' => $plugin,
                'npc_name' => $name,
                'side' => $side,
                'intended_outcome' => $intended,
            ];
            $sides[$side] = true;
        }
        if (!isset($byForm[$initiatorFormId], $byForm[$targetFormId])
            || $byForm[$initiatorFormId]['side'] !== 'aggressor'
            || $byForm[$targetFormId]['side'] !== 'defender'
            || count($sides) !== 2) {
            throw new InvalidArgumentException('Initiator must be aggressor, target must be defender, and both sides must be present.');
        }
        ksort($byForm, SORT_STRING);

        return array_values($byForm);
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array{source_form_id: string, recipient_form_id: string, item_plugin: string, item_base_id: string, item_name: string, count: int}>
     */
    private function normalizeLootLines(array $lines): array
    {
        if ($lines === [] || count($lines) > self::MAX_LOOT_LINES) {
            throw new InvalidArgumentException('Loot requires between 1 and ' . self::MAX_LOOT_LINES . ' lines.');
        }
        $normalized = [];
        $seen = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Each loot line must be an array.');
            }
            $source = $this->requireFormId($line['source_form_id'] ?? null, 'source_form_id');
            $recipient = $this->requireFormId($line['recipient_form_id'] ?? null, 'recipient_form_id');
            if ($source === $recipient) {
                throw new InvalidArgumentException('Loot source and recipient must differ.');
            }
            $plugin = $this->requirePlugin($line['item_plugin'] ?? null);
            $baseId = $this->requireLocalRef($line['item_base_id'] ?? null);
            $count = $line['count'] ?? null;
            if (!is_int($count) || $count < 1 || $count > 999) {
                throw new InvalidArgumentException('Loot count must be an integer between 1 and 999.');
            }
            $subject = self::lootSubjectKey($source, $recipient, $plugin, $baseId);
            if (isset($seen[$subject])) {
                throw new InvalidArgumentException('Duplicate loot line subject.');
            }
            $seen[$subject] = true;
            $normalized[] = [
                'source_form_id' => $source,
                'recipient_form_id' => $recipient,
                'item_plugin' => $plugin,
                'item_base_id' => $baseId,
                'item_name' => is_string($line['item_name'] ?? null) ? mb_substr(trim($line['item_name']), 0, 160, 'UTF-8') : '',
                'count' => $count,
            ];
        }

        return $normalized;
    }

    /** @return array{outcome: string, reason: string, encounter?: array<string, mixed>} */
    private function refused(string $reason, ?array $row = null): array
    {
        $out = ['outcome' => self::REJECTED, 'reason' => $reason];
        if ($row !== null) {
            $out['encounter'] = $this->view($row);
        }

        return $out;
    }

    private function requireScopeString(mixed $value, string $field): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 128) {
            throw new InvalidArgumentException("Encounter {$field} must be a non-empty string up to 128 bytes.");
        }

        return $value;
    }

    private function requireUuid(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match(self::UUID, $value) !== 1) {
            throw new InvalidArgumentException("Encounter {$field} must be a lowercase UUID.");
        }

        return $value;
    }

    private function requireFormId(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match(self::FORM_ID, $value) !== 1) {
            throw new InvalidArgumentException("Encounter {$field} must be a placed NPC form ID (0xXXXXXXXX).");
        }

        return $value;
    }

    private function requirePlugin(mixed $value): string
    {
        if (!is_string($value) || strlen($value) < 5 || strlen($value) > 255 || preg_match(self::PLUGIN, $value) !== 1) {
            throw new InvalidArgumentException('Plugin filename must be a valid .esm, .esp, or .esl file.');
        }

        return $value;
    }

    private function requireLocalRef(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Local form reference must be a string.');
        }
        $normalized = strtoupper(str_starts_with($value, '0x') || str_starts_with($value, '0X') ? substr($value, 2) : $value);
        if (preg_match(self::LOCAL_REF, $normalized) !== 1) {
            throw new InvalidArgumentException('Local form reference must be 00XXXXXX (nonzero).');
        }

        return $normalized;
    }

    private function requirePositiveInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1 || $value > self::GAMETS_MAX) {
            throw new InvalidArgumentException("Encounter {$field} must be a positive integer.");
        }

        return $value;
    }

    private function requireGamets(mixed $value): int
    {
        if (!is_int($value) || $value < 0 || $value > self::GAMETS_MAX) {
            throw new InvalidArgumentException('Encounter gamets must be between 0 and ' . self::GAMETS_MAX . '.');
        }

        return $value;
    }
}

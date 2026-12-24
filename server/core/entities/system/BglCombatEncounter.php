<?php

/**
 * Application-facing access to Background Life combat encounters, receipts, and loot ledger
 * (public.core_bgl_combat_* tables; distinct from public.core_bgl_encounter social meetings).
 */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglCombatEncounterDao;

final class BglCombatEncounter
{
    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{npc_form_id: string, npc_plugin?: string, npc_name?: string, side: string, intended_outcome: string}> $participants
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public static function reserveOutcome(
        ?object $db,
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
        return BglCombatEncounterDao::current($db)->reserveOutcome(
            $playthroughId,
            $load,
            $initiatorFormId,
            $targetFormId,
            $plannedResult,
            $plannedWinningSide,
            $participants,
            $observationId,
            $narrative
        );
    }

    /** @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>} */
    public static function advance(
        ?object $db,
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        string $expectedTransition,
        int $gamets,
    ): array {
        return BglCombatEncounterDao::current($db)->advance(
            $playthroughId,
            $sessionId,
            $encounterKey,
            $operationId,
            $expectedTransition,
            $gamets
        );
    }

    /** @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>} */
    public static function acknowledgeOutcome(
        ?object $db,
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
        return BglCombatEncounterDao::current($db)->acknowledgeOutcome(
            $playthroughId,
            $sessionId,
            $encounterKey,
            $operationId,
            $expectedTransition,
            $npcFormId,
            $status,
            $intendedOutcome,
            $appliedOutcome,
            $gamets
        );
    }

    /**
     * @param list<array{source_form_id: string, recipient_form_id: string, item_plugin: string, item_base_id: string, item_name?: string, count: int}> $lines
     * @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>}
     */
    public static function reserveLoot(
        ?object $db,
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        int $gamets,
        array $lines,
        ?string $operationId = null,
    ): array {
        return BglCombatEncounterDao::current($db)->reserveLoot(
            $playthroughId,
            $sessionId,
            $encounterKey,
            $gamets,
            $lines,
            $operationId
        );
    }

    /** @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>} */
    public static function acknowledgeLoot(
        ?object $db,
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
        return BglCombatEncounterDao::current($db)->acknowledgeLoot(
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
            $gamets
        );
    }

    /** @return array{outcome: string, reason?: string, changed?: bool, encounter?: array<string, mixed>} */
    public static function declineLoot(
        ?object $db,
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        int $gamets,
    ): array {
        return BglCombatEncounterDao::current($db)->declineLoot($playthroughId, $sessionId, $encounterKey, $gamets);
    }

    public static function abandonInFlight(
        ?object $db,
        string $playthroughId,
        string $sessionId,
        int $gamets,
        ?string $exceptSession = null,
    ): int {
        return BglCombatEncounterDao::current($db)->abandonInFlight($playthroughId, $sessionId, $gamets, $exceptSession);
    }

    /** @return array<string, mixed>|null */
    public static function nextResumable(?object $db, string $playthroughId, string $sessionId): ?array
    {
        return BglCombatEncounterDao::current($db)->nextResumable($playthroughId, $sessionId);
    }

    /** @return array<string, mixed>|null */
    public static function findByKey(?object $db, string $playthroughId, string $encounterKey): ?array
    {
        return BglCombatEncounterDao::current($db)->findByKey($playthroughId, $encounterKey);
    }

    public static function isNpcBusy(?object $db, string $playthroughId, string $npcFormId): bool
    {
        return BglCombatEncounterDao::current($db)->isNpcBusy($playthroughId, $npcFormId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<string> $forms
     * @return list<array<string, mixed>>
     */
    public static function visibleJournalRows(?object $db, string $playthroughId, array $load, array $forms, int $limit = 100): array
    {
        return BglCombatEncounterDao::current($db)->visibleJournalRows($playthroughId, $load, $forms, $limit);
    }
}

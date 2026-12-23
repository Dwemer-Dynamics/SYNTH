<?php

// Background Life encounters and conversations between NPCs as managers read and write them (core_bgl_encounter). Workers
// and the web API pass null for $db.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglEncounterDao;

/** Meetings of roster NPCs with each other and with the player, as the loaded save sees them. */
final class BglEncounter
{
    /** @return list<array<string, mixed>> */
    public static function recentSamples(?object $db, string $playthroughId, int $freshSeconds): array
    {
        return BglEncounterDao::current($db)->recentSamples($playthroughId, $freshSeconds);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return array{id: int, pending: bool}|null
     */
    public static function record(?object $db, string $playthroughId, array $load, string $npcFormId, string $npcName,
        ?string $otherFormId, string $otherName, string $place, int $gap, bool $talk, int $dayStart, int $perDay): ?array
    {
        return BglEncounterDao::current($db)->record($playthroughId, $load, $npcFormId, $npcName, $otherFormId, $otherName, $place,
            $gap, $talk, $dayStart, $perDay);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{id: int, npc_form_id: string, npc_name: string, other_form_id: string, other_name: string, place_name: string,
     *     gamets: int, session_id: string, generation: int, sequence: int, npc_plugin: ?string, other_plugin: ?string}|null
     */
    public static function pendingConversation(?object $db, string $playthroughId, array $load, int $since): ?array
    {
        return BglEncounterDao::current($db)->pendingConversation($playthroughId, $load, $since);
    }

    /** @param list<array{speaker: string, text: string}>|null $lines */
    public static function finishConversation(?object $db, int $id, string $status, ?array $lines, ?string $summary, ?string $error): bool
    {
        return BglEncounterDao::current($db)->finishConversation($id, $status, $lines, $summary, $error);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, with: string, with_form_id: ?string, place_name: string, gamets: int, conversation: string, summary: ?string, lines: list<array{speaker: string, text: string}>}>
     */
    public static function forNpc(?object $db, string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        return BglEncounterDao::current($db)->forNpc($playthroughId, $npcFormId, $load, $since, $limit);
    }

    public static function talksLastHour(?object $db): int
    {
        return BglEncounterDao::current($db)->talksLastHour();
    }
}

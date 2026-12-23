<?php

// An NPC's recent history and the private notes the NPC editor told it, as pages, managers and prompts see them.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcEditorEventDao;
use Synth\Core\DbManager\Dao\NpcRecentHistoryDao;

final class NpcRecentHistory
{
    /** One page of the NPC's events in the playthrough, newest first (see NpcRecentHistoryDao::page). */
    public static function page(string $playthroughId, string $npcName, int $actorIdentityId, array $excludedTypes, int $limit,
        int $offset): array
    {
        return NpcRecentHistoryDao::current()->page($playthroughId, $npcName, $actorIdentityId, $excludedTypes, $limit, $offset);
    }

    /** The newest editor notes a native history reader was told, oldest first. */
    public static function notesForReader(object $db, string $cte, int $limit): array
    {
        return NpcRecentHistoryDao::current($db)->notesForReader($cte, $limit);
    }

    /** How many earlier requests a native history reader answered to the player aloud, at most $limit. */
    public static function exchangesWithPlayer(object $db, string $cte, string $requestId, int $limit): int
    {
        return NpcRecentHistoryDao::current($db)->exchangesWithPlayer($cte, $requestId, $limit);
    }

    /** NpcEditorEvent's write: one note for the bound recipients in its own transaction, or the owner's copy removed. */
    public static function writeNote(array $scope, array $bindings, ?string $body, ?int $eventId): array
    {
        return NpcEditorEventDao::current()->write($scope, $bindings, $body, $eventId);
    }
}

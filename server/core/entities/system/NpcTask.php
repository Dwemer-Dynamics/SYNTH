<?php

// The tasks NPCs took on in conversation as managers read and write them (core_npc_task). $db is the request's legacy
// session when the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcTaskDao;

/** One placed NPC's commitments per playthrough (form id and origin plugin): open until done, failed, dropped or expired. */
final class NpcTask
{
    public const KINDS = ['go', 'meet', 'fetch', 'deliver', 'wait', 'other'];
    public const OUTCOMES = ['done', 'failed', 'dropped'];

    /** @return list<array<string, mixed>> the tasks open at $gamets, with their row versions */
    public static function open(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets, int $limit): array
    {
        return NpcTaskDao::current($db)->open($playthroughId, $npcFormId, $npcPlugin, $gamets, $limit);
    }

    /** @return list<array<string, mixed>> */
    public static function recentlyClosed(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets,
        int $limit): array
    {
        return NpcTaskDao::current($db)->recentlyClosed($playthroughId, $npcFormId, $npcPlugin, $gamets, $limit);
    }

    public static function add(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $kind, string $text, int $gamets, ?int $dueGamets): int
    {
        return NpcTaskDao::current($db)->add($playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $gamets, $dueGamets);
    }

    public static function close(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, int $id, string $version,
        string $state, int $gamets): bool
    {
        return NpcTaskDao::current($db)->close($playthroughId, $npcFormId, $npcPlugin, $id, $version, $state, $gamets);
    }

    /** @return list<array<string, mixed>> the tasks that expired now */
    public static function expire(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets): array
    {
        return NpcTaskDao::current($db)->expire($playthroughId, $npcFormId, $npcPlugin, $gamets);
    }

    /** Runs $work under the request session's advisory lock, in the caller's transaction or its own. */
    public static function underSessionLock(?object $db, string $sessionId, \Closure $work): mixed
    {
        return NpcTaskDao::current($db)->underSessionLock($sessionId, $work);
    }
}

<?php

// The tasks NPCs took on in conversation as managers read and write them (core_npc_task). $db is the request's legacy
// session when the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcTaskDao;

/** One NPC's commitments per playthrough: open until done, failed, dropped or expired. */
final class NpcTask
{
    public const KINDS = ['go', 'meet', 'fetch', 'deliver', 'wait', 'other'];
    public const OUTCOMES = ['done', 'failed', 'dropped'];

    /** @return list<array<string, mixed>> */
    public static function open(?object $db, string $playthroughId, string $npcFormId, int $limit): array
    {
        return NpcTaskDao::current($db)->open($playthroughId, $npcFormId, $limit);
    }

    /** @return list<array<string, mixed>> */
    public static function recentlyClosed(?object $db, string $playthroughId, string $npcFormId, int $gamets, int $limit): array
    {
        return NpcTaskDao::current($db)->recentlyClosed($playthroughId, $npcFormId, $gamets, $limit);
    }

    public static function add(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $kind, string $text, int $gamets, ?int $dueGamets): int
    {
        return NpcTaskDao::current($db)->add($playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $gamets, $dueGamets);
    }

    public static function close(?object $db, string $playthroughId, string $npcFormId, int $id, string $state, int $gamets): bool
    {
        return NpcTaskDao::current($db)->close($playthroughId, $npcFormId, $id, $state, $gamets);
    }

    /** @return list<array<string, mixed>> the tasks that expired now */
    public static function expire(?object $db, string $playthroughId, string $npcFormId, int $gamets): array
    {
        return NpcTaskDao::current($db)->expire($playthroughId, $npcFormId, $gamets);
    }
}

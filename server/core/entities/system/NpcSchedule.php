<?php

// The NPCs' daily routines as managers read and write them (core_npc_schedule). $db is the request's legacy session when
// the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcScheduleDao;

/** At most one sleep and one work entry per NPC and playthrough. */
final class NpcSchedule
{
    public const ACTIVITIES = ['sleep', 'work'];

    /** @return list<array<string, mixed>> */
    public static function forNpc(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin): array
    {
        return NpcScheduleDao::current($db)->forNpc($playthroughId, $npcFormId, $npcPlugin);
    }

    /** @return list<array<string, mixed>> */
    public static function forPlaythrough(?object $db, string $playthroughId, int $limit): array
    {
        return NpcScheduleDao::current($db)->forPlaythrough($playthroughId, $limit);
    }

    /** @param array{name: string, location_form_id: string, location_plugin: string}|null $place */
    public static function set(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $activity, int $startMinute, int $endMinute, ?array $place, ?string &$overlap = null): bool
    {
        return NpcScheduleDao::current($db)->set($playthroughId, $npcFormId, $npcPlugin, $npcName,
            $activity, $startMinute, $endMinute, $place, $overlap);
    }

    public static function clear(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, ?string $activity): int
    {
        return NpcScheduleDao::current($db)->clear($playthroughId, $npcFormId, $npcPlugin, $activity);
    }
}

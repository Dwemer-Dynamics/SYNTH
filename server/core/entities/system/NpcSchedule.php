<?php

// The NPCs' daily routines as managers read and write them (core_npc_schedule). $db is the request's legacy session when
// the caller holds its transaction.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcScheduleDao;

/** At most one sleep, one work and one meet entry per NPC and playthrough. */
final class NpcSchedule
{
    public const ACTIVITIES = ['sleep', 'work'];

    /** The one-time meeting with the player (once_day set). */
    public const MEET = 'meet';

    public const GAMETS_PER_DAY = NpcScheduleDao::GAMETS_PER_DAY;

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

    /** @return list<array<string, mixed>> */
    public static function recentOwnChanges(?object $db, string $playthroughId, int $minutes, int $limit): array
    {
        return NpcScheduleDao::current($db)->recentOwnChanges($playthroughId, $minutes, $limit);
    }

    /** @param array{name: string, location_form_id: string, location_plugin: string}|null $place */
    public static function set(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $activity, int $startMinute, int $endMinute, ?array $place, ?string &$overlap = null, ?int $onceDay = null,
        bool $authored = false): bool
    {
        return NpcScheduleDao::current($db)->set($playthroughId, $npcFormId, $npcPlugin, $npcName,
            $activity, $startMinute, $endMinute, $place, $overlap, $onceDay, $authored);
    }

    /** @return array{0: int, 1: int} the game time [from, to) of a meeting window on game day $day */
    public static function meetingWindow(int $day, int $startMinute, int $endMinute): array
    {
        return NpcScheduleDao::meetingWindow($day, $startMinute, $endMinute);
    }

    /** @param array{session_id: string, generation: int, sequence: int} $load */
    public static function closeMeetings(?object $db, string $playthroughId, int $now, array $load, ?string $npcFormId = null): int
    {
        return NpcScheduleDao::current($db)->closeMeetings($playthroughId, $now, $load, $npcFormId);
    }

    public static function recordArrival(?object $db, string $playthroughId, int $id, int $revision, int $day, int $gamets): bool
    {
        return NpcScheduleDao::current($db)->recordArrival($playthroughId, $id, $revision, $day, $gamets);
    }

    public static function rewind(?object $db, string $playthroughId, int $gamets): int
    {
        return NpcScheduleDao::current($db)->rewind($playthroughId, $gamets);
    }

    public static function clear(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, ?string $activity,
        bool $keepAuthored = false): int
    {
        return NpcScheduleDao::current($db)->clear($playthroughId, $npcFormId, $npcPlugin, $activity, $keepAuthored);
    }
}

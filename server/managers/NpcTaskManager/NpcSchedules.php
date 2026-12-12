<?php

/**
 * Hands the playthrough's daily routines (core_npc_schedule) to a flat game that applies them (capability
 * npc.schedules). Every context_accepted status of such a game carries the whole list as npc_schedules, at most
 * MAX_ENTRIES, so a load, a reconnect or a new Set_Schedule reaches the game with its next context publication. The
 * game, not the server, watches its own clock and sends each loaded NPC to bed or to work (client/src/client/npc_schedule.hpp).
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\NpcSchedule;
use Synth\Lib\Logger;
use Throwable;

final class NpcSchedules
{
    public const CAPABILITY = 'npc.schedules';

    /** The most entries one status carries (two per NPC). */
    public const MAX_ENTRIES = 32;

    /** True for a v2 flat event that lists the capability; VR never lists it. */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array(self::CAPABILITY, is_array($event['capabilities'] ?? null) ? $event['capabilities'] : [], true);
    }

    /**
     * The npc_schedules value of a context_accepted status, or null when the event does not get one. A read failure
     * sends nothing, so the game keeps the list it has.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function forStatus(?object $db, array $event): ?array
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        if (($event['type'] ?? '') !== 'context' || !self::supported($event) || !is_string($playthrough) || $playthrough === '') {
            return null;
        }
        try {
            $entries = [];
            foreach (NpcSchedule::forPlaythrough($db, $playthrough, self::MAX_ENTRIES) as $row) {
                $entry = [
                    'schedule_id' => 'npc-schedule-' . $row['id'],
                    'revision' => $row['revision'],
                    'actor' => ['form_id' => $row['npc_form_id'], 'origin_plugin' => $row['npc_plugin'], 'playthrough_id' => $playthrough,
                        'display_name' => $row['npc_name']],
                    'activity' => $row['activity'],
                    'start_minute' => $row['start_minute'],
                    'end_minute' => $row['end_minute'],
                ];
                if ($row['place'] !== null) {
                    $entry['location_form_id'] = $row['place']['location_form_id'];
                    $entry['location_origin_plugin'] = $row['place']['location_plugin'];
                }
                $entries[] = $entry;
            }

            return $entries;
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'NpcSchedules', 'Routines were not read for the game (' . $exception::class . ').');

            return null;
        }
    }

    /** True when two windows of the game day share a minute; a window may cross midnight. */
    public static function overlaps(int $startA, int $endA, int $startB, int $endB): bool
    {
        $minutes = static function (int $start, int $end): array {
            return $start < $end ? [[$start, $end]] : [[$start, 1440], [0, $end]];
        };
        foreach ($minutes($startA, $endA) as [$a0, $a1]) {
            foreach ($minutes($startB, $endB) as [$b0, $b1]) {
                if ($a0 < $b1 && $b0 < $a1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** "22:00-06:00" for a window. */
    public static function window(int $start, int $end): string
    {
        return sprintf('%02d:%02d-%02d:%02d', intdiv($start, 60), $start % 60, intdiv($end, 60), $end % 60);
    }
}

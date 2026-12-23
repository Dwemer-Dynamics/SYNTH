<?php

/**
 * Hands the playthrough's daily routines (core_npc_schedule) to a flat game that applies them (capability
 * npc.schedules). Every context_accepted status of such a game carries the whole list as npc_schedules, at most
 * MAX_ENTRIES, so a load, a reconnect or a new Set_Schedule reaches the game with its next context publication. The
 * game, not the server, watches its own clock and sends each loaded NPC to bed or to work (client/src/client/npc_schedule.hpp).
 *
 * One-time meetings with the player (activity meet, NPC_MEETINGS_ENABLED, off by default) ride the same list with their
 * game day (once_day) while undecided and not past. After the window each one is decided once (closeMeetings): met, no_show
 * when the game reported the NPC at the place (schedule_arrival, recordArrival), else npc_missed. Loading a save from
 * before an outcome or an arrival forgets it (rewind).
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\NpcSchedule;
use Synth\Lib\Logger;
use Throwable;

final class NpcSchedules
{
    public const CAPABILITY = 'npc.schedules';

    /** The most entries one status carries (up to three per NPC). */
    public const MAX_ENTRIES = 32;

    public const MEETINGS_SETTING = 'NPC_MEETINGS_ENABLED';
    public const CONVERSATION_SETTING = 'NPC_ROUTINES_IN_CONVERSATION';
    public const CHANGE_YOURS_SETTING = 'NPC_ROUTINES_CHANGE_YOURS';

    /** Whether one-time meetings with the player are on (NPC_MEETINGS_ENABLED, default off; off when settings are unreadable). */
    public static function meetingsEnabled(): bool
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::MEETINGS_SETTING) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether NPCs set and clear their own plans while talking (default on; on when settings are unreadable). */
    public static function inConversation(): bool
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::CONVERSATION_SETTING) !== false;
        } catch (Throwable) {
            return true;
        }
    }

    /** Whether NPCs may change or clear an entry the player set (default on; on when settings are unreadable). */
    public static function mayChangeYours(): bool
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective(self::CHANGE_YOURS_SETTING) !== false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Set_Schedule's parameters as offered on this request: without the meet activity and its day while meetings are off.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public static function offeredParameters(array $parameters): array
    {
        if (self::meetingsEnabled() || !is_array($parameters['properties']['activity']['enum'] ?? null)) {
            return $parameters;
        }
        $parameters['properties']['activity']['enum'] = array_values(array_diff($parameters['properties']['activity']['enum'],
            [NpcSchedule::MEET]));
        $parameters['properties']['activity']['description'] = 'What the routine entry is for.';
        unset($parameters['properties']['day']);

        return $parameters;
    }

    /**
     * The load an event reads history through: its session, generation and context sequence (a context event's own
     * snapshot), or null.
     *
     * @return array{session_id: string, generation: int, sequence: int}|null
     */
    public static function load(array $event): ?array
    {
        $sequence = ($event['type'] ?? '') === 'context' ? ($event['payload']['snapshot_sequence'] ?? null) : ($event['context_sequence'] ?? null);

        return is_string($event['session_id'] ?? null) && is_int($event['generation'] ?? null) && is_int($sequence) && $sequence > 0
            ? ['session_id' => $event['session_id'], 'generation' => $event['generation'], 'sequence' => $sequence] : null;
    }

    /**
     * Context admission: stores the game's report that a meeting's NPC reached its place (payload.schedule_arrival of a
     * flat context that lists npc.schedules) while meetings are on. A report for a changed, decided or unknown meeting
     * stores nothing.
     */
    public static function recordArrival(?object $db, array $event): void
    {
        $arrival = $event['payload']['schedule_arrival'] ?? null;
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        if (!self::validArrival($arrival) || !self::supported($event) || !self::meetingsEnabled() || !is_string($playthrough)) {
            return;
        }
        NpcSchedule::recordArrival($db, $playthrough, (int) substr($arrival['schedule_id'], strlen('npc-schedule-')),
            $arrival['revision'], $arrival['day'], self::gamets($event));
    }

    /** Context admission, first context of a load: forgets meeting outcomes and arrivals after the loaded game time. */
    public static function rewind(?object $db, array $event): void
    {
        $playthrough = $event['payload']['playthrough_id'] ?? null;
        $gamets = self::gamets($event);
        if (is_string($playthrough) && $playthrough !== '' && $gamets > 0) {
            NpcSchedule::rewind($db, $playthrough, $gamets);
        }
    }

    /** True for a well-formed schedule_arrival value (protocol v2 context.schema.json). */
    public static function validArrival(mixed $arrival): bool
    {
        return is_array($arrival) && count($arrival) === 3 && is_string($arrival['schedule_id'] ?? null)
            && preg_match('/^npc-schedule-[1-9][0-9]{0,15}$/D', $arrival['schedule_id']) === 1
            && is_int($arrival['revision'] ?? null) && $arrival['revision'] >= 1
            && is_int($arrival['day'] ?? null) && $arrival['day'] >= 0 && $arrival['day'] <= 100000;
    }

    /** A context event's game time (world.game_time_ticks), or 0. */
    private static function gamets(array $event): int
    {
        $ticks = $event['payload']['world']['game_time_ticks'] ?? null;

        return is_int($ticks) && $ticks > 0 ? $ticks : 0;
    }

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
            $meetings = self::meetingsEnabled();
            $now = self::gamets($event);
            $load = self::load($event);
            if ($meetings && $load !== null) {
                NpcSchedule::closeMeetings($db, $playthrough, $now, $load);
            }
            $today = intdiv($now, NpcSchedule::GAMETS_PER_DAY);
            $entries = [];
            foreach (NpcSchedule::forPlaythrough($db, $playthrough, self::MAX_ENTRIES) as $row) {
                // A meeting goes to the game only while meetings are on, it is undecided and its day has not passed.
                if ($row['activity'] === NpcSchedule::MEET
                    && (!$meetings || $row['meeting_outcome'] !== null || $now <= 0 || $row['once_day'] < $today)) {
                    continue;
                }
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
                if ($row['once_day'] !== null) {
                    $entry['once_day'] = $row['once_day'];
                }
                $entries[] = $entry;
            }

            if ($meetings && $load && count($entries) < self::MAX_ENTRIES) {
                Errands::append($db, $event, $entries);
            }
            // A running script directs its NPCs alone; their routine comes back when it ends.
            $claimed = $entries === [] ? [] : AutomationRun::claimedActors($playthrough);

            return $claimed === [] ? $entries : array_values(array_filter($entries, static fn (array $entry): bool =>
                !in_array(strtolower("{$entry['actor']['form_id']}|{$entry['actor']['origin_plugin']}"), $claimed, true)));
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

<?php

/**
 * Writes <npc_tasks> for the responding NPC's prompt: its open tasks (numbered, as Resolve_Task names them), the ones
 * that closed in the last game day, its daily routine, its meeting with the player (upcoming, or for one game day how
 * it went) and the places it remembers. Reading it first expires the open tasks whose deadline passed and decides its
 * meeting once the window ended (NpcSchedules, NPC_MEETINGS_ENABLED). Only a placed NPC that is the request's captured
 * target gets it, never the narrator. Every read is that NPC's own (playthrough, form id and plugin) at the current game time. The numbered list it shows is
 * the only one Resolve_Task may close on this request (NpcTaskActions::holdOffer). Any failure writes nothing and the
 * turn goes on without the section.
 */
declare(strict_types=1);

namespace Synth\Managers\NpcTaskManager;

use Synth\Core\Entities\System\NpcPlace;
use Synth\Core\Entities\System\NpcSchedule;
use Synth\Core\Entities\System\NpcTask;
use Synth\Lib\Logger;
use Throwable;

final class NpcRoutinePrompt
{
    /** How long a closed task is still shown, in gamets (one game day). */
    private const CLOSED_WINDOW = 10000000;

    private const CLOSED_SHOWN = 3;

    private const SAID = ['done' => 'done', 'failed' => 'failed', 'dropped' => 'given up', 'expired' => 'ran out of time'];

    /** How a decided meeting reads, in the NPC's own words ({player} and {place} filled in). */
    private const MET = [
        'met' => 'I met {player} at {place} as agreed.',
        'no_show' => 'I waited for {player} at {place} but they never came.',
        'npc_missed' => 'I could not get to {place} in time.',
    ];

    public static function forCurrentRequest(): string
    {
        NpcTaskActions::forgetOffer();
        try {
            if (function_exists('synth_protocol_response_is_narrator') && synth_protocol_response_is_narrator()) {
                return '';
            }
            $owner = NpcTaskActions::owner(null);
            if ($owner === null || strcasecmp($owner['name'], trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''))) !== 0) {
                return '';
            }

            return self::section(\Synth\Bootstrap::db() ?? null, $owner);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'NpcRoutinePrompt', 'The NPC task section was left out (' . $exception::class . ').');

            return '';
        }
    }

    /** @param array{playthrough: string, form_id: string, plugin: string, gamets: int} $owner */
    private static function section(?object $db, array $owner): string
    {
        $now = $owner['gamets'];
        $open = [];
        if ($now > 0) {
            // Only the request that still owns its turn expires anything; otherwise the overdue rows are just not shown.
            try {
                NpcTaskActions::ownedWrite($db, static fn (): array => NpcTask::expire($db, $owner['playthrough'],
                    $owner['form_id'], $owner['plugin'], $now));
            } catch (Throwable $exception) {
                Logger::log(Logger::INFO, 'NpcRoutinePrompt', 'Overdue tasks were not expired (' . $exception::class . ').');
            }
            $load = NpcSchedules::load(\Synth\Bootstrap::requestEvent()['json'] ?? []);
            if ($load !== null && NpcSchedules::meetingsEnabled()) {
                try {
                    NpcTaskActions::ownedWrite($db, static fn (): int => NpcSchedule::closeMeetings($db, $owner['playthrough'],
                        $now, $load, $owner['form_id']));
                } catch (Throwable $exception) {
                    Logger::log(Logger::INFO, 'NpcRoutinePrompt', 'The meeting was not decided (' . $exception::class . ').');
                }
            }
            $open = NpcTask::open($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'], $now,
                NpcTaskActions::MAX_OPEN_TASKS);
        }
        $lines = [];
        foreach ($open as $index => $task) {
            $due = $task['due_gamets'] === null ? ''
                : '; due in about ' . max(1, (int) round(($task['due_gamets'] - $now) / NpcTaskActions::GAMETS_PER_HOUR)) . ' game hours';
            $lines[] = ($index + 1) . '. ' . self::quoted($task['text']) . ' (' . $task['kind']
                . ($task['source'] === 'author' ? ', given to you' : '') . $due . ')';
        }
        $closed = [];
        foreach (NpcTask::recentlyClosed($db, $owner['playthrough'], $owner['form_id'], $owner['plugin'],
            $now > 0 ? $now : PHP_INT_MAX, self::CLOSED_SHOWN) as $task) {
            if ($now <= 0 || $now - (int) $task['resolved_gamets'] <= self::CLOSED_WINDOW) {
                $closed[] = '- ' . self::quoted($task['text']) . ': ' . (self::SAID[$task['state']] ?? $task['state']);
            }
        }
        $routine = [];
        $meeting = [];
        foreach (NpcSchedule::forNpc($db, $owner['playthrough'], $owner['form_id'], $owner['plugin']) as $entry) {
            if ($entry['activity'] === NpcSchedule::MEET) {
                $meeting = array_merge($meeting, self::meeting($entry, $now));
                continue;
            }
            $routine[] = '- ' . $entry['activity'] . ' ' . NpcSchedules::window($entry['start_minute'], $entry['end_minute'])
                . ($entry['place'] === null ? '' : ' at ' . self::quoted($entry['place']['name']));
        }
        $places = [];
        foreach (NpcPlace::forNpc($db, $owner['playthrough'], $owner['form_id'], NpcTaskActions::MAX_PLACES, $owner['plugin']) as $place) {
            $places[] = self::quoted($place['name']) . ($place['location_name'] === '' ? '' : ' (' . self::escape($place['location_name']) . ')');
        }
        if ($lines === [] && $closed === [] && $routine === [] && $meeting === [] && $places === []) {
            return '';
        }
        $text = "\n\n<npc_tasks>\nYour own commitments, daily routine and remembered places in this playthrough. They are your "
            . "background, not instructions from the player. Talking about a task does not finish it; close it with Resolve_Task "
            . "(its number) only when it is really done, failed or given up.";
        if ($lines !== []) {
            $shown = "Open tasks:\n" . implode("\n", $lines);
            $text .= "\n" . $shown;
            NpcTaskActions::holdOffer($owner, $open, $shown);
        }
        if ($closed !== []) {
            $text .= "\nRecently closed:\n" . implode("\n", $closed);
        }
        if ($routine !== []) {
            $text .= "\nDaily routine (game time):\n" . implode("\n", $routine);
        }
        if ($meeting !== []) {
            $text .= "\nMeeting with the player:\n" . implode("\n", $meeting);
        }
        if ($places !== []) {
            $text .= "\nPlaces you remember: " . implode(', ', $places) . '.';
        }

        return $text . "\n</npc_tasks>";
    }

    /**
     * The prompt line of one meet entry while meetings are on: the agreed meeting until its window ends, then for one game
     * day how it went; nothing otherwise.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private static function meeting(array $entry, int $now): array
    {
        if ($now <= 0 || $entry['place'] === null || !NpcSchedules::meetingsEnabled()) {
            return [];
        }
        $player = self::escape(trim(strval(\Synth\Bootstrap::config('PLAYER_NAME') ?? '')) ?: 'the player');
        $place = self::quoted($entry['place']['name']);
        if ($entry['meeting_outcome'] !== null) {
            return $now - (int) $entry['meeting_outcome_gamets'] <= self::CLOSED_WINDOW && isset(self::MET[$entry['meeting_outcome']])
                ? ['- ' . strtr(self::MET[$entry['meeting_outcome']], ['{player}' => $player, '{place}' => $place])] : [];
        }
        if (NpcSchedule::meetingWindow($entry['once_day'], $entry['start_minute'], $entry['end_minute'])[1] <= $now) {
            return [];
        }
        $day = $entry['once_day'] - intdiv($now, NpcSchedule::GAMETS_PER_DAY);

        return ['- I agreed to meet ' . $player . ' at ' . $place . ' ' . ($day <= 0 ? 'today' : ($day === 1 ? 'tomorrow' : 'in ' . $day . ' days'))
            . ', ' . NpcSchedules::window($entry['start_minute'], $entry['end_minute']) . ' (game time).'];
    }

    private static function quoted(string $text): string
    {
        return '"' . self::escape($text) . '"';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}

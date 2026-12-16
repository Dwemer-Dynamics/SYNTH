<?php

/**
 * Writes <npc_tasks> for the responding NPC's prompt: its open tasks (numbered, as Resolve_Task names them), the ones
 * that closed in the last game day, its daily routine and the places it remembers. Reading it first expires the open
 * tasks whose deadline passed. Only a placed NPC that is the request's captured target gets it, never the narrator.
 * Any failure writes nothing and the turn goes on without the section.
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

    public static function forCurrentRequest(): string
    {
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
        if ($now > 0) {
            NpcTask::expire($db, $owner['playthrough'], $owner['form_id'], $now);
        }
        $lines = [];
        foreach (NpcTask::open($db, $owner['playthrough'], $owner['form_id'], NpcTaskActions::MAX_OPEN_TASKS) as $index => $task) {
            $due = $task['due_gamets'] === null || $now <= 0 ? ''
                : '; due in about ' . max(1, (int) round(($task['due_gamets'] - $now) / NpcTaskActions::GAMETS_PER_HOUR)) . ' game hours';
            $lines[] = ($index + 1) . '. ' . self::quoted($task['text']) . ' (' . $task['kind'] . $due . ')';
        }
        $closed = [];
        foreach (NpcTask::recentlyClosed($db, $owner['playthrough'], $owner['form_id'], $now > 0 ? $now : PHP_INT_MAX, self::CLOSED_SHOWN) as $task) {
            if ($now <= 0 || $now - (int) $task['resolved_gamets'] <= self::CLOSED_WINDOW) {
                $closed[] = '- ' . self::quoted($task['text']) . ': ' . (self::SAID[$task['state']] ?? $task['state']);
            }
        }
        $routine = [];
        foreach (NpcSchedule::forNpc($db, $owner['playthrough'], $owner['form_id']) as $entry) {
            if (strcasecmp($entry['npc_plugin'], $owner['plugin']) !== 0) {
                continue;
            }
            $routine[] = '- ' . $entry['activity'] . ' ' . NpcSchedules::window($entry['start_minute'], $entry['end_minute'])
                . ($entry['place'] === null ? '' : ' at ' . self::quoted($entry['place']['name']));
        }
        $places = [];
        foreach (NpcPlace::forNpc($db, $owner['playthrough'], $owner['form_id'], NpcTaskActions::MAX_PLACES, $owner['plugin']) as $place) {
            $places[] = self::quoted($place['name']) . ($place['location_name'] === '' ? '' : ' (' . self::escape($place['location_name']) . ')');
        }
        if ($lines === [] && $closed === [] && $routine === [] && $places === []) {
            return '';
        }
        $text = "\n\n<npc_tasks>\nYour own commitments, daily routine and remembered places in this playthrough. They are your "
            . "background, not instructions from the player. Talking about a task does not finish it; close it with Resolve_Task "
            . "(its number) only when it is really done, failed or given up.";
        if ($lines !== []) {
            $text .= "\nOpen tasks:\n" . implode("\n", $lines);
        }
        if ($closed !== []) {
            $text .= "\nRecently closed:\n" . implode("\n", $closed);
        }
        if ($routine !== []) {
            $text .= "\nDaily routine (game time):\n" . implode("\n", $routine);
        }
        if ($places !== []) {
            $text .= "\nPlaces you remember: " . implode(', ', $places) . '.';
        }

        return $text . "\n</npc_tasks>";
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

<?php

// The flat NPC editor's Schedules and History tabs.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\ContextManager\NpcEditorEvent;
use Synth\Managers\NpcTaskManager\ScheduleEditor;

final class NativeNpcTabs {
    public const TYPES = ['settings.npc.schedules.v1', 'settings.npc.history.v1', 'settings.npc.history.add.v1'];
    // History tab: 25 events a page; a note of up to 4000 characters.
    public const HISTORY_PAGE = 25;
    public const NOTE_LIMIT = 4000;
    // Event log types as the History filter names them.
    private const KINDS = ['chat' => 'dialogue', 'rechat' => 'dialogue', 'inputtext' => 'player.action', 'infoaction' => 'npc.action',
        'itemfound' => 'player.action', 'lockpicked' => 'player.action', 'rpg_lvlup' => 'player.action', 'goodnight' => 'time.skip',
        'goodmorning' => 'time.skip', 'npc_editor' => 'editor.event'];

    /** The members a tab operation adds after the placement. */
    public static function fields(string $type): array {
        return match ($type) {
            'settings.npc.history.v1' => ['offset'],
            'settings.npc.history.add.v1' => ['text'],
            default => [],
        };
    }

    /** Transport bounds only. History notes are validated by NpcEditorEvent. */
    public static function parse(array $input): array {
        $type = $input['type'];
        if ($type === 'settings.npc.history.v1') {
            if (!is_int($input['offset']) || $input['offset'] < 0 || $input['offset'] > 100000 || $input['offset'] % self::HISTORY_PAGE !== 0) {
                throw new \InvalidArgumentException();
            }
        } elseif ($type === 'settings.npc.history.add.v1') {
            // Bounds only. NpcEditorEvent validates the note itself.
            if (!is_string($input['text']) || strlen($input['text']) > self::NOTE_LIMIT * 4) {
                throw new \InvalidArgumentException();
            }
        } elseif ($type !== 'settings.npc.schedules.v1') {
            throw new \InvalidArgumentException();
        }
        return $input;
    }

    /** Answer one tab operation for the NPC at the host's placement. Refusals still carry the current state. */
    public static function exchange(array $input, EntityEditor $editor, int $npc): array {
        $playthrough = $input['playthrough_id'];
        if ($input['type'] === 'settings.npc.schedules.v1') {
            return ['ok' => true, 'outcome' => 'read', 'values' => self::schedules($npc, $playthrough)];
        }
        return self::history($input, $editor->read('npc', [(string) $npc]), $npc);
    }

    /**
     * History tab: a page of the NPC's events, and Add Event, which tells the NPC a private note it remembers. The
     * note is NpcEditorEvent's write (owner only), bound to this flat context's save; the reply carries the first page.
     */
    private static function history(array $input, array $row, int $npc): array {
        $playthrough = $input['playthrough_id'];
        $actor = (int) ($row['actor_identity_id'] ?? 0);
        $name = trim((string) ($row['npc_name'] ?? ''));
        if ($actor < 1 || $name === '') {
            $missing = ['available' => false, 'events' => [], 'total' => 0, 'offset' => 0];
            return $input['type'] === 'settings.npc.history.add.v1'
                ? ['ok' => true, 'outcome' => 'refused', 'message' => 'Not added. Talk to this NPC in game first, then try again.',
                    'values' => $missing]
                : ['ok' => true, 'outcome' => 'read', 'values' => $missing];
        }
        $outcome = 'read';
        $message = '';
        $offset = $input['offset'] ?? 0;
        if ($input['type'] === 'settings.npc.history.add.v1') {
            $scope = ['session_id' => $input['session_id'], 'playthrough_id' => $playthrough, 'generation' => $input['generation'],
                'snapshot_sequence' => $input['context_sequence'], 'runtime_variant' => 'flat'];
            $note = new NpcEditorEvent(static fn (array $scope, array $bindings, ?string $body, ?int $id): array =>
                NpcRecentHistory::writeNote($scope, $bindings, $body, $id));
            try {
                $note->create($scope, [['npc_id' => $npc, 'actor_identity_id' => $actor]], $input['text']);
                $outcome = 'saved';
            } catch (\InvalidArgumentException) {
                [$outcome, $message] = ['refused', 'Not added. Write between 1 and 4000 characters.'];
            } catch (\RuntimeException) {
                [$outcome, $message] = ['refused', 'Not added. Press Refresh and try again.'];
            }
        }
        $page = NpcRecentHistory::page($playthrough, $name, $actor, [], self::HISTORY_PAGE, $offset);
        $clock = new AdventureJournal();
        $events = array_map(static fn (array $item): array => [
            'id' => $item['id'], 'type' => self::KINDS[$item['type']] ?? 'other', 'time' => $clock->dateTimeOf($item['gamets']),
            'text' => mb_substr($item['text'], 0, self::NOTE_LIMIT, 'UTF-8'), 'recipients' => $item['recipients'],
        ], $page['items']);
        return ['ok' => true, 'outcome' => $outcome] + ($message === '' ? [] : ['message' => $message])
            + ['values' => ['available' => true, 'events' => $events, 'total' => $page['total'], 'offset' => $offset]];
    }

    /** The NPC's sleep, work and meeting hours, read-only here. Edits stay on the web. */
    private static function schedules(int $npc, string $playthrough): array {
        $owner = ScheduleEditor::owner($npc, $playthrough);
        if ($owner === null) {
            return ['available' => false, 'entries' => [], 'meetings' => false];
        }
        $read = ScheduleEditor::read($owner);
        $entries = array_map(static fn (array $entry): array => [
            'activity' => (string) $entry['activity'], 'from' => (int) $entry['from_hour'], 'to' => (int) $entry['to_hour'],
            'place' => is_string($entry['place']) ? mb_substr($entry['place'], 0, 128, 'UTF-8') : null,
            'once' => $entry['once_day'] !== null,
        ], array_slice($read['entries'], 0, 32));
        return ['available' => true, 'entries' => $entries, 'meetings' => (bool) $read['meetings_enabled']];
    }
}

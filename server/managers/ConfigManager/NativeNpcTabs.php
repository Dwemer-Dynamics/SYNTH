<?php

// The flat NPC editor's Relationships and Schedules tabs: the same pair rows, validation and revision as the web editor.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Core\Entities\System\NpcRecentHistory;
use Synth\Core\Entities\System\RelationshipConfig;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Managers\ContextManager\AdventureJournal;
use Synth\Managers\ContextManager\NpcEditorEvent;
use Synth\Managers\NpcTaskManager\ScheduleEditor;
use Synth\Managers\Relationships\AuthoredRelationshipEdit;

final class NativeNpcTabs {
    public const TYPES = ['settings.npc.relations.v1', 'settings.npc.relation.v1', 'settings.npc.relation.save.v1',
        'settings.npc.schedules.v1', 'settings.npc.history.v1', 'settings.npc.history.add.v1'];
    // CHIM 4's History tab: 25 events a page; a note of up to 4000 characters.
    public const HISTORY_PAGE = 25;
    public const NOTE_LIMIT = 4000;
    // Event log types as CHIM 4's History filter names them.
    private const KINDS = ['chat' => 'dialogue', 'rechat' => 'dialogue', 'inputtext' => 'player.action', 'infoaction' => 'npc.action',
        'itemfound' => 'player.action', 'lockpicked' => 'player.action', 'rpg_lvlup' => 'player.action', 'goodnight' => 'time.skip',
        'goodmorning' => 'time.skip', 'npc_editor' => 'editor.event'];
    // CHIM 4's relationship picker shows eight NPCs a page.
    public const PAGE = 8;
    private const PAIR = ['other', 'reversed'];
    private const EDIT = ['relation_type', 'affinity', 'relation_detail', 'custom_info', 'locked'];

    /** The members a tab operation adds after the placement. */
    public static function fields(string $type): array {
        return match ($type) {
            'settings.npc.relations.v1' => ['query', 'offset'],
            'settings.npc.relation.v1' => self::PAIR,
            'settings.npc.relation.save.v1' => [...self::PAIR, 'expected', ...self::EDIT],
            'settings.npc.history.v1' => ['offset'],
            'settings.npc.history.add.v1' => ['text'],
            default => [],
        };
    }

    /** Transport bounds only. The relationship fields are validated by the web editor's AuthoredRelationshipEdit. */
    public static function parse(array $input): array {
        $type = $input['type'];
        if ($type === 'settings.npc.relations.v1') {
            $query = $input['query'];
            if (!is_string($query) || strlen($query) > 64 || preg_match('/[\x00-\x1f\x7f]/u', $query) !== 0
                || !is_int($input['offset']) || $input['offset'] < 0 || $input['offset'] > 100000 || $input['offset'] % self::PAGE !== 0) {
                throw new \InvalidArgumentException();
            }
        } elseif ($type === 'settings.npc.history.v1') {
            if (!is_int($input['offset']) || $input['offset'] < 0 || $input['offset'] > 100000 || $input['offset'] % self::HISTORY_PAGE !== 0) {
                throw new \InvalidArgumentException();
            }
        } elseif ($type === 'settings.npc.history.add.v1') {
            // Bounds only. NpcEditorEvent validates the note itself.
            if (!is_string($input['text']) || strlen($input['text']) > self::NOTE_LIMIT * 4) {
                throw new \InvalidArgumentException();
            }
        } elseif ($type !== 'settings.npc.schedules.v1') {
            if (!is_int($input['other']) || $input['other'] < 1 || $input['other'] > 2147483647 || !is_bool($input['reversed'])) {
                throw new \InvalidArgumentException();
            }
            if ($type === 'settings.npc.relation.save.v1' && (!is_int($input['expected']) || $input['expected'] < 0
                || !is_string($input['relation_type']) || strlen($input['relation_type']) > 64 || !is_int($input['affinity'])
                || !is_string($input['relation_detail']) || strlen($input['relation_detail']) > 2048
                || !is_string($input['custom_info']) || strlen($input['custom_info']) > 16384 || !is_bool($input['locked']))) {
                throw new \InvalidArgumentException();
            }
        }
        return $input;
    }

    /** Answer one tab operation for the NPC at the host's placement. Refusals still carry the current state. */
    public static function exchange(array $input, EntityEditor $editor, int $npc): array {
        $playthrough = $input['playthrough_id'];
        if ($input['type'] === 'settings.npc.schedules.v1') {
            return ['ok' => true, 'outcome' => 'read', 'values' => self::schedules($npc, $playthrough)];
        }
        if (str_starts_with($input['type'], 'settings.npc.history.')) {
            return self::history($input, $editor->read('npc', [(string) $npc]), $npc);
        }
        // Relationships key on the NPC's character in this playthrough, as the web editor's pairs do.
        $self = (int) ($editor->read('npc', [(string) $npc])['actor_identity_id'] ?? 0);
        $character = $self > 0 ? RelationshipConfig::characters($playthrough, [$self])[$self] ?? null : null;
        if ($character === null || $character['player']) {
            $self = 0;
        }
        if ($input['type'] === 'settings.npc.relations.v1') {
            return ['ok' => true, 'outcome' => 'read', 'values' => self::page($playthrough, $self, $input['query'], $input['offset'])];
        }
        [$source, $target] = $input['reversed'] ? [$input['other'], $self] : [$self, $input['other']];
        $names = $self > 0 && $input['other'] !== $self ? RelationshipConfig::characters($playthrough, [$source, $target]) : [];
        // As the web editor: the player has no authored relationship, even when a row was stored.
        if (($names[$source]['player'] ?? false) || ($names[$target]['player'] ?? false)) {
            return ['ok' => true, 'outcome' => 'refused', 'message' => 'The player has no relationship to edit here.',
                'values' => ['pair' => null]];
        }
        if (count($names) !== 2 && ($self === 0 || !RelationshipConfig::pair($playthrough, $source, $target)['stored'])) {
            return ['ok' => true, 'outcome' => 'refused', 'message' => 'Not found on the server. Talk to both NPCs, then press Refresh.',
                'values' => ['pair' => null]];
        }
        $outcome = 'read';
        $message = '';
        if ($input['type'] === 'settings.npc.relation.save.v1') {
            [$outcome, $message] = self::save($input, $playthrough, $source, $target);
        }
        return ['ok' => true, 'outcome' => $outcome] + ($message === '' ? [] : ['message' => $message])
            + ['values' => ['pair' => self::pair($playthrough, $source, $target, $names)]];
    }

    /** The web editor's PUT: AuthoredRelationshipEdit validation, then the compare-and-set at the read revision. */
    private static function save(array $input, string $playthrough, int $source, int $target): array {
        $result = ['refused', 'The server refused this change.'];
        $busy = ['conflict', 'The relationship is being changed. Press Refresh and save again.'];
        try {
        RuntimeContext::withGlobalsLock($input['session_id'], ConfigManager::EDITABLE_SCOPE, [],
            static function () use ($input, $playthrough, $source, $target, &$result): array {
                if (!RuntimeContext::canReadGlobals($input, true)) {
                    throw new \DomainException();
                }
                // Private notes never reach the game. A save keeps the stored ones; the revision check covers a change.
                $current = RelationshipConfig::pair($playthrough, $source, $target);
                try {
                    $edit = AuthoredRelationshipEdit::body([
                        'relation_detail' => $input['relation_detail'], 'custom_info' => $input['custom_info'],
                        'private_notes' => $current['private_notes'], 'automatic_updates_locked' => $input['locked'],
                        'baseline_affinity' => $input['affinity'], 'baseline_type' => $input['relation_type'],
                        'expected_revision' => $input['expected'],
                    ]);
                } catch (\InvalidArgumentException $invalid) {
                    $result = ['refused', mb_substr($invalid->getMessage(), 0, 200, 'UTF-8')];
                    return [];
                }
                $stored = RelationshipConfig::replace($playthrough, $source, $target, $edit['fields'], null, $edit['expected_revision']);
                $result = match ($stored['outcome']) {
                    'accepted' => ['saved', ''],
                    'revision_exhausted' => ['refused', 'This relationship cannot take more revisions.'],
                    default => ['conflict', 'Another edit was saved first. Press Refresh to see it.'],
                };
                return [];
            });
        } catch (\RuntimeException | \Doctrine\DBAL\Exception) {
            // A busy load or a lock wait: nothing was stored.
            return $busy;
        }
        return $result;
    }

    /** One pair as the game may show it: no private notes or signals. */
    private static function pair(string $playthrough, int $source, int $target, array $names): array {
        $row = RelationshipConfig::pair($playthrough, $source, $target);
        $name = static fn (int $id): string => mb_substr((string) ($names[$id]['name'] ?? ''), 0, 128, 'UTF-8');
        return ['source' => ['id' => $source, 'name' => $name($source)], 'target' => ['id' => $target, 'name' => $name($target)],
            'stored' => (bool) $row['stored'], 'revision' => (int) $row['revision'], 'type' => (string) $row['baseline_type'],
            'affinity' => (int) $row['baseline_affinity'], 'relation_detail' => (string) $row['relation_detail'],
            'custom_info' => (string) $row['custom_info'], 'locked' => (bool) $row['automatic_updates_locked']];
    }

    /** One picker page of the playthrough's characters, filtered by name. */
    private static function page(string $playthrough, int $self, string $query, int $offset): array {
        $rows = [];
        if ($self > 0) {
            $needle = trim($query);
            foreach (RelationshipConfig::nonPlayerCharacters($playthrough) as $row) {
                $name = (string) $row['name'];
                if ($needle === '' || mb_stripos($name, $needle, 0, 'UTF-8') !== false) {
                    $rows[] = ['id' => (int) $row['id'], 'name' => mb_substr($name, 0, 128, 'UTF-8')];
                }
            }
        }
        return ['self' => $self ?: null, 'npcs' => array_slice($rows, $offset, self::PAGE), 'total' => count($rows), 'offset' => $offset];
    }

    /**
     * CHIM 4's History tab: a page of the NPC's events, and Add Event, which tells the NPC a private note it remembers. The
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

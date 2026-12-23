<?php

/**
 * Deletes Event Log lines from the Roleplay page and undoes those deletes.
 *
 * A delete removes the chosen events (by rowid, or the newest 5 to 100) from core_context_event and keeps them, in the same
 * statement, as one core_event_removal row. Undo puts them back with their own rowids; a rowid taken again in the
 * meantime is skipped and reported. Removals are kept 30 days; each delete purges older ones. Memories, diaries and
 * relationship changes made from a deleted event stay as they are. Delete all (typed words, not undoable) and the Event
 * Log's saved hidden types live here too.
 */
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use Synth\Core\Entities\System\ContextEvent;
use Synth\Core\Entities\System\EventRemoval;
use Synth\Managers\ConfigManager\ConfigManager;

final class EventLogEdits
{
    public const MAX_EVENTS = 200;
    public const LATEST = [5, 10, 20, 50, 100];
    /** The words Delete all events must be sent with. */
    public const DELETE_ALL_PHRASE = 'DELETE ALL EVENTS';
    public const MAX_HIDDEN_TYPES = 100;
    /** The conf key the Event Log keeps its hidden types in (the classic page's key, so saved choices carry over). */
    private const HIDDEN_TYPES_KEY = 'synth_eventlog_hidden_types';

    /**
     * @param string $channel 'web' or 'cli', recorded with each removal.
     */
    public function __construct(private readonly string $channel = 'web', private readonly ?string $remoteAddr = null)
    {
        if (!in_array($channel, ['web', 'cli'], true)) {
            throw new \InvalidArgumentException('Unknown edit channel.');
        }
    }

    /**
     * Deletes the given events, or the newest $latest. Events that no longer exist are counted as absent.
     *
     * @param list<mixed> $ids
     * @return array{removal_id: ?int, deleted: int, absent: int, protected: int}
     * @throws EventEditRefused When neither a valid id list nor an allowed latest count is given.
     */
    public function delete(array $ids, ?int $latest): array
    {
        if ($latest !== null) {
            if ($ids !== [] || !in_array($latest, self::LATEST, true)) {
                throw new EventEditRefused(EventEditRefused::INVALID, 'Send either event ids or latest: 5, 10, 20, 50 or 100.');
            }
            $rowids = EventRemoval::latestRowids($latest);
        } else {
            $rowids = [];
            foreach ($ids as $id) {
                $value = is_int($id) ? $id : (is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/', $id) === 1 ? (int) $id : 0);
                if ($value < 1) {
                    throw new EventEditRefused(EventEditRefused::INVALID, 'Event ids must be positive whole numbers.');
                }
                $rowids[$value] = $value;
            }
            $rowids = array_values($rowids);
            if ($rowids === [] || count($rowids) > self::MAX_EVENTS) {
                throw new EventEditRefused(EventEditRefused::INVALID, 'Choose from 1 to ' . self::MAX_EVENTS . ' events.');
            }
        }
        if ($rowids === []) {
            return ['removal_id' => null, 'deleted' => 0, 'absent' => 0, 'protected' => 0];
        }

        EventRemoval::purgeExpired();
        $removal = EventRemoval::removeAndArchive($rowids, $this->channel, $this->remoteAddr);

        return ['removal_id' => $removal['id'], 'deleted' => $removal['count'], 'protected' => $removal['protected'],
            'absent' => count($rowids) - $removal['count'] - $removal['protected']];
    }

    /**
     * Puts one removal's events back.
     *
     * @return array{restored: int, skipped: int}
     * @throws EventEditRefused When the removal is unknown, already undone or older than 30 days.
     */
    public function undo(int $removalId): array
    {
        if ($removalId < 1) {
            throw new EventEditRefused(EventEditRefused::INVALID, 'Name the delete to undo.');
        }
        $result = EventRemoval::restore($removalId);
        if ($result['found'] < 0) {
            throw new EventEditRefused(EventEditRefused::CONFLICT, 'The scene changed or an ID is in use. No lines were restored.');
        }
        if ($result['found'] === 0) {
            throw match (EventRemoval::refusal($removalId)) {
                'invalidated' => new EventEditRefused(EventEditRefused::CONFLICT, 'A save rollback closed this undo.'),
                'restored' => new EventEditRefused(EventEditRefused::ALREADY_UNDONE, 'This delete was already undone.'),
                'expired' => new EventEditRefused(EventEditRefused::ALREADY_UNDONE, 'This delete is older than 30 days and can no longer be undone.'),
                default => new EventEditRefused(EventEditRefused::NOT_FOUND, 'No such delete.'),
            };
        }
        return ['restored' => $result['restored'], 'skipped' => max(0, $result['total'] - $result['restored'])];
    }

    /** The newest 20 deletes of the last 30 days. @return list<array<string, mixed>> */
    public function recent(): array
    {
        return EventRemoval::recent(20);
    }

    /**
     * Deletes every Event Log line. It cannot be undone, so $confirm must be DELETE_ALL_PHRASE. Earlier deletes stay
     * in Recently deleted.
     *
     * @return array{deleted: int}
     * @throws EventEditRefused When the phrase does not match.
     */
    public function deleteAll(string $confirm): array
    {
        if ($confirm !== self::DELETE_ALL_PHRASE) {
            throw new EventEditRefused(EventEditRefused::INVALID, 'Type ' . self::DELETE_ALL_PHRASE . ' to delete every event.');
        }
        return ['deleted' => ContextEvent::deleteAll()];
    }

    /** The event types the Event Log hides, as saved. @return list<string> */
    public function hiddenTypes(): array
    {
        $raw = trim((string) ConfigManager::shared()->get('conf', self::HIDDEN_TYPES_KEY, ''));
        $decoded = $raw === '' ? [] : json_decode($raw, true);
        return self::typeList(is_array($decoded) ? $decoded : explode(',', $raw));
    }

    /**
     * Saves the event types the Event Log hides; an empty list clears them.
     *
     * @param list<mixed> $types
     * @return array{hidden_types: list<string>}
     * @throws EventEditRefused When a type is not a short name or there are too many.
     */
    public function saveHiddenTypes(array $types): array
    {
        foreach ($types as $type) {
            if (!is_string($type) || preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', trim($type)) !== 1) {
                throw new EventEditRefused(EventEditRefused::INVALID, 'Event types are names of up to 128 letters, digits, _ . : or -.');
            }
        }
        $types = self::typeList($types);
        if (count($types) > self::MAX_HIDDEN_TYPES) {
            throw new EventEditRefused(EventEditRefused::INVALID, 'Hide at most ' . self::MAX_HIDDEN_TYPES . ' types.');
        }
        $config = ConfigManager::shared();
        if ($types === []) {
            $config->delete('conf', self::HIDDEN_TYPES_KEY);
        } else {
            $config->set('conf', self::HIDDEN_TYPES_KEY, json_encode($types, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        return ['hidden_types' => $types];
    }

    /** Trimmed, unique, non-empty names in their first order. @param array<mixed> $types @return list<string> */
    private static function typeList(array $types): array
    {
        $list = [];
        foreach ($types as $type) {
            $type = is_scalar($type) ? trim((string) $type) : '';
            if ($type !== '') {
                $list[$type] = $type;
            }
        }
        return array_values($list);
    }
}

<?php

declare(strict_types=1);

namespace Synth\Managers\SaveState;

use Synth\Core\Entities\System\ChatPanel;

require_once __DIR__ . '/HistoryRead.php';

/**
 * Deletes single history lines from the in-game chat panel (P48). A line can go only when the session's current target
 * may read it (HistoryRead's view), it was recorded in the active load, and no other row references it. History of an
 * earlier load belongs to that save's ancestry, which only the save rollback (SaveRollback) may delete.
 */
final class HistoryDelete
{
    public const MAX_IDS = 50;

    /**
     * @param object $db The legacy sql session.
     * @throws \InvalidArgumentException When an id or the id list is malformed.
     * @throws \DomainException When the session is not the active load of that playthrough.
     * @return array{type: string, playthrough_id: string, session_id: string, deleted: list<int>, kept: list<array{id: int, reason: string}>, absent: list<int>}
     */
    public static function delete(object $db, mixed $playthroughId, mixed $sessionId, mixed $eventIds): array
    {
        if (!is_array($eventIds) || !array_is_list($eventIds) || $eventIds === [] || count($eventIds) > self::MAX_IDS
            || array_filter($eventIds, static fn (mixed $id): bool => !is_int($id) || $id < 1 || $id > 9007199254740991) !== []
            || count(array_unique($eventIds)) !== count($eventIds)) {
            throw new \InvalidArgumentException('history event ids');
        }
        $view = HistoryRead::read($db, $playthroughId, $sessionId, HistoryRead::MAX_LIMIT, $context);
        $visible = array_flip(array_map(static fn (array $line): int => $line['id'], $view['messages']));
        $kept = [];
        $asked = [];
        foreach ($eventIds as $id) {
            if (isset($visible[$id])) $asked[] = $id;
            else $kept[] = ['id' => $id, 'reason' => 'not_visible'];
        }
        $result = ChatPanel::deleteEvents($view['session_id'], $view['generation'], $view['playthrough_id'], $asked, $context);
        foreach ($result['kept'] as $id => $reason) $kept[] = ['id' => $id, 'reason' => $reason];
        if ($result['deleted'] !== []) {
            \Logger::info('[history_delete] playthrough=' . $view['playthrough_id'] . ' deleted=' . implode(',', $result['deleted']));
        }

        return ['type' => 'history.deleted', 'playthrough_id' => $view['playthrough_id'], 'session_id' => $view['session_id'],
            'deleted' => $result['deleted'], 'kept' => $kept, 'absent' => $result['absent']];
    }
}

<?php

// Read only journals owned by the acknowledged player. Never act as an NPC or use the management archive.
declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\Entities\System\DiaryResult;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Managers\ContextManager\AdventureJournal;

final class DiaryPage
{
    /** A zero cursor opens the newest entry. Other cursors must name a visible entry of the same book.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function read(object $db, array $input): array
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['context_request_id', 'context_sequence', 'cursor', 'generation', 'playthrough_id', 'request_id', 'role', 'session_id', 'type']
            || $input['type'] !== 'diary.page' || !in_array($input['role'], ['player', 'narrator'], true)
            || !is_int($input['cursor']) || $input['cursor'] < 0) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }

        $player = RuntimeContext::savedPlayerIdentityId($input['session_id'], $input['generation'], $input['context_sequence']);
        if ($player < 1) {
            throw new \DomainException();
        }
        require_once dirname(__DIR__) . '/MemoryManager/Native/synth_diary_state.php';
        $event = ['protocol_version' => 2, 'type' => 'context', 'runtime_variant' => 'flat',
            'session_id' => $input['session_id'], 'generation' => $input['generation'], 'context_sequence' => $input['context_sequence']];
        $history = \synth_diary_history_cte($db, $event, $player, $input['role']);
        $row = DiaryResult::visiblePage($history, $input['context_request_id'], $input['playthrough_id'], $player,
            $input['role'], $input['cursor']);
        if ($row === null || ($input['cursor'] !== 0 && $row['history_event_id'] === null)) {
            throw new \DomainException();
        }

        $entry = null;
        if ($row['history_event_id'] !== null) {
            $text = json_decode($row['result_payload'], true, 4, JSON_THROW_ON_ERROR);
            \synth_diary_validate_result($text);
            $entry = [
                'id' => (int) $row['history_event_id'], 'older' => (int) $row['older'], 'newer' => (int) $row['newer'],
                'date' => (new AdventureJournal())->dateTimeOf($row['gamets']) ?? '',
                'reason' => $row['reason'], 'topic' => $text['topic'], 'content' => $text['content'],
            ];
        }

        return ['ok' => true, 'type' => 'diary.page.result', 'entry' => $entry] + $input;
    }
}

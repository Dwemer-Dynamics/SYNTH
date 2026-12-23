<?php

// Read only journals the acknowledged player may read in game. Never act as an NPC or use the management archive.
declare(strict_types=1);

namespace Synth\Managers\Diary;

use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\Entities\System\DiaryResult;
use Synth\Core\Entities\System\RuntimeContext;
use Synth\Managers\CharacterManager\ChatPortrait;
use Synth\Managers\ContextManager\AdventureJournal;

final class DiaryPage
{
    /** Entries on one Diaries book page, as CHIM 4 reads them. */
    public const PAGE_SIZE = 10;
    /** A page stops early past this many content bytes, keeping at least one entry. */
    private const PAGE_BYTES = 131072;
    /** At most this many diarists are listed, newest writer first. */
    public const DIARISTS = 100;
    private const KEYS = ['context_request_id', 'context_sequence', 'generation', 'playthrough_id', 'request_id', 'session_id', 'type'];

    /** The read named by type: one cursor entry (diary.page), a book page, the diarists or one diarist's portrait.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function read(object $db, array $input): array
    {
        return match ($input['type'] ?? null) {
            'diary.page' => self::entry($db, $input),
            'diary.book' => self::book($db, $input),
            'diary.diarists' => self::diarists($db, $input),
            'diary.portrait' => self::portrait($db, $input),
            default => throw new \InvalidArgumentException(),
        };
    }

    /** A zero cursor opens the newest entry. Other cursors must name a visible entry of the same book.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function entry(object $db, array $input): array
    {
        self::validate($input, ['cursor', 'role']);
        if (!in_array($input['role'], ['player', 'narrator'], true) || !is_int($input['cursor']) || $input['cursor'] < 0) {
            throw new \InvalidArgumentException();
        }
        [$player, $event] = self::scope($input);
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

    /** One page of the Player, Narrator or one NPC's book, newest first from offset. An NPC book needs no nearby NPC.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function book(object $db, array $input): array
    {
        self::validate($input, ['actor', 'offset', 'role']);
        $npc = $input['role'] === 'npc';
        if (!in_array($input['role'], ['player', 'narrator', 'npc'], true) || !is_int($input['offset'])
            || $input['offset'] < 0 || $input['offset'] > 100000 || !is_int($input['actor'])
            || ($npc ? $input['actor'] < 1 || $input['actor'] > 9007199254740991 : $input['actor'] !== 0)) {
            throw new \InvalidArgumentException();
        }
        [$player, $event] = self::scope($input);
        $receipt = \synth_diary_history_cte($db, $event, $player, 'player');
        $history = $npc ? \synth_diary_history_cte($db, $event, $input['actor'], 'npc', false, true)
            : ($input['role'] === 'player' ? $receipt : \synth_diary_history_cte($db, $event, $player, 'narrator'));
        $rows = DiaryResultDao::current($db)->visibleBook($receipt, $history, $input['context_request_id'], $input['playthrough_id'],
            $player, $input['role'], $npc ? $input['actor'] : $player, $input['offset'], self::PAGE_SIZE + 1);
        if ($rows === null) {
            throw new \DomainException();
        }

        $journal = new AdventureJournal();
        $entries = [];
        $bytes = 0;
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $text = json_decode($row['result_payload'], true, 4, JSON_THROW_ON_ERROR);
            \synth_diary_validate_result($text);
            $bytes += strlen($text['topic']) + strlen($text['content']);
            if ($entries && $bytes > self::PAGE_BYTES) {
                break;
            }
            // The day heads a group of entries; the time sits beside each one.
            $when = $journal->dateTimeOf($row['gamets']) ?? '';
            $entries[] = ['id' => (int) $row['history_event_id'], 'date' => substr($when, 0, 10), 'time' => substr($when, 11, 5),
                'reason' => $row['reason'], 'topic' => $text['topic'], 'content' => $text['content']];
        }

        return ['ok' => true, 'type' => 'diary.book.result', 'entries' => $entries, 'more' => count($rows) > count($entries)] + $input;
    }

    /** The NPCs with journals visible on this load, newest writer first, with entry counts.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function diarists(object $db, array $input): array
    {
        self::validate($input, []);
        [$player, $event] = self::scope($input);
        $rows = DiaryResultDao::current($db)->visibleDiarists(\synth_diary_history_cte($db, $event, $player, 'player'),
            \synth_diary_history_cte($db, $event, 0, 'npc', false, true), $input['context_request_id'], $input['playthrough_id'],
            $player, self::DIARISTS);
        if ($rows === null) {
            throw new \DomainException();
        }

        $journal = new AdventureJournal();
        $diarists = array_map(static fn (array $row): array => [
            'actor' => (int) $row['actor_identity_id'], 'name' => mb_strimwidth((string) $row['name'], 0, 128, '', 'UTF-8'),
            'entries' => (int) $row['entries'], 'latest' => substr($journal->dateTimeOf($row['gamets']) ?? '', 0, 10),
        ], $rows);

        return ['ok' => true, 'type' => 'diary.diarists.result', 'diarists' => $diarists] + $input;
    }

    /** One diarist's saved NPC portrait as the menu thumbnail; null when it has none or it cannot be read.
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function portrait(object $db, array $input): array
    {
        self::validate($input, ['actor']);
        if (!is_int($input['actor']) || $input['actor'] < 1 || $input['actor'] > 9007199254740991) {
            throw new \InvalidArgumentException();
        }
        [$player, $event] = self::scope($input);
        $visible = DiaryResultDao::current($db)->hasVisibleDiary(\synth_diary_history_cte($db, $event, $player, 'player'),
            \synth_diary_history_cte($db, $event, $input['actor'], 'npc', false, true), $input['context_request_id'],
            $input['playthrough_id'], $player, $input['actor']);
        if ($visible !== true) {
            throw new \DomainException();
        }

        $npc = NpcDao::current($db)->rowByActor($input['actor']);
        $metadata = is_string($npc['metadata'] ?? null) ? json_decode($npc['metadata'], true) : null;
        $picture = is_string($metadata['portrait'] ?? null) ? $metadata['portrait'] : null;
        $media = is_string($metadata['portrait_media_id'] ?? null) ? $metadata['portrait_media_id'] : null;
        $jpeg = $picture === null && $media === null ? null : ChatPortrait::thumbnail($picture, $media);

        return ['ok' => true, 'type' => 'diary.portrait.result', 'jpeg_base64' => $jpeg === null ? null : base64_encode($jpeg)] + $input;
    }

    /** Exactly the common fields plus $extra, each in range. @param array<string, mixed> $input @param list<string> $extra */
    private static function validate(array $input, array $extra): void
    {
        $keys = array_keys($input);
        sort($keys);
        $expected = array_merge(self::KEYS, $extra);
        sort($expected);
        if ($keys !== $expected) {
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
        if (isset($input['role']) && !is_string($input['role'])) {
            throw new \InvalidArgumentException();
        }
    }

    /** The saved player of the acknowledged context and the context event the history scopes read. @return array{int, array<string, mixed>} */
    private static function scope(array $input): array
    {
        $player = RuntimeContext::savedPlayerIdentityId($input['session_id'], $input['generation'], $input['context_sequence']);
        if ($player < 1) {
            throw new \DomainException();
        }
        require_once dirname(__DIR__) . '/MemoryManager/Native/synth_diary_state.php';

        return [$player, ['protocol_version' => 2, 'type' => 'context', 'runtime_variant' => 'flat',
            'session_id' => $input['session_id'], 'generation' => $input['generation'], 'context_sequence' => $input['context_sequence']]];
    }
}

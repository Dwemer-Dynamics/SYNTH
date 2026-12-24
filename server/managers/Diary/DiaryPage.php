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
    /** Entries on one Diaries book page. */
    public const PAGE_SIZE = 10;
    /** Default, minimum and maximum history lines sent to an NPC diary call. */
    public const DEFAULT_HISTORY_EVENTS = 30;
    public const MIN_HISTORY_EVENTS = 5;
    public const MAX_HISTORY_EVENTS = 60;
    /** Appended to every NPC diary prompt: private first-person reflection written to itself. */
    public const PRIVATE_DIARY = 'This is your own private diary. Nobody else will ever read it. '
        . 'Write in the first person, directly to yourself.';
    /** Ends every NPC and player diary prompt: the book writes the date and time, not the model. */
    public const NO_HEADING = 'Answer with the entry as plain text: no title, no date, no time, no speaker label.';
    /** A page stops early past this many content bytes, keeping at least one entry. */
    private const PAGE_BYTES = 131072;
    /** At most this many diarists are listed, newest writer first. */
    public const DIARISTS = 100;
    /** Maximum sequential WAV chunks DiaryAudio may read for one entry. */
    public const MAX_AUDIO_PARTS = DiaryAudio::MAX_PARTS;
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
            'diary.physical' => self::physical($db, $input),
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

    /**
     * Reads opted-in physical NPC diaries for the active load, with SHA-256 revision caching
     * so unchanged book text is skipped on periodic client refreshes.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function physical(object $db, array $input): array
    {
        $extra = array_key_exists('revision', $input) ? ['revision'] : [];
        self::validate($input, $extra);
        $previous = $input['revision'] ?? '';
        if (!is_string($previous) || ($previous !== '' && preg_match('/\A[0-9a-f]{64}\z/', $previous) !== 1)) {
            throw new \InvalidArgumentException();
        }
        [$player, $event] = self::scope($input);
        $enabledGlobal = self::physicalDiariesEnabled();
        $receipt = \synth_diary_history_cte($db, $event, $player, 'player');
        $npcAll = \synth_diary_history_cte($db, $event, 0, 'npc', false, true);
        $diarists = DiaryResultDao::current($db)->visibleDiarists(
            $receipt,
            $npcAll,
            $input['context_request_id'],
            $input['playthrough_id'],
            $player,
            self::DIARISTS
        );
        if ($diarists === null) {
            throw new \DomainException();
        }

        $journal = new AdventureJournal();
        $books = [];
        foreach ($diarists as $author) {
            $actorId = (int) $author['actor_identity_id'];
            $npc = NpcDao::current($db)->rowByActor($actorId);
            if (!self::npcPhysicalDiaryAllowed($npc, $enabledGlobal)) {
                continue;
            }
            $history = \synth_diary_history_cte($db, $event, $actorId, 'npc', false, true);
            $rows = DiaryResultDao::current($db)->visibleBook(
                $receipt,
                $history,
                $input['context_request_id'],
                $input['playthrough_id'],
                $player,
                'npc',
                $actorId,
                0,
                self::PAGE_SIZE
            );
            if ($rows === null || $rows === []) {
                continue;
            }
            $entries = [];
            foreach ($rows as $row) {
                $text = json_decode($row['result_payload'], true, 4, JSON_THROW_ON_ERROR);
                \synth_diary_validate_result($text);
                $when = $journal->dateTimeOf($row['gamets']) ?? '';
                $entries[] = [
                    'id' => (int) $row['history_event_id'],
                    'date' => substr($when, 0, 10),
                    'time' => substr($when, 11, 5),
                    'content' => $text['content'],
                ];
            }
            $books[] = [
                'actor' => $actorId,
                'name' => mb_strimwidth((string) $author['name'], 0, 128, '', 'UTF-8'),
                'entries' => $entries,
            ];
        }

        $revision = hash('sha256', json_encode($books, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $unchanged = $previous !== '' && hash_equals($previous, $revision);

        return [
            'ok' => true,
            'type' => 'diary.physical.result',
            'enabled' => $enabledGlobal,
            'revision' => $revision,
            'unchanged' => $unchanged,
            'books' => $unchanged ? [] : $books,
        ] + $input;
    }

    /**
     * Reads whether physical in-world NPC diaries are enabled globally without touching NpcDiarySettings.
     */
    public static function physicalDiariesEnabled(): bool
    {
        if (class_exists('\\Synth\\Bootstrap') && \Synth\Bootstrap::has('PHYSICAL_DIARIES_ENABLED')) {
            return filter_var(\Synth\Bootstrap::config('PHYSICAL_DIARIES_ENABLED'), FILTER_VALIDATE_BOOLEAN);
        }
        try {
            $val = \Synth\Managers\ConfigManager\ConfigManager::shared()->get('general', 'PHYSICAL_DIARIES_ENABLED');
            return filter_var($val ?? false, FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Resolves whether one NPC is opted into receiving a physical in-world diary item.
     *
     * @param array<string, mixed>|null $npc
     */
    private static function npcPhysicalDiaryAllowed(?array $npc, bool $enabledGlobal): bool
    {
        if (!is_array($npc)) {
            return false;
        }
        $meta = $npc['metadata'] ?? null;
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        if (is_array($meta) && array_key_exists('PHYSICAL_DIARIES_ENABLED', $meta)) {
            return filter_var($meta['PHYSICAL_DIARIES_ENABLED'], FILTER_VALIDATE_BOOLEAN);
        }

        return $enabledGlobal;
    }

    /**
     * Resolves the diary history event count (5..60, default 30) from profile metadata or environment.
     *
     * @param array<string, mixed> $profileMeta
     * @param array<string, mixed> $environment
     */
    public static function historyEventLimit(array $profileMeta = [], array $environment = []): int
    {
        foreach ([
            $profileMeta['DIARY_HISTORY_EVENTS'] ?? null,
            $environment['DIARY_HISTORY_EVENTS'] ?? null,
            $profileMeta['CONTEXT_HISTORY_DIARY'] ?? null,
            $environment['CONTEXT_HISTORY_DIARY'] ?? null,
        ] as $candidate) {
            if ($candidate !== null && $candidate !== '' && is_numeric($candidate)) {
                return max(self::MIN_HISTORY_EVENTS, min(self::MAX_HISTORY_EVENTS, (int) $candidate));
            }
        }

        return self::DEFAULT_HISTORY_EVENTS;
    }

    /**
     * Formats the diarist's full profile including identity and factions for the diary prompt.
     *
     * @param array<string, mixed> $npc
     */
    public static function buildNpcProfileContext(array $npc): string
    {
        $parts = [];
        $identity = [];
        foreach (['npc_name' => 'Name', 'race' => 'Race', 'gender' => 'Gender', 'occupation' => 'Occupation'] as $col => $label) {
            $val = trim((string) ($npc[$col] ?? ''));
            if ($val !== '') {
                $identity[] = "{$label}: " . mb_substr($val, 0, 200, 'UTF-8');
            }
        }
        if ($identity !== []) {
            $parts[] = implode(' | ', $identity);
        }
        $factions = self::extractFactions($npc);
        if ($factions !== []) {
            $parts[] = 'Factions: ' . implode(', ', $factions);
        }
        foreach ([
            'core' => 'Summary',
            'npc_static_bio' => 'Background',
            'personality' => 'Personality',
            'speechstyle' => 'Speech style',
            'goals' => 'Goals',
        ] as $col => $label) {
            $val = trim((string) ($npc[$col] ?? ''));
            if ($val !== '') {
                $parts[] = "{$label}: " . mb_substr($val, 0, 1200, 'UTF-8');
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Extracts the latest middle-term recollection from an NPC row's extended_data.
     *
     * @param array<string, mixed> $npc
     */
    public static function latestRecollection(array $npc): ?string
    {
        $ext = $npc['extended_data'] ?? null;
        if (is_string($ext) && $ext !== '') {
            $decoded = json_decode($ext, true);
            $ext = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($ext)) {
            return null;
        }
        $mem = $ext['middle_term_memory'] ?? null;
        if (is_string($mem) && trim($mem) !== '') {
            return mb_substr(trim($mem), 0, 2000, 'UTF-8');
        }
        if (is_array($mem) && $mem !== []) {
            $last = end($mem);
            if (is_string($last) && trim($last) !== '') {
                return mb_substr(trim($last), 0, 2000, 'UTF-8');
            }
            if (is_array($last) && is_string($last['summary'] ?? null) && trim($last['summary']) !== '') {
                return mb_substr(trim($last['summary']), 0, 2000, 'UTF-8');
            }
        }

        return null;
    }

    /**
     * Upgrades an NPC diary prompt with full profile + identity/factions, previous diary page,
     * recollections since the last page, private first-person framing, and the no-date/no-heading rule
     * (replacing legacy date-heading instructions so the book writes the date, not the model).
     *
     * @param array<string, mixed> $npc
     */
    public static function upgradeDiaryPrompt(
        string $prompt,
        array $npc,
        ?string $previousPage = null,
        ?string $recollection = null
    ): string {
        $cleaned = preg_replace(
            '/\b(?:start|begin)\s+(?:the\s+entry\s+)?with\s+(?:the\s+)?current\s+date(?:\s+and\s+time)?[^.\n]*\.?/i',
            '',
            $prompt
        ) ?? $prompt;
        $cleaned = trim($cleaned);

        $blocks = [];
        if ($cleaned !== '') {
            $blocks[] = $cleaned;
        }
        $profile = self::buildNpcProfileContext($npc);
        if ($profile !== '') {
            $blocks[] = "Diarist profile (identity, factions, and voice):\n{$profile}";
        }
        if ($previousPage !== null && trim($previousPage) !== '') {
            $blocks[] = "Previous diary page:\n" . mb_substr(trim($previousPage), 0, 1500, 'UTF-8');
        }
        $rec = $recollection !== null && trim($recollection) !== '' ? trim($recollection) : self::latestRecollection($npc);
        if ($rec !== null && $rec !== '') {
            $blocks[] = "Recollections since the last page:\n" . mb_substr($rec, 0, 1800, 'UTF-8');
        }
        $blocks[] = self::PRIVATE_DIARY;
        $blocks[] = self::NO_HEADING;

        return implode("\n\n", $blocks);
    }

    /**
     * Strips a redundant leading date or speaker header if a model ignored NO_HEADING.
     */
    public static function stripLeadingDateHeading(string $content): string
    {
        $trimmed = trim($content);
        $lines = preg_split('/\r?\n/', $trimmed) ?: [];
        if (count($lines) > 1) {
            $first = trim($lines[0]);
            if (preg_match('/^(?:Date:|Entry\s*#?\d*:|\d{4}-\d{2}-\d{2}|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2},?\s+\d{4})/i', $first) === 1) {
                array_shift($lines);
                return trim(implode("\n", $lines));
            }
        }

        return $trimmed;
    }

    /**
     * @param array<string, mixed> $npc
     * @return list<string>
     */
    private static function extractFactions(array $npc): array
    {
        $found = [];
        $tags = $npc['worldknowledge_tags'] ?? null;
        if (is_string($tags) && trim($tags) !== '') {
            foreach (explode(',', $tags) as $tag) {
                $t = trim($tag);
                if (stripos($t, 'faction:') === 0) {
                    $name = trim(substr($t, 8));
                    if ($name !== '') {
                        $found[] = $name;
                    }
                }
            }
        }
        $ext = $npc['extended_data'] ?? null;
        if (is_string($ext) && $ext !== '') {
            $decoded = json_decode($ext, true);
            $ext = is_array($decoded) ? $decoded : [];
        }
        if (is_array($ext) && is_array($ext['factions'] ?? null)) {
            foreach ($ext['factions'] as $f) {
                if (is_string($f) && trim($f) !== '') {
                    $found[] = trim($f);
                } elseif (is_array($f) && is_string($f['name'] ?? null) && trim($f['name']) !== '') {
                    $found[] = trim($f['name']);
                }
            }
        }

        return array_values(array_unique($found));
    }
}

<?php

/**
 * The Roleplay page's diary books: the diary entries (core_memory rows of source_type 'diary', without sent letters and
 * journal notes) of one NPC, oldest first, each dated in the Fallout calendar. The same rows as the legacy
 * ui/diary_book.php, but a name must match one of an entry's people exactly, not as a substring.
 *
 * R13d moved the older diary log's tools here (formerly ui/diarylog.php): editing and deleting one entry, Delete all diaries
 * (the typed words DELETE_ALL_PHRASE) and the CSV export. R13e brought back its calendar: the Fallout days with entries and
 * one day's entries.
 */
declare(strict_types=1);

namespace Synth\Managers\MemoryManager;

use Synth\Core\Entities\System\Memory;
use Synth\Lib\CsvSafety;
use Synth\Managers\ContextManager\AdventureJournal;

final class DiaryBook
{
    /** A book shows at most this many entries (the newest ones). */
    public const LIMIT = 1000;
    public const DELETE_ALL_PHRASE = 'DELETE ALL DIARIES';
    public const MAX_TOPIC = 200;
    public const MAX_TEXT = 20000;

    /** Everyone with diary entries and how many, most first. @return list<array{name: string, entries: int}> */
    public function authors(): array
    {
        return array_map(static fn (array $row): array => ['name' => (string) $row['person'], 'entries' => (int) $row['entry_count']],
            Memory::diaryPeople());
    }

    /**
     * One NPC's diary, oldest first.
     *
     * @return array{npc: string, entries: list<array<string, mixed>>, truncated: bool}
     */
    public function book(string $npc): array
    {
        $npc = trim($npc);
        $wanted = mb_strtolower($npc);
        $journal = new AdventureJournal();
        $entries = [];
        foreach (Memory::diaryEntriesNaming($npc) as $row) {
            $people = array_map(static fn (string $name): string => mb_strtolower(trim($name)), explode('|', (string) ($row['people'] ?? '')));
            if (!in_array($wanted, $people, true)) {
                continue;
            }
            $entries[] = [
                'rowid' => (int) $row['rowid'],
                'topic' => (string) ($row['topic'] ?? ''),
                'text' => (string) ($row['content'] ?? ''),
                'location' => (string) ($row['location'] ?? ''),
                'date' => $journal->dateTimeOf($row['gamets'] ?? null),
                'localts' => $row['localts'] === null ? null : (int) $row['localts'],
            ];
        }
        $truncated = count($entries) > self::LIMIT;

        return ['npc' => $npc, 'entries' => array_reverse(array_slice($entries, 0, self::LIMIT)), 'truncated' => $truncated];
    }

    /**
     * The diary calendar (R13e; formerly ui/diarylog.php's Fallout view): every Fallout day with diary entries and how many,
     * oldest first. Entries without a game time are not on it.
     *
     * @return array{days: list<array{date: string, entries: int}>}
     */
    public function calendar(): array
    {
        $journal = new AdventureJournal();
        $days = [];
        foreach (Memory::diaryEntriesWithGameTime() as $row) {
            $date = substr((string) $journal->dateTimeOf($row['gamets'] ?? null), 0, 10);
            if ($date !== '') {
                $days[$date] = ($days[$date] ?? 0) + 1;
            }
        }
        ksort($days);

        return ['days' => array_map(static fn (string $date, int $count): array => ['date' => $date, 'entries' => $count], array_keys($days), $days)];
    }

    /**
     * The diary entries written on one Fallout day (YYYY-MM-DD), in game-time order, at most LIMIT.
     *
     * @return array{date: string, entries: list<array<string, mixed>>, truncated: bool}
     */
    public function calendarDay(string $date): array
    {
        $journal = new AdventureJournal();
        $entries = [];
        foreach (Memory::diaryEntriesWithGameTime() as $row) {
            $when = (string) $journal->dateTimeOf($row['gamets'] ?? null);
            if (substr($when, 0, 10) === $date) {
                $entries[] = ['rowid' => (int) $row['rowid'], 'people' => (string) ($row['people'] ?? ''), 'topic' => (string) ($row['topic'] ?? ''),
                    'text' => (string) ($row['content'] ?? ''), 'location' => (string) ($row['location'] ?? ''), 'date' => $when];
            }
        }

        return ['date' => $date, 'entries' => array_slice($entries, 0, self::LIMIT), 'truncated' => count($entries) > self::LIMIT];
    }

    /**
     * Rewrites one entry's topic and text; false when there is no such diary entry.
     * @throws \InvalidArgumentException when the text is empty or either is too long
     */
    public function edit(int $rowid, mixed $topic, mixed $text): bool
    {
        if (!is_string($topic) || !is_string($text) || trim($text) === '' || mb_strlen($topic) > self::MAX_TOPIC || mb_strlen($text) > self::MAX_TEXT) {
            throw new \InvalidArgumentException('Send a topic of at most ' . self::MAX_TOPIC . ' characters and a text of 1 to ' . self::MAX_TEXT . '.');
        }
        if (Memory::diaryEntry($rowid) === null) {
            return false;
        }
        Memory::updateDiaryEntry($rowid, trim($topic), trim($text));

        return true;
    }

    /** Deletes one entry; false when there is no such diary entry. */
    public function delete(int $rowid): bool
    {
        if (Memory::diaryEntry($rowid) === null) {
            return false;
        }
        Memory::deleteDiaryEntry($rowid);

        return true;
    }

    /**
     * Deletes every diary entry, sent letter and journal note (the classic log's Delete all). Not undoable.
     * @return array{deleted: int}
     * @throws \InvalidArgumentException when the typed words do not match
     */
    public function deleteAll(mixed $confirm): array
    {
        if ($confirm !== self::DELETE_ALL_PHRASE) {
            throw new \InvalidArgumentException('Type ' . self::DELETE_ALL_PHRASE . ' to delete every diary entry.');
        }

        return ['deleted' => Memory::deleteAllDiaryEntries()];
    }

    /**
     * Writes the diary entries as CSV to $out, oldest first: one NPC's book, or every entry.
     * @param resource $out
     */
    public function exportCsv($out, ?string $npc = null): void
    {
        fputcsv($out, ['rowid', 'fallout_date', 'time_utc', 'people', 'location', 'topic', 'text'], ',', '"', '');
        $journal = new AdventureJournal();
        $rows = $npc !== null ? $this->book($npc)['entries'] : array_map(static fn (array $row): array => ['rowid' => (int) $row['rowid'],
            'topic' => (string) ($row['topic'] ?? ''), 'text' => (string) ($row['content'] ?? ''), 'people' => (string) ($row['people'] ?? ''),
            'location' => (string) ($row['location'] ?? ''), 'date' => $journal->dateTimeOf($row['gamets'] ?? null),
            'localts' => $row['localts'] === null ? null : (int) $row['localts']], Memory::diaryEntriesAll());
        foreach ($rows as $row) {
            fputcsv($out, array_map(
                static fn (mixed $value): string => CsvSafety::guard((string) $value),
                [$row['rowid'], $row['date'] ?? '', (int) ($row['localts'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', (int) $row['localts']) : '',
                    $row['people'] ?? $npc, $row['location'], $row['topic'], $row['text']]
            ), ',', '"', '');
        }
    }
}

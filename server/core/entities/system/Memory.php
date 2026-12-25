<?php

// One row of core_memory as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\MemoryDao;
use Synth\Core\Entities\Base\AbstractMemory;

/** One row of core_memory. */
final class Memory extends AbstractMemory
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractMemory $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Locks legacy memory rows for an edit and returns their editable state, in rowid order (MemoryEditor).
     *
     * @param list<int> $rowids
     * @return list<array<string, mixed>>
     */
    public static function lockEditable(array $rowids): array
    {
        return MemoryDao::current()->lockEditable($rowids);
    }

    /** Writes one row's editable state while its revision is still $expectedRevision, then refreshes its search vector. */
    public static function writeEditable(int $rowid, int $expectedRevision, string $status, ?string $summary, ?string $tags, ?string $companions): bool
    {
        $dao = MemoryDao::current();
        if (!$dao->writeEditable($rowid, $expectedRevision, $status, $summary, $tags, $companions)) {
            return false;
        }
        $dao->refreshSearchVector($rowid);

        return true;
    }

    /** The people named in diary entries with their entry counts, most entries first. @return list<array<string, mixed>> */
    public static function diaryPeople(): array
    {
        return MemoryDao::current()->diaryPeopleCounts();
    }

    /** The diary entries naming $person (a substring match, newest first); callers keep the exact names. @return list<array<string, mixed>> */
    public static function diaryEntriesNaming(string $person): array
    {
        return MemoryDao::current()->diaryEntriesForPerson($person);
    }

    /** One diary entry (rowid, content, people), or null. @return array<string, mixed>|null */
    public static function diaryEntry(int $rowid): ?array
    {
        return MemoryDao::current()->diaryEntry($rowid);
    }

    /** Every diary entry but sent letters and journal notes, oldest first. @return list<array<string, mixed>> */
    public static function diaryEntriesAll(): array
    {
        return MemoryDao::current()->diaryEntriesAll();
    }

    /** Every diary entry with a game time but sent letters and journal notes, oldest game time first (R13e calendar). @return list<array<string, mixed>> */
    public static function diaryEntriesWithGameTime(): array
    {
        return MemoryDao::current()->diaryCalendarEntries(true);
    }

    /** Rewrites the topic and text of one diary entry. */
    public static function updateDiaryEntry(int $rowid, string $topic, string $text): void
    {
        MemoryDao::current()->updateDiaryEntry($rowid, $topic, $text);
    }

    /** Inserts one manual player diary entry and returns its rowid. */
    public static function insertManualDiaryEntry(string $author, string $topic, string $text, string $location, int $gamets, int $localts): int
    {
        return MemoryDao::current()->insertManualDiaryEntry($author, $topic, $text, $location, $gamets, $localts);
    }

    /** Deletes one diary entry. */
    public static function deleteDiaryEntry(int $rowid): void
    {
        MemoryDao::current()->deleteDiaryEntry($rowid);
    }

    /** Deletes every diary entry, sent letter and journal note; how many went. */
    public static function deleteAllDiaryEntries(): int
    {
        return MemoryDao::current()->deleteAllDiaryEntries();
    }

    /** Deletes every summary memory (the Memories page's Delete all memory summaries) and returns how many went. */
    public static function deleteAllSummaries(): int
    {
        return MemoryDao::current()->deleteAllSummaries();
    }
}

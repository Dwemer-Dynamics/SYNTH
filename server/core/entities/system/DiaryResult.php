<?php

// One row of core_diary_result as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\Entities\Base\AbstractDiaryResult;

/** One row of core_diary_result. */
final class DiaryResult extends AbstractDiaryResult
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractDiaryResult $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** One page from the native reader's validated history. @return array<string, mixed>|null */
    public static function visiblePage(string $history, string $contextRequestId, string $playthroughId, int $player,
        string $role, int $cursor): ?array
    {
        return DiaryResultDao::current()->visiblePage($history, $contextRequestId, $playthroughId, $player, $role, $cursor);
    }

    /** How many verified diaries still have no embedding (memory-embedding worker). */
    public static function countMissingEmbeddings(): int
    {
        return DiaryResultDao::current()->countMissingEmbeddings();
    }

    /**
     * The oldest verified diaries without an embedding: id, content and content_sha256.
     *
     * @return list<array{id: int|string, content: string, content_sha256: string}>
     */
    public static function missingEmbeddings(int $limit): array
    {
        return DiaryResultDao::current()->missingEmbeddings($limit);
    }

    /** Stores one diary's embedding while it still has none and still holds the embedded text; returns whether it was written. */
    public static function attachEmbedding(int $historyEventId, string $contentSha256, string $vectorJson): bool
    {
        return DiaryResultDao::current()->attachEmbedding($historyEventId, $contentSha256, $vectorJson);
    }

    /** How many published diaries have no copy in core_memory yet (memory-sources worker). */
    public static function countUncopiedToMemory(): int
    {
        return DiaryResultDao::current()->countUncopiedToMemory();
    }

    /** Copies at most $limit published diaries into core_memory, each once; returns how many were copied. Call inside a transaction. */
    public static function copyToMemory(int $limit): int
    {
        return DiaryResultDao::current()->copyToMemory($limit);
    }

    /**
     * The player's newest published diary entries (the diary archive filtered to the player role), newest first.
     *
     * @return list<array{author: string, topic: string, content: string, written_at: string, location: string}>
     */
    public static function playerEntries(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'author' => (string) $row['author'],
            'topic' => (string) $row['topic'],
            'content' => (string) $row['content'],
            'written_at' => (string) $row['written_at'],
            'location' => (string) $row['location'],
        ], DiaryResultDao::current()->browserEntries(['role' => 'player'], $limit, 0));
    }
}

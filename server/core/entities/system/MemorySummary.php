<?php

// One row of core_memory_summary as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\MemorySummaryDao;
use Synth\Core\Entities\Base\AbstractMemorySummary;

/** One row of core_memory_summary. */
final class MemorySummary extends AbstractMemorySummary
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractMemorySummary $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Publish all conversations under the one generating job's lease. */
    public static function publishFromJob(object $db, int $jobId, string $sessionId, string $requestId, int|string $generation,
        string $token, array $summaries, string $contextSequence, ?string $embeddingJson): array
    {
        return MemorySummaryDao::current($db)->publishFromJob($jobId, $sessionId, $requestId, $generation,
            $token, $summaries, $contextSequence, $embeddingJson);
    }

    /** How many unrevised summaries still have no embedding (memory-embedding worker). */
    public static function countMissingEmbeddings(): int
    {
        return MemorySummaryDao::current()->countMissingEmbeddings();
    }

    /**
     * The oldest unrevised summaries without an embedding: id, summary and summary_sha256.
     *
     * @return list<array{id: int|string, summary: string, summary_sha256: string}>
     */
    public static function missingEmbeddings(int $limit): array
    {
        return MemorySummaryDao::current()->missingEmbeddings($limit);
    }

    /** Stores one summary's embedding while it still has none and still holds the embedded text; returns whether it was written. */
    public static function attachEmbedding(int $id, string $summarySha256, string $vectorJson): bool
    {
        return MemorySummaryDao::current()->attachEmbedding($id, $summarySha256, $vectorJson);
    }

    /**
     * Locks native summaries for a status change and returns id, status and revision, in id order (MemoryEditor).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public static function lockEditable(array $ids): array
    {
        return MemorySummaryDao::current()->lockEditable($ids);
    }

    /** Sets one summary's status while its revision is still $expectedRevision; returns whether it was written. */
    public static function writeStatus(int $id, int $expectedRevision, string $status): bool
    {
        return MemorySummaryDao::current()->writeStatus($id, $expectedRevision, $status);
    }
}

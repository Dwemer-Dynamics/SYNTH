<?php

// One row of core_worker_job as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\WorkerJobDao;
use Synth\Core\DbManager\Dao\TtsStudioDao;
use Synth\Core\Entities\Base\AbstractWorkerJob;

/** One row of core_worker_job. */
final class WorkerJob extends AbstractWorkerJob
{
    use CopiesMappedEntity;

    // Keep the attempt fence durable before handing the request to a provider.
    public static function beginDiaryDispatch(int $id, string $token): bool {
        return WorkerJobDao::current()->beginDiaryDispatch($id, $token);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWorkerJob $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** How many diary jobs a dispatch would take now (at most five, the dispatch's own page). */
    public static function dispatchableDiaryJobCount(): int
    {
        return count(WorkerJobDao::current()->dispatchableDiaryJobs());
    }

    // The status file can precede admission commit. Preserve an unseen job for its 30-second deadline.
    public static function speechPending(int $jobId, string $cacheKey, int $updatedAt): bool
    {
        $jobs = WorkerJobDao::current();
        $row = $jobs->ttsStatusById($jobId, $cacheKey);
        if (!$row && time() - $updatedAt < 30) return true;
        if ($row && in_array($row['state'], ['pending', 'running'], true)
            && in_array($row['within_deadline'], [true, 't', 1, '1'], true)) return true;
        return $jobs->ttsActiveByCacheKey($cacheKey) !== null;
    }

    /** Return the reason an explicit removal must wait, or an empty string when idle. */
    public static function voiceDeletionBlocker(object $db, string $driver, string $key, string $metaKey, string $id, string $metadata): string
    {
        return TtsStudioDao::deletionBlocker($db, $driver, $key, $metaKey, $id, $metadata);
    }

    // Use the admission transaction so a job and its pending message become visible together.
    public static function bindAutoChat($connection, array $input, int $jobId): void
    {
        \Synth\Core\DbManager\Dao\MessageQueueDao::bindAutoChat($connection, $input, $jobId);
    }

    // Check the bound queue owner again before generating speech.
    public static function autoChatPending(object $db, int $jobId, string $token, array $binding): bool
    {
        return WorkerJobDao::current($db)->autoChatPending($jobId, $token, $binding);
    }

    // Claim the attempt and check any pending message on the same connection.
    public static function claimSpeechAttempt($connection, int $jobId, ?int $messageId): ?array
    {
        return TtsStudioDao::claimAttempt($connection, $jobId, $messageId);
    }

    // Retain the generated media identity when completing bound speech.
    public static function finishSpeechAttempt($connection, int $jobId, string $token, ?string $mediaId): void
    {
        TtsStudioDao::finishAttempt($connection, $jobId, $token, $mediaId);
    }
}

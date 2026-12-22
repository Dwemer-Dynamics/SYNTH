<?php

// Reads and writes core_character_generate_job (Create Character AI drafts). Every write is one statement; a claim takes the oldest
// pending job with SKIP LOCKED, so two worker runs never draft the same job.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractCharacterGenerateJob;

/** Queues, claims and answers Create Character drafts. */
final class CharacterGenerateJobDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $jobId): ?AbstractCharacterGenerateJob
    {
        return $this->fresh()->find(AbstractCharacterGenerateJob::class, $jobId);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractCharacterGenerateJob> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractCharacterGenerateJob::class)->findBy([], ['jobId' => 'ASC'], max(1, $limit)));
    }

    /** Queues one draft request and forgets answered jobs older than a day. */
    public function enqueue(string $jobId, string $playthroughId, string $sessionId, string $requestJson): void
    {
        $this->connection()->executeStatement(
            "DELETE FROM public.core_character_generate_job WHERE created_at < now() - interval '1 day'"
        );
        $this->connection()->executeStatement(
            'INSERT INTO public.core_character_generate_job (job_id, playthrough_id, session_id, request)
             VALUES (CAST(? AS uuid), ?, ?, CAST(? AS jsonb))',
            [$jobId, $playthroughId, $sessionId, $requestJson]
        );
    }

    /** Pending jobs queued in the last two minutes; older ones are past the menu's wait. */
    public function pendingCount(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_character_generate_job WHERE state = 'pending' AND created_at > now() - interval '2 minutes'"
        );
    }

    /**
     * Takes the oldest recent pending job, or null.
     *
     * @return array{job_id: string, request: string}|null
     */
    public function claim(): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "UPDATE public.core_character_generate_job SET state = 'running', updated_at = now()
             WHERE job_id = (SELECT job_id FROM public.core_character_generate_job
                             WHERE state = 'pending' AND created_at > now() - interval '2 minutes'
                             ORDER BY created_at LIMIT 1 FOR UPDATE SKIP LOCKED)
             RETURNING job_id::text AS job_id, request::text AS request"
        );

        return $row === false ? null : $row;
    }

    /** Stores the answer of a running job: the draft, or a player-facing error. */
    public function finish(string $jobId, ?string $resultJson, ?string $error): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_character_generate_job SET state = ?, result = CAST(? AS jsonb), error = ?, updated_at = now()
             WHERE job_id = CAST(? AS uuid) AND state = 'running'",
            [$resultJson === null ? 'failed' : 'done', $resultJson, $error, $jobId]
        );
    }

    /**
     * The job of this load, with its age in seconds, or null.
     *
     * @return array{state: string, result: ?string, error: ?string, age: int}|null
     */
    public function status(string $jobId, string $playthroughId, string $sessionId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT state, result::text AS result, error, extract(epoch FROM now() - created_at)::int AS age
             FROM public.core_character_generate_job WHERE job_id = CAST(? AS uuid) AND playthrough_id = ? AND session_id = ?',
            [$jobId, $playthroughId, $sessionId]
        );

        return $row === false ? null : $row;
    }
}

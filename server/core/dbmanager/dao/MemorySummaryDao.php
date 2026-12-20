<?php

// Reads core_memory_summary. Its writes are the job publication, the later embedding back-fill and the admin status change below.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMemorySummary;

/** Finds rows of core_memory_summary. */
final class MemorySummaryDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractMemorySummary
    {
        return $this->fresh()->find(AbstractMemorySummary::class, $id);
    }

    // Native memory summaries and recall. They run inside the caller's native request transaction and throw a Doctrine exception when
    // a statement fails. $visibleCte is the fixed WITH list built by synth_memory_visible_batch_cte().

    /**
     * One fenced transition and one insert for the entire answer. Return every stored ID in conversation order with its batch scope.
     * Each summary requires a distinct job ID. Additional results get terminal receipts, never work:
     * only the original job owns memory_batch_id, a lease and the checkpoint. Every summary references
     * that same frozen batch directly. A failure anywhere rolls back the ready transition and all results.
     */
    public function publishFromJob(int $jobId, string $sessionId, string $requestId, int|string $generation,
        string $token, array $summaries, string $contextSequence, ?string $embeddingJson): array
    {
        if (!$summaries || !array_is_list($summaries) || (count($summaries) > 1 && $embeddingJson !== null)) {
            throw new \InvalidArgumentException('Invalid memory publication');
        }
        return $this->connection()->fetchAllAssociative(
            "WITH accepted AS (
                UPDATE public.core_worker_job j SET state='ready',lease_until=NULL,updated_at=clock_timestamp()
                FROM public.core_memory_batch b
                WHERE j.id=:job AND j.job_type='memory' AND j.session_id=:session AND j.request_id=:request AND j.generation=:generation
                    AND j.state='running' AND j.lease_token=:token AND j.lease_until>clock_timestamp() AND j.deadline_at>clock_timestamp()
                    AND j.payload->>'context_sequence'=:sequence AND b.id=j.memory_batch_id AND NOT b.history_hidden
                    AND COALESCE(jsonb_array_length(b.input_payload->'conversation_starts'),1)=CAST(:count AS integer)
                RETURNING j.id,j.memory_batch_id,j.session_id,j.request_id,j.turn_id,j.generation,j.actor_identity_id,b.playthrough_id
             ), entries AS (
                SELECT summary,n FROM jsonb_array_elements_text(CAST(:summaries AS jsonb)) WITH ORDINALITY m(summary,n)
             ), receipts AS (
                INSERT INTO public.core_worker_job
                    (job_type,state,session_id,request_id,turn_id,generation,actor_identity_id,payload)
                SELECT 'memory','ready',a.session_id,a.request_id,a.turn_id,a.generation,a.actor_identity_id,
                    jsonb_build_object('schema','synth.memory.result.v1','parent_job_id',a.id,
                        'batch_id',a.memory_batch_id,'conversation',e.n,'context_sequence',CAST(:sequence AS bigint))
                FROM accepted a CROSS JOIN entries e WHERE e.n>1
                RETURNING id,(payload->>'conversation')::integer AS n
             ), results AS (
                SELECT id,1 AS n FROM accepted UNION ALL SELECT id,n FROM receipts
             ), saved AS (
                INSERT INTO public.core_memory_summary (batch_id,job_id,summary,embedding)
                SELECT a.memory_batch_id,r.id,e.summary,CAST(:embedding AS public.vector)
                FROM accepted a CROSS JOIN results r JOIN entries e ON e.n=r.n
                ORDER BY e.n RETURNING id,job_id
             ) SELECT s.id,a.playthrough_id FROM saved s JOIN results r ON r.id=s.job_id CROSS JOIN accepted a ORDER BY r.n",
            ['job' => $jobId, 'session' => $sessionId, 'request' => $requestId, 'generation' => $generation, 'token' => $token,
                'count' => count($summaries), 'summaries' => json_encode($summaries, JSON_THROW_ON_ERROR),
                'sequence' => $contextSequence, 'embedding' => $embeddingJson]
        );
    }

    /** How many summaries are visible to the current reader. */
    public function countVisible(string $visibleCte): int
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        return (int) $this->connection()->fetchOne($visibleCte.'SELECT count(*) AS n FROM public.core_memory_summary s JOIN native_memory_batches b ON b.id=s.batch_id');
    }

    /**
     * Runs the composed dialogue-memory recall query. $query is built by the manager from fixed SQL fragments (visible-batch CTE, the
     * recall CTEs and one candidate selection) and uses only the named parameters :floor, :any, :all and :vector.
     *
     * @return list<array<string, mixed>>
     */
    public function recallCandidates(string $query, int $timeFloor, string $anyTerms, string $allTerms, ?string $vectorJson): array
    {
        $query = JsonbOperatorSql::plain($query);
        return $this->connection()->fetchAllAssociative($query, ['floor' => $timeFloor, 'any' => $anyTerms, 'all' => $allTerms, 'vector' => $vectorJson]);
    }

    /**
     * Runs an optional diary recall query inside a savepoint so a timeout cannot abort the caller's transaction. $query uses the
     * positional placeholders $1..$4 (floor, any terms, all terms, vector). A statement cancelled by a timeout or by the user (SQLSTATE
     * 57014) returns null and leaves the transaction usable; any other failure throws. This is the one place that reads the SQLSTATE of
     * the failed result, so it keeps the native connection calls of the statement.
     *
     * @return list<array<string, mixed>>|null
     */
    public function recallDiaries(string $query, array $parameters): ?array
    {
        $connection = $this->connection()->getNativeConnection();
        if (@pg_query($connection, 'SAVEPOINT synth_diary_recall') === false) throw new \RuntimeException('Unable to isolate diary recall');
        if (!@pg_send_query_params($connection, $query, $parameters)) throw new \RuntimeException('Unable to query diary recall');
        $result = pg_get_result($connection);
        // Consume the query result before issuing savepoint recovery commands on this connection.
        while (pg_get_result($connection) !== false) {}
        $success = $result !== false && pg_result_status($result) === PGSQL_TUPLES_OK;
        $state = $result === false ? null : pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
        if (!$success && @pg_query($connection, 'ROLLBACK TO SAVEPOINT synth_diary_recall') === false) {
            throw new \RuntimeException('Unable to recover diary recall');
        }
        if (@pg_query($connection, 'RELEASE SAVEPOINT synth_diary_recall') === false) throw new \RuntimeException('Unable to finish diary recall');
        if ($success) return pg_fetch_all($result) ?: [];
        if ($state === '57014') return null;
        throw new \RuntimeException('Unable to read native diary memory');
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractMemorySummary> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractMemorySummary::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }


    // Embeddings added after publication by the memory-embedding worker. A summary corrected by a revision is recalled through the
    // revision text, which has no vector, so only unrevised summaries are embedded.

    private const MISSING_EMBEDDING = "s.status='active' AND s.embedding IS NULL
        AND NOT EXISTS (SELECT 1 FROM public.core_memory_summary_revision r WHERE r.summary_id=s.id)";

    /** Share one eligibility rule across counting, selection and the write after the provider returns. */
    private static function embeddingCandidates(bool $targeted = false): string
    {
        return JsonbOperatorSql::plain(MemoryHistorySql::embeddingBatches("WITH RECURSIVE pending AS MATERIALIZED (
            SELECT s.id,s.batch_id FROM public.core_memory_summary s WHERE ".self::MISSING_EMBEDDING
            .($targeted ? ' AND s.id=ANY(CAST(:ids AS bigint[]))' : '').")
        "));
    }

    /** How many eligible summaries have no embedding yet. */
    public function countMissingEmbeddings(): int
    {
        return (int) $this->connection()->fetchOne(self::embeddingCandidates().'SELECT count(*) FROM eligible');
    }

    /**
     * The oldest eligible summaries without an embedding: id, summary and summary_sha256.
     *
     * @return list<array{id: int|string, summary: string, summary_sha256: string}>
     */
    public function missingEmbeddings(int $limit): array
    {
        // Find candidate IDs without locking the backlog. Recheck the selected owners before releasing any text.
        $ids = $this->connection()->fetchFirstColumn(
            self::embeddingCandidates().'SELECT id FROM eligible ORDER BY id LIMIT ?',
            [max(1, $limit)]
        );
        if (!$ids) {
            return [];
        }
        return $this->inTransaction(function () use ($ids): array {
            $locked = $this->lockEditable($ids);
            if (!$locked) {
                return [];
            }
            return $this->connection()->fetchAllAssociative(
                self::embeddingCandidates(true)."SELECT s.id,s.summary,encode(sha256(convert_to(s.summary,'UTF8')),'hex') AS summary_sha256
                    FROM eligible e JOIN public.core_memory_summary s ON s.id=e.id ORDER BY s.id",
                ['ids' => '{' . implode(',', array_column($locked, 'id')) . '}']
            );
        });
    }

    /**
     * Stores the embedding of one summary, only while it still has none, still has the text that was embedded and has no revision.
     * Returns whether the row was written.
     */
    public function attachEmbedding(int $id, string $summarySha256, string $vectorJson): bool
    {
        return $this->inTransaction(function () use ($id, $summarySha256, $vectorJson): bool {
            // A separate statement after the actor lock sees any Forget that committed while we waited.
            if (!$this->lockEditable([$id])) {
                return false;
            }
            return $this->connection()->executeStatement(
                self::embeddingCandidates(true)."UPDATE public.core_memory_summary s SET embedding=CAST(:vector AS public.vector)
                 FROM eligible e WHERE s.id=e.id AND ".self::MISSING_EMBEDDING."
                    AND encode(sha256(convert_to(s.summary,'UTF8')),'hex')=:hash",
                ['ids' => '{' . $id . '}', 'vector' => $vectorJson, 'hash' => $summarySha256]
            ) === 1;
        });
    }

    // Memory administration (managers/MemoryManager/MemoryEditor): forget and restore only. A native summary's text is edited
    // through core_memory_summary_revision, which this slice does not write. They run inside the editor's management transaction.

    /**
     * Locks the given summaries and returns id, status and revision, in id order. Summaries that do not exist are absent.
     *
     * @param list<int|string> $ids
     * @return list<array<string, mixed>>
     */
    public function lockEditable(array $ids): array
    {
        // Forget, restore, undo and embedding writes take the publication lock before any summary row.
        // A selection can span actors. Lock each once in numeric order, then re-read only locked owners.
        $targets = '{' . implode(',', array_map('intval', $ids)) . '}';
        $actors = $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT b.actor_identity_id FROM public.core_memory_summary s
             JOIN public.core_memory_batch b ON b.id=s.batch_id
             WHERE s.id=ANY(CAST(? AS bigint[])) ORDER BY b.actor_identity_id',
            [$targets]
        );
        $batches = MemoryBatchDao::using($this->entityManager);
        foreach ($actors as $actor) {
            $batches->lockActorMemory($actor);
        }
        return $this->connection()->fetchAllAssociative(
            'SELECT s.id,s.status,s.revision FROM public.core_memory_summary s
             JOIN public.core_memory_batch b ON b.id=s.batch_id
             WHERE s.id=ANY(CAST(? AS bigint[])) AND b.actor_identity_id=ANY(CAST(? AS bigint[]))
             ORDER BY s.id FOR UPDATE OF s',
            [$targets, '{' . implode(',', $actors) . '}']
        );
    }

    /** Sets one summary's status and raises its revision, only while the revision is still $expectedRevision. */
    public function writeStatus(int $id, int $expectedRevision, string $status): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_memory_summary SET status=?,revision=revision+1 WHERE id=? AND revision=?',
            [$status, $id, $expectedRevision]
        ) === 1;
    }
}

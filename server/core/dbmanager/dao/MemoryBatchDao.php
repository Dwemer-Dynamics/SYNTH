<?php

// Reads core_memory_batch. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMemoryBatch;

/** Finds rows of core_memory_batch. */
final class MemoryBatchDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractMemoryBatch
    {
        return $this->fresh()->find(AbstractMemoryBatch::class, $id);
    }

    // Native memory batches. $visibleCte is the text of synth_memory_visible_batch_cte() (a WITH list ending in a space); it is only a
    // fragment of fixed SQL built by the manager, every value is bound. Statements throw a Doctrine exception when they fail, and run
    // inside the caller's native request transaction.

    /** Takes the actor's transaction-scoped memory advisory lock; it is held until the caller's open transaction ends. */
    public function lockActorMemory(int|string $actorId): void
    {
        $this->connection()->fetchAssociative("SELECT pg_advisory_xact_lock(hashtextextended('synth-memory:'||?,0))", [$actorId]);
    }

    /** The id and actor of a batch that is fully visible to the current reader, or null. @return array<string, mixed>|null */
    public function visibleBatch(string $visibleCte, int $batchId): ?array
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        $row = $this->connection()->fetchAssociative($visibleCte.'SELECT id,actor_identity_id FROM native_memory_generation_batches WHERE id=?', [$batchId]);

        return $row === false ? null : $row;
    }

    /** True when the batch is fully visible to the current reader. */
    public function isBatchVisible(string $visibleCte, int $batchId): bool
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        return $this->connection()->fetchAssociative($visibleCte.'SELECT id FROM native_memory_generation_batches WHERE id=?', [$batchId]) !== false;
    }

    /** True when the batch belongs to this actor and is fully visible to the current reader. */
    public function isBatchVisibleToActor(string $visibleCte, int $batchId, int $actorId): bool
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        return $this->connection()->fetchAssociative(
            $visibleCte.'SELECT id FROM native_memory_generation_batches WHERE id=? AND actor_identity_id=?',
            [$batchId, $actorId]
        ) !== false;
    }

    /** The input payload, packed text and input hash of a frozen batch, or null. @return array<string, mixed>|null */
    public function claimedInput(int $batchId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT input_payload,packed_message,
            encode(sha256(convert_to(input_payload::text,'UTF8')),'hex') AS input_sha256
            FROM public.core_memory_batch WHERE NOT history_hidden AND id=?",
            [$batchId]
        );

        return $row === false ? null : $row;
    }

    /** The oldest visible batch with no summary and no live, ready or (for this request) failed job, or null. */
    public function nextUnscheduledBatchId(string $visibleCte, string $sessionId, string $requestId): ?int
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        $id = $this->connection()->fetchOne(
            $visibleCte."SELECT b.id FROM native_memory_generation_batches b
                    WHERE NOT EXISTS (SELECT 1 FROM public.core_memory_summary s WHERE s.batch_id=b.id)
                    AND NOT EXISTS (SELECT 1 FROM public.core_worker_job j WHERE j.memory_batch_id=b.id
                        AND j.job_type='memory' AND (j.state='ready'
                            OR (j.state IN ('pending','running') AND j.deadline_at>clock_timestamp()
                                AND NOT (j.attempts>=3 AND j.lease_until<=clock_timestamp()))
                            OR (j.state='failed' AND j.session_id=:session
                                AND j.request_id=:request)))
                    ORDER BY b.first_gamets,b.id LIMIT 1",
            ['session' => $sessionId, 'request' => $requestId]
        );

        return $id === false ? null : (int) $id;
    }

    /**
     * The next descendant batch whose frozen prior summary is stale (batch columns plus root_id, previous_id, previous_text and
     * summary_revision), or null. @return array<string, mixed>|null
     */
    public function nextRebuildSource(string $visibleCte): ?array
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        $row = $this->connection()->fetchAssociative($visibleCte."
            SELECT b.*,latest.root_id,parent.id AS previous_id,parent.summary AS previous_text,parent.summary_revision,
                (SELECT snapshot_sequence FROM native_ancestry WHERE depth=1) AS capture_sequence
            FROM native_memory_evidence_batches b JOIN native_memory_latest_batches latest ON latest.id=b.id
            JOIN public.core_memory_batch_summary_source edge ON edge.batch_id=b.id
            JOIN native_memory_conversations frozen ON frozen.id=edge.summary_id
            JOIN native_memory_batch_families parent_family ON parent_family.id=frozen.batch_id
            JOIN native_memory_latest_batches parent_latest ON parent_latest.root_id=parent_family.root_id
            JOIN native_memory_batches parent_batch ON parent_batch.id=parent_latest.id
            JOIN native_memory_conversations parent ON parent.batch_id=parent_batch.id AND parent.conversation_no=frozen.conversation_no
            LEFT JOIN public.core_memory_batch_control control ON control.batch_id=latest.root_id
            WHERE NOT COALESCE(control.archived,FALSE) AND parent_batch.last_gamets<b.first_gamets
                AND frozen.status='active' AND parent.status='active'
                AND NOT EXISTS (SELECT 1 FROM native_memory_forgotten_families f WHERE f.root_id=latest.root_id)
                AND NOT EXISTS (SELECT 1 FROM native_memory_batches active WHERE active.id=b.id)
                AND (control.regenerate_batch_id=b.id OR NOT EXISTS (
                    SELECT 1 FROM public.core_memory_summary summary
                    JOIN public.core_memory_summary_revision correction ON correction.summary_id=summary.id
                    WHERE summary.batch_id=b.id))
            ORDER BY b.first_gamets,b.id LIMIT 1");

        return $row === false ? null : $row;
    }

    /**
     * Read one candidate scene, including a short lookahead beyond settlement. A quiet bucket change is
     * always safe to cut here. The bounded worker pass decides the cuts that depend on who was talking.
     *
     * @return list<array<string, mixed>>
     */
    public function uncoveredMemoryEvents(string $visibleCte, int $intervalTicks, int $settledCutoff, int $minimumEvents, int $quietTicks): array
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        return $this->connection()->fetchAllAssociative($visibleCte.", memory_candidates AS (
            SELECT history_event_id,type,data,gamets,ts,source_location,
                NULLIF(speaker_identity_id,reader_player_id) AS speaker_id,
                NULLIF(receipt_speech->>'listener_identity_id',reader_player_id::text) AS listener_id,
                octet_length(btrim(data,E' \t\n\r'||chr(11))) BETWEEN 1 AND 65536
                    AND NOT EXISTS (SELECT 1 FROM native_memory_evidence_batches b
                        JOIN public.core_memory_batch_source d ON d.batch_id=b.id
                        WHERE d.history_event_id=native_history.history_event_id) AS packable,
                lower(btrim(regexp_replace(COALESCE(source_location,''),'\\s+',' ','g'))) AS scene_location,
                round(gamets::numeric/CAST(:interval AS numeric),0) AS time_bucket
            FROM native_history WHERE gamets>0 AND gamets<CAST(:lookahead AS bigint)
                AND type IN ('inputtext','inputtext_s','chat','backgroundchat','narration',
                    'conversation_start','conversation_end','infoaction','funcret','death','combatend',
                    'combatbark','itemfound','itemtransfer')
                AND COALESCE(delivery_state,'spoken') IN ('emitted','spoken','presented')
                AND data NOT ILIKE '%#MEMORY:%'
        ), memory_boundaries AS (
            -- An unusable line isolates both sides, so later valid scenes can progress without bridging it.
            SELECT *,CASE WHEN NOT packable OR NOT lag(packable) OVER chronology OR scene_location='' OR
                scene_location IS DISTINCT FROM lag(scene_location) OVER chronology OR
                (time_bucket IS DISTINCT FROM lag(time_bucket) OVER chronology
                    AND COALESCE(gamets-max(gamets) FILTER (WHERE type IN ('inputtext','inputtext_s','chat'))
                        OVER (chronology ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)>=CAST(:quiet AS bigint),TRUE))
                THEN 1 ELSE 0 END AS boundary
            FROM memory_candidates WINDOW chronology AS (ORDER BY gamets,ts,history_event_id)
        ), memory_groups AS (
            SELECT *,sum(boundary) OVER (ORDER BY gamets,ts,history_event_id) AS scene_group
            FROM memory_boundaries
        ), memory_tails AS (
            SELECT DISTINCT input_payload->>'continue_at' AS next_id FROM native_memory_evidence_batches
            WHERE jsonb_exists(input_payload,'continue_at')
        ), memory_uncovered AS (
            SELECT g.*,CASE WHEN t.next_id IS NULL THEN 0 ELSE 1 END AS continuation
            FROM memory_groups g LEFT JOIN memory_tails t ON t.next_id=g.history_event_id::text WHERE g.packable
        ), memory_next_group AS (
            SELECT scene_group FROM memory_uncovered WHERE gamets<CAST(:cutoff AS bigint) GROUP BY scene_group
            HAVING count(*)>=CAST(:minimum AS integer) OR (array_agg(continuation ORDER BY gamets,ts,history_event_id))[1]=1
            ORDER BY scene_group LIMIT 1
        ) SELECT history_event_id,type,data,gamets,source_location,scene_location,speaker_id,listener_id,continuation,
                (SELECT snapshot_sequence FROM native_ancestry WHERE depth=1) AS capture_sequence
            FROM memory_uncovered
            WHERE scene_group=(SELECT scene_group FROM memory_next_group)
            ORDER BY gamets ASC,ts ASC,history_event_id ASC LIMIT 151", [
                'interval' => $intervalTicks, 'cutoff' => $settledCutoff, 'minimum' => $minimumEvents,
                'quiet' => $quietTicks, 'lookahead' => $settledCutoff + $quietTicks,
            ]);
    }

    /** The latest visible summary of a batch that ends strictly before $firstGamets (id, summary, summary_revision), or null. @return array<string, mixed>|null */
    public function priorSummary(string $visibleCte, int|string $firstGamets): ?array
    {
        $visibleCte = JsonbOperatorSql::plain($visibleCte);
        $row = $this->connection()->fetchAssociative(
            $visibleCte."SELECT s.id,s.summary,s.summary_revision FROM native_memory_batches b JOIN native_memory_effective_summaries s ON s.batch_id=b.id
              WHERE s.status='active' AND b.last_gamets<? ORDER BY b.last_gamets DESC,s.id DESC LIMIT 1",
            [$firstGamets]
        );

        return $row === false ? null : $row;
    }

    /** A delayed freeze must not attach work to a load that has already been parked. */
    private function checkWorld(string $playthrough, string $session, int|string $generation, int|string $sequence): void
    {
        $db = $this->connection();
        // Share management's fence and hold the session until the batch and its dependencies commit.
        $db->fetchOne("SELECT pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || ?, 0))", [$playthrough]);
        if ($db->fetchOne('SELECT 1 FROM public.core_timeline_archive WHERE source_scope = ? AND world_state IS NOT NULL LIMIT 1',
            [$playthrough]) && !$db->fetchOne(<<<'SQL'
                SELECT 1 FROM public.core_runtime_session r JOIN public.core_runtime_context c USING (session_id, playthrough_id)
                WHERE r.playthrough_id = ? AND r.session_id = ? AND r.active_generation = ? AND r.state = 'active'
                    AND c.generation = r.active_generation AND c.snapshot_sequence = ?
                    AND c.history_world IS NOT DISTINCT FROM (SELECT archive_id FROM public.core_timeline_archive
                        WHERE source_scope = r.playthrough_id AND natural_state IS NOT NULL)
                FOR SHARE OF r
                SQL, [$playthrough, $session, $generation, $sequence])) {
            throw new \DomainException('Memory load is no longer active.');
        }
    }

    /**
     * Freezes a batch input unless the actor already froze identical input (same source hash); the new id, or null when it already
     * existed.
     */
    public function insertFrozenBatch(int|string $actorId, string $playthroughId, string $sessionId, int|string $generation, int|string $contextSequence,
        string $sourceHash, string $inputJson, string $packedMessage, int|string $firstGamets, int|string $lastGamets): ?int
    {
        $this->checkWorld($playthroughId, $sessionId, $generation, $contextSequence);
        $id = $this->connection()->fetchOne(
            'INSERT INTO public.core_memory_batch (actor_identity_id,playthrough_id,session_id,generation,
                context_sequence,source_hash,input_payload,packed_message,first_gamets,last_gamets)
             VALUES (?,?,?,?,?,?,CAST(? AS jsonb),?,?,?)
             ON CONFLICT ON CONSTRAINT memory_batches_actor_identity_id_source_hash_key DO NOTHING RETURNING id',
            [$actorId, $playthroughId, $sessionId, $generation, $contextSequence, $sourceHash, $inputJson, $packedMessage, $firstGamets, $lastGamets]
        );

        return $id === false ? null : (int) $id;
    }

    /** Freezes a rebuilt batch input (no conflict clause); the new id. */
    public function insertRebuiltBatch(int|string $actorId, string $playthroughId, string $sessionId, int|string $generation, int|string $contextSequence,
        string $sourceHash, string $inputJson, string $packedMessage, int|string $firstGamets, int|string $lastGamets): int
    {
        $this->checkWorld($playthroughId, $sessionId, $generation, $contextSequence);
        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_memory_batch
            (actor_identity_id,playthrough_id,session_id,generation,context_sequence,source_hash,input_payload,packed_message,first_gamets,last_gamets)
            VALUES(?,?,?,?,?,?,CAST(? AS jsonb),?,?,?) RETURNING id',
            [$actorId, $playthroughId, $sessionId, $generation, $contextSequence, $sourceHash, $inputJson, $packedMessage, $firstGamets, $lastGamets]
        );
    }

    /** The id of the actor's batch with this source hash, or null. */
    public function findBatchIdBySourceHash(int|string $actorId, string $sourceHash): ?int
    {
        $id = $this->connection()->fetchOne('SELECT id FROM public.core_memory_batch WHERE NOT history_hidden AND actor_identity_id=? AND source_hash=?', [$actorId, $sourceHash]);

        return $id === false ? null : (int) $id;
    }

    /** Records which history events a new batch froze, in the order of the frozen input's events. */
    public function freezeSourcesFromInput(int|string $batchId, string $inputJson): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_memory_batch_source (batch_id,history_event_id,position)
             SELECT ?,(e.event->>\'history_event_id\')::bigint,e.ordinality
             FROM jsonb_array_elements(CAST(? AS jsonb)->\'events\') WITH ORDINALITY e(event,ordinality)',
            [$batchId, $inputJson]
        );
    }

    /** Copies another batch's frozen history sources onto a rebuilt batch. */
    public function copySources(int|string $batchId, int|string $fromBatchId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_memory_batch_source(batch_id,history_event_id,position)
            SELECT ?,history_event_id,position FROM public.core_memory_batch_source WHERE batch_id=?',
            [$batchId, $fromBatchId]
        );
    }

    /** Records the prior summary revision a batch froze. */
    public function freezeSummarySource(int|string $batchId, int|string $summaryId, int|string $summaryRevision): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_memory_batch_summary_source(batch_id,summary_id,summary_revision) VALUES(?,?,?)',
            [$batchId, $summaryId, $summaryRevision]
        );
    }

    /** Records that a batch rebuilds another (root) batch. */
    public function freezeRebuildLink(int|string $batchId, int|string $rootBatchId): void
    {
        $this->connection()->executeStatement('INSERT INTO public.core_memory_batch_rebuild(batch_id,root_batch_id) VALUES(?,?)', [$batchId, $rootBatchId]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractMemoryBatch> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractMemoryBatch::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }
}

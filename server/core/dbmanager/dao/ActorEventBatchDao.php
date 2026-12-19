<?php

// Reads core_actor_event_batch. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractActorEventBatch;

/** Finds rows of core_actor_event_batch. */
final class ActorEventBatchDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(string $sessionId, int|string $generation, string $playthroughId, string $batchId): ?AbstractActorEventBatch
    {
        return $this->fresh()->find(AbstractActorEventBatch::class, ['sessionId' => $sessionId, 'generation' => $generation, 'playthroughId' => $playthroughId, 'batchId' => $batchId]);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractActorEventBatch> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractActorEventBatch::class)->findBy([], ['sessionId' => 'ASC', 'generation' => 'ASC', 'playthroughId' => 'ASC', 'batchId' => 'ASC'], max(1, $limit)));
    }

    /**
     * The stored payloads of one batch of this owner while its session is still the active one, null when there is none, or
     * false when the read failed.
     *
     * @return array<string, mixed>|null|false
     */
    public function activePayloads(string $sessionId, int $generation, string $playthroughId, string $batchId): array|null|false
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "SELECT b.player_payload, b.input_payload FROM public.core_actor_event_batch b
                 JOIN public.core_runtime_session s ON s.session_id = b.session_id
                 WHERE b.session_id = :session AND b.generation = :generation AND b.playthrough_id = :playthrough AND b.batch_id = :batch
                   AND s.active_generation = b.generation AND s.playthrough_id = b.playthrough_id AND s.state = 'active'",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'batch' => $batchId]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row === false ? null : $row;
    }

    /**
     * Death batches of this owner recorded in the last 15 real minutes whose capture context's game time lies in
     * [$fromTicks, $toTicks] and after the end of this owner's previous stored combat_end, so an earlier combat's deaths
     * are never named again. Newest first, each with the actor_states of that context; false when the read failed.
     *
     * @return list<array{input_payload: string, actor_states: string}>|false
     */
    public function recentDeaths(string $sessionId, int $generation, string $playthroughId, int $fromTicks, int $toTicks): array|false
    {
        try {
            return $this->connection()->fetchAllAssociative(
                "SELECT b.input_payload, c.context_payload->'actor_states' AS actor_states
                   FROM public.core_actor_event_batch b
                   JOIN public.core_runtime_context c ON c.session_id = b.session_id AND c.generation = b.generation
                    AND c.playthrough_id = b.playthrough_id AND c.snapshot_sequence = b.context_sequence
                  WHERE b.session_id = :session AND b.generation = :generation AND b.playthrough_id = :playthrough
                    AND b.input_payload->'events' @> '[{\"kind\":\"death\"}]'::jsonb
                    AND b.recorded_at > clock_timestamp() - interval '15 minutes'
                    AND (c.context_payload->'world'->>'game_time_ticks')::bigint BETWEEN :from AND :to
                    AND (c.context_payload->'world'->>'game_time_ticks')::bigint > COALESCE((
                        SELECT MAX(((h.event_payload->>'party')::jsonb->'input_event'->'after'->>'game_time_ticks')::bigint)
                          FROM public.core_history_event h
                         WHERE h.session_id = :session AND h.generation = :generation AND h.playthrough_id = :playthrough
                           AND h.event_payload->>'type' = 'player_event'
                           AND (h.event_payload->>'party')::jsonb->'input_event'->>'kind' = 'combat_end'
                           AND ((h.event_payload->>'party')::jsonb->'input_event'->'after'->>'game_time_ticks')::bigint < :to), 0)
                  ORDER BY b.context_sequence DESC LIMIT 16",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'from' => $fromTicks, 'to' => $toTicks]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }
    }

    /**
     * Whether the reader of $historyCte died or came back from the dead (an actor_events death or resurrected record of its
     * form id and plugin) in a batch of its saved history scopes whose capture game time lies in ($afterGamets, $toGamets]
     * (the drunk state, A93-1). $historyCte is the reader's history CTE chain ending in `native_history_scopes`. Throws when
     * the statement fails.
     */
    public function lifeChangedBetween(string $historyCte, int $afterGamets, int $toGamets): bool
    {
        return $this->connection()->fetchOne(JsonbOperatorSql::plain($historyCte)."
            SELECT 1 FROM native_history_scopes s
            JOIN public.core_actor_identity a ON a.id=s.reader_identity_id
            JOIN public.core_actor_event_batch b ON b.session_id=s.session_id AND b.generation=s.generation
                AND b.playthrough_id=s.playthrough_id
            JOIN public.core_runtime_context c ON c.session_id=b.session_id AND c.generation=b.generation
                AND c.playthrough_id=b.playthrough_id AND c.snapshot_sequence=b.context_sequence
            WHERE c.history_event_id<=s.cutoff
                AND (c.context_payload->'world'->>'game_time_ticks')::bigint > ?
                AND (c.context_payload->'world'->>'game_time_ticks')::bigint <= ?
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(b.input_payload->'events') e
                    WHERE e->>'kind' IN ('death', 'resurrected')
                        AND upper(e->'actor'->>'form_id')=upper(a.full_form_id)
                        AND lower(e->'actor'->>'origin_plugin')=lower(a.origin_plugin))
            LIMIT 1",
            [$afterGamets, $toGamets]
        ) !== false;
    }

    /**
     * Records the batch against the active runtime context it was captured in. True when the row was written, false when the
     * context is not the active one or the statement failed.
     */
    public function insertForActiveContext(string $sessionId, int $generation, string $playthroughId, string $batchId, int $snapshotSequence, string $requestId, string $playerJson, string $inputJson, int $captureAgeMs): bool
    {
        try {
            $row = $this->connection()->fetchAssociative(
                "INSERT INTO public.core_actor_event_batch
                 (session_id, generation, playthrough_id, batch_id, context_sequence, request_id, player_payload, input_payload, capture_age_ms)
                 SELECT c.session_id, c.generation, c.playthrough_id, :batch, c.snapshot_sequence, :request, CAST(:player AS jsonb), CAST(:input AS jsonb), :age
                   FROM public.core_runtime_context c JOIN public.core_runtime_session s USING (session_id)
                  WHERE c.session_id = :session AND c.generation = :generation AND c.playthrough_id = :playthrough AND c.snapshot_sequence = :sequence
                    AND s.active_generation = c.generation AND s.playthrough_id = c.playthrough_id AND s.state = 'active' RETURNING batch_id",
                ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'batch' => $batchId,
                 'sequence' => $snapshotSequence, 'request' => $requestId, 'player' => $playerJson, 'input' => $inputJson, 'age' => $captureAgeMs]
            );
        } catch (\Doctrine\DBAL\Exception) {
            return false;
        }

        return $row !== false;
    }
}

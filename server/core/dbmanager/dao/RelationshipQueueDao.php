<?php

// The relationship evaluation and initialization queue statements of managers/Relationships/Legacy/async_queue.php
// (core_relationship_eval_queue and core_relationship_init_queue). Same SQL and literals on the same legacy session, so
// results and failures (query() logs and returns false) are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes the relationship queues on one legacy session. */
final class RelationshipQueueDao
{
    public function __construct(private readonly object $db) {}

    /**
     * Queues one evaluation per NPC. A request with a player action always replaces the pending one; otherwise it replaces
     * only a pending request without a player action.
     */
    public function queueEvaluation(int $npcId, string $json, bool $hasPlayerAction): void
    {
        $escapedJson = $this->db->escape($json);
        $hasPlayerActionSql = $hasPlayerAction ? 'true' : 'false';
        $this->db->query(
            "INSERT INTO core_relationship_eval_queue (npc_id, eval_data, created_at)
             VALUES ({$npcId}, '{$escapedJson}', NOW())
             ON CONFLICT (npc_id) DO UPDATE SET
                eval_data = CASE
                    WHEN {$hasPlayerActionSql} THEN '{$escapedJson}'
                    WHEN (core_relationship_eval_queue.eval_data->>'has_player_action')::boolean IS NOT TRUE THEN '{$escapedJson}'
                    ELSE core_relationship_eval_queue.eval_data
                END,
                created_at = CASE
                    WHEN {$hasPlayerActionSql} THEN NOW()
                    WHEN (core_relationship_eval_queue.eval_data->>'has_player_action')::boolean IS NOT TRUE THEN NOW()
                    ELSE core_relationship_eval_queue.created_at
                END"
        );
    }

    /** The next pending evaluations, fewest retries and oldest first. */
    public function pendingEvaluations(mixed $limit): array
    {
        return $this->db->fetchAll(
            "SELECT id, npc_id, eval_data, COALESCE(retry_count, 0) as retry_count
             FROM core_relationship_eval_queue
             ORDER BY COALESCE(retry_count, 0) ASC, created_at ASC
             LIMIT {$limit}"
        );
    }

    /** Removes these evaluations. @param list<mixed> $ids */
    public function deleteEvaluations(array $ids): void
    {
        $idList = implode(',', array_map('intval', $ids));
        $this->db->query("DELETE FROM core_relationship_eval_queue WHERE id IN ({$idList})");
    }

    /** Counts one more failed attempt of an evaluation, with its error. */
    public function retryEvaluation(int $id, string $error): void
    {
        $escapedError = $this->db->escape($error);
        $this->db->query(
            "UPDATE core_relationship_eval_queue
                 SET retry_count = COALESCE(retry_count, 0) + 1,
                     last_error = '{$escapedError}'
                 WHERE id = {$id}"
        );
    }

    /** The number of pending evaluations, as fetchOne returns it (cnt). */
    public function evaluationCount(): array
    {
        return $this->db->fetchOne(
            "SELECT COUNT(*) as cnt FROM core_relationship_eval_queue"
        );
    }

    /** Queues one initialization per NPC; the first request wins. */
    public function queueInitialization(int $npcId, string $json): void
    {
        $escapedJson = $this->db->escape($json);
        $this->db->query(
            "INSERT INTO core_relationship_init_queue (npc_id, init_data, created_at)
             VALUES ({$npcId}, '{$escapedJson}', NOW())
             ON CONFLICT (npc_id) DO NOTHING"
        );
    }

    /** The next pending initializations, fewest retries and oldest first. */
    public function pendingInitializations(mixed $limit): array
    {
        return $this->db->fetchAll(
            "SELECT id, npc_id, init_data, COALESCE(retry_count, 0) as retry_count
             FROM core_relationship_init_queue
             ORDER BY COALESCE(retry_count, 0) ASC, created_at ASC
             LIMIT {$limit}"
        );
    }

    /** Removes these initializations. @param list<mixed> $ids */
    public function deleteInitializations(array $ids): void
    {
        $idList = implode(',', array_map('intval', $ids));
        $this->db->query("DELETE FROM core_relationship_init_queue WHERE id IN ({$idList})");
    }

    /** Counts one more failed attempt of an initialization, with its error. */
    public function retryInitialization(int $id, string $error): void
    {
        $escapedError = $this->db->escape($error);
        $this->db->query(
            "UPDATE core_relationship_init_queue
                 SET retry_count = COALESCE(retry_count, 0) + 1,
                     last_error = '{$escapedError}'
                 WHERE id = {$id}"
        );
    }
}

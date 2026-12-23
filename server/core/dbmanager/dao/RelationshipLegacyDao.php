<?php

// The name-keyed reads and audit writes of the legacy relationship evaluator (managers/Relationships/Legacy): last listener,
// NPC by name, NPCs with relationship text, the relationship model's audit rows and the relationship timeline restore and
// clear of an NPC rollback. Same SQL and literals on the same legacy session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads NPC relationship sources and records relationship model calls on one legacy session. */
final class RelationshipLegacyDao
{
    public function __construct(private readonly object $db) {}

    /** The newest speech row of this speaker (its listener), as fetchOne returns it. */
    public function lastSpeechOf(mixed $speakerName): array
    {
        $escapedSpeaker = $this->db->escape($speakerName);

        return $this->db->fetchOne(
            "SELECT listener FROM core_speech WHERE speaker = '{$escapedSpeaker}' ORDER BY localts DESC LIMIT 1"
        );
    }

    /** The first NPC row with this exact name (its id), as fetchOne returns it. */
    public function npcIdByName(mixed $npcName): array
    {
        $escapedName = $this->db->escape($npcName);

        return $this->db->fetchOne(
            "SELECT id FROM core_npc WHERE npc_name = '" . $escapedName . "' LIMIT 1"
        );
    }

    /** The first NPC row with this exact name (id and extended_data), as fetchOne returns it. */
    public function npcExtendedByName(mixed $npcName): array
    {
        $escapedTarget = $this->db->escape($npcName);

        return $this->db->fetchOne(
            "SELECT id, extended_data FROM core_npc WHERE npc_name = '" . $escapedTarget . "' LIMIT 1"
        );
    }

    /** NPCs that have relationship text, by id. */
    public function npcsWithRelationshipText(int $limit): array
    {
        $query = "SELECT id, npc_name, relationships, extended_data
                  FROM core_npc
                  WHERE relationships IS NOT NULL AND relationships != ''
                  ORDER BY id
                  LIMIT " . $limit;

        return $this->db->fetchAll($query);
    }

    /** Records one relationship model call in core_audit_request. */
    public function recordAudit(array $row): mixed
    {
        return $this->db->insert('core_audit_request', $row);
    }

    /** Restores every unlocked legacy NPC's relationship keys from its newest history row at or before this game time; one row with affected. */
    public function restoreTimelineAt(mixed $timestamp): mixed
    {
        $timestamp = self::timelineStamp($timestamp, 'Invalid relationship restore query input.');

        return $this->db->fetchOne("WITH restore AS (
            SELECT c.id AS npc_id, h.extended_data
            FROM public.core_npc c
            JOIN LATERAL (
                SELECT h.extended_data
                FROM public.core_npc_history h
                WHERE h.npc_id = c.id
                  AND (h.gamets_last_updated <= {$timestamp} OR h.gamets_last_updated IS NULL)
                ORDER BY
                    h.gamets_last_updated DESC NULLS LAST,
                    CASE
                        WHEN h.extended_data ->> '_synth_history_source' LIKE 'relationship%' THEN 2
                        WHEN h.extended_data ->> '_synth_history_source' = 'infosave' THEN 1
                        ELSE 0
                    END DESC,
                    h.created DESC,
                    h.history_id DESC
                LIMIT 1
            ) h ON true
            WHERE c.npc_name <> 'The Narrator' AND c.actor_identity_id IS NULL
              AND NOT COALESCE((c.extended_data->>'relationships_locked')::boolean, false)
        ),
        updated AS (
            UPDATE public.core_npc c
            SET extended_data = (
                COALESCE(c.extended_data, '{}'::jsonb)
                - 'relationships' - 'relationships_analyzed' - 'relationships_inferred'
                - 'relationships_last_eval' - 'relationships_model' - 'relationships_updated'
                - '_synth_history_source'
            ) || jsonb_strip_nulls(jsonb_build_object(
                'relationships', restore.extended_data -> 'relationships',
                'relationships_analyzed', restore.extended_data -> 'relationships_analyzed',
                'relationships_inferred', restore.extended_data -> 'relationships_inferred',
                'relationships_last_eval', restore.extended_data -> 'relationships_last_eval',
                'relationships_model', restore.extended_data -> 'relationships_model',
                'relationships_updated', restore.extended_data -> 'relationships_updated'
            ))
            FROM restore
            WHERE c.id = restore.npc_id
            RETURNING c.id
        )
        SELECT COUNT(*)::int AS affected FROM updated");
    }

    /** Clears relationship keys written after this game time on legacy NPCs with no earlier history; one row with affected and sample_names. */
    public function clearTimelineAfter(mixed $timestamp): mixed
    {
        $timestamp = self::timelineStamp($timestamp, 'Invalid relationship clear query input.');

        return $this->db->fetchOne("WITH cleared AS (
            UPDATE public.core_npc AS c
            SET extended_data = c.extended_data
                - 'relationships' - 'relationships_analyzed' - 'relationships_inferred'
                - 'relationships_last_eval' - 'relationships_model' - 'relationships_updated'
                - '_synth_history_source'
            WHERE c.npc_name <> 'The Narrator' AND c.actor_identity_id IS NULL
              AND (c.gamets_last_updated > {$timestamp} OR c.gamets_last_updated IS NULL)
              AND c.extended_data IS NOT NULL
              AND c.extended_data ? 'relationships'
              AND NOT COALESCE((c.extended_data->>'relationships_locked')::boolean, false)
              AND NOT EXISTS (
                  SELECT 1 FROM public.core_npc_history h
                  WHERE h.npc_id = c.id
                    AND (h.gamets_last_updated <= {$timestamp} OR h.gamets_last_updated IS NULL)
                    AND h.extended_data IS NOT NULL
                    AND h.extended_data ? 'relationships'
              )
            RETURNING c.npc_name
        ), sample AS (
            SELECT npc_name FROM cleared ORDER BY npc_name LIMIT 10
        )
        SELECT (SELECT COUNT(*)::int FROM cleared) AS affected,
               COALESCE((SELECT string_agg(npc_name, ', ') FROM sample), '') AS sample_names");
    }

    // The game time is interpolated into the statement, so only a number is accepted.
    private static function timelineStamp(mixed $timestamp, string $error): float
    {
        if (!is_numeric($timestamp)) throw new \InvalidArgumentException($error);

        return (float) $timestamp;
    }
}

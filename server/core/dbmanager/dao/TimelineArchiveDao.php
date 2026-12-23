<?php

// Store detached, readable timelines without recreating any session, receipt or work item.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class TimelineArchiveDao {
    use UsesEntityManager;

    /** What a page shows of an archive. A copy is in use while a load will follow it or its world is live. */
    private const LISTED = <<<'SQL'
        archive_id, source_scope, snapshot_id, label, created_at, deleted_at,
        CASE WHEN state_copy IS NULL THEN 'transcript' WHEN jsonb_exists(state_copy, 'head') THEN 'history'
            WHEN jsonb_exists(state_copy, 'branch') THEN 'branch' ELSE 'state' END AS kind, jsonb_array_length(entries) AS total,
        (selected_save IS NOT NULL OR natural_state IS NOT NULL)::int AS in_use
        SQL;

    /** The catalogue remains readable after the original runtime rows have gone. $deleted lists Recovery instead. */
    public function catalogue(string $after, bool $includeState = false, bool $deleted = false): array {
        return $this->connection()->fetchAllAssociative('SELECT ' . self::LISTED . '
            FROM public.core_timeline_archive WHERE archive_id > CAST(? AS uuid)
              AND (state_copy IS NULL OR CAST(? AS boolean)) AND deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . '
            ORDER BY archive_id LIMIT 51', [$after ?: '00000000-0000-0000-0000-000000000000', $includeState ? 'true' : 'false']);
    }

    /**
     * Review or move unused copies to Recovery. The commit takes the lock every switch and restore takes, so a copy cannot
     * be chosen for a load while it is deleted. One changed, used or missing copy refuses the whole set.
     *
     * @param list<string> $ids
     */
    public function remove(array $ids, ?array $review): ?array {
        return $this->inTransaction(function () use ($ids, $review): ?array {
            $db = $this->connection();
            if ($review !== null) {
                $db->executeStatement('LOCK TABLE public.core_timeline_archive IN SHARE ROW EXCLUSIVE MODE NOWAIT');
            }
            $chosen = json_encode($ids, JSON_THROW_ON_ERROR);
            $rows = $db->fetchAllAssociative('SELECT ' . self::LISTED . ' FROM public.core_timeline_archive
                WHERE deleted_at IS NULL AND archive_id::text IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
                ORDER BY archive_id', [$chosen]);
            if (count($rows) !== count($ids) || array_sum(array_column($rows, 'in_use')) !== 0) {
                return null;
            }
            $digest = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
            if ($review === null) {
                return ['id' => $db->fetchOne('SELECT gen_random_uuid()'), 'digest' => $digest, 'rows' => $rows];
            }
            if (!hash_equals($review['digest'], $digest)) {
                return null;
            }
            $db->executeStatement('UPDATE public.core_timeline_archive SET deleted_at = now()
                WHERE archive_id::text IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))', [$chosen]);
            return ['id' => $review['id'], 'total' => count($rows)];
        });
    }

    /** Put one deleted copy back in the list. Null when it is not in Recovery any more. */
    public function recover(string $id): ?array {
        return (int) $this->connection()->executeStatement('UPDATE public.core_timeline_archive SET deleted_at = NULL
            WHERE archive_id = CAST(? AS uuid) AND deleted_at IS NOT NULL', [$id]) === 1 ? ['id' => $id] : null;
    }

    /** Page the stored projection without exposing any runtime payload. */
    public function read(string $id, int $offset): array {
        return $this->connection()->fetchFirstColumn(<<<'SQL'
            SELECT entries->i FROM public.core_timeline_archive
            CROSS JOIN LATERAL generate_series(CAST(? AS integer), LEAST(CAST(? AS integer) + 49,
                jsonb_array_length(entries) - 1)) AS i WHERE archive_id = CAST(? AS uuid) AND state_copy IS NULL
                AND deleted_at IS NULL
            SQL, [$offset, $offset, $id]);
    }

    /** Capture all branches as a chronology, never as the ancestry of a particular physical save.
     * Only ordinary delivered replies with a matching completed standard input are portable.
     * Extra payload fields (private routing, witness or hearer restrictions) fail closed.
     */
    private function chronology(string $source): string|false {
        $db = $this->connection();
        $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('recent:save:' || ?, 0))", [$source]);
        $sessions = $db->fetchFirstColumn(<<<'SQL'
            SELECT state FROM public.core_runtime_session WHERE playthrough_id = ? FOR UPDATE
            SQL, [$source]);
        if (!$sessions || array_diff($sessions, ['halted', 'expired'])) {
            return false;
        }
        return $db->fetchOne(<<<'SQL'
            SELECT jsonb_agg(line || jsonb_build_object('load', load_number) ORDER BY event_id)::text FROM (
                SELECT event_id, line, dense_rank() OVER (ORDER BY first_reply) AS load_number FROM (
                    SELECT event_id, line, min(event_id) OVER (PARTITION BY session_id, generation, lane) AS first_reply
                    FROM (
                        SELECT h.id AS event_id, h.session_id, h.generation, p.canonical_event->>'runtime_variant' AS lane,
                            jsonb_build_object('frontier', c.history_event_id::text,
                            'event', h.id::text, 'ticks', e.gamets::text, 'text', e.data,
                            'lane', p.canonical_event->>'runtime_variant', 'client', p.canonical_event->>'client_version',
                            'runtime', p.canonical_event->>'runtime_version', 'delivery', e.delivery_state) AS line
                        FROM public.core_history_event h
                        JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid AND e.synth_session_id = h.session_id
                            AND e.synth_generation = h.generation AND e.synth_context_sequence = h.context_sequence
                            AND e.synth_request_id = h.request_id AND h.event_payload = to_jsonb(e)
                        JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                            AND c.snapshot_sequence = h.context_sequence AND c.playthrough_id = h.playthrough_id
                            AND c.context_payload->>'playthrough_id' = h.playthrough_id
                        JOIN public.core_protocol_event p ON p.session_id = h.session_id AND p.generation = h.generation
                            AND p.request_id = h.request_id AND p.event_type IN ('input_text', 'input_audio')
                            AND p.canonical_event @> jsonb_build_object('protocol_version', 2, 'game', 'fo4',
                                'type', p.event_type, 'request_id', p.request_id, 'session_id', p.session_id,
                                'generation', p.generation, 'turn_id', p.turn_id, 'context_sequence', h.context_sequence)
                            AND p.canonical_event->>'runtime_variant' IN ('flat', 'vr')
                            AND p.canonical_event->>'client_version' ~ '^[!-~]{1,64}$'
                            AND p.canonical_event->>'runtime_version' ~ '^[!-~]{1,64}$'
                            AND jsonb_typeof(p.canonical_event->'payload') = 'object'
                            AND (NOT jsonb_exists(p.canonical_event->'payload', 'control')
                                OR p.canonical_event#>>'{payload,control,mode}' = 'STANDARD')
                        JOIN public.core_request_execution x ON x.session_id = p.session_id AND x.generation = p.generation
                            AND x.request_id = p.request_id AND x.turn_id = p.turn_id AND x.event_type = p.event_type
                            AND x.request_sha256 = p.event_sha256 AND x.state = 'complete' AND x.error_code IS NULL
                        WHERE h.playthrough_id = ? AND h.scene_context_sequence IS NULL AND e.type = 'chat'
                            AND e.delivery_state IN ('spoken', 'presented') AND e.data IS NOT NULL
                        ORDER BY h.id LIMIT 10001
                        FOR SHARE OF h, e, c, p, x
                    ) AS delivered
                ) AS loads
            ) AS numbered
            SQL, [$source]) ?? false;
    }

    /** Rebuild the reviewed content while holding the same ownership locks through insertion.
     * A copy reads only its retained snapshot, so later changes to the original cannot leak in.
     */
    public function capture(string $source, ?string $snapshot, string $label, ?array $review): ?array {
        return $this->inTransaction(function () use ($source, $snapshot, $label, $review): ?array {
            $db = $this->connection();
            $entries = $snapshot === null ? $this->chronology($source) : $db->fetchOne(<<<'SQL'
                SELECT entries::text FROM public.core_timeline_archive WHERE archive_id = CAST(? AS uuid) AND state_copy IS NULL
                    AND source_scope = ? AND snapshot_id IS NULL AND deleted_at IS NULL FOR SHARE
                SQL, [$snapshot, $source]);
            if (!$entries || strlen($entries) > 16777216) {
                return null;
            }
            $summary = $db->fetchAssociative(<<<'SQL'
                SELECT count(*) AS total, max((item->>'load')::integer) AS loads,
                    count(*) FILTER (WHERE item->>'lane' = 'vr') AS vr
                FROM jsonb_array_elements(CAST(? AS jsonb)) AS item
                SQL, [$entries]);
            $total = (int) $summary['total'];
            if ($total < 1 || $total > 10000) {
                return null;
            }
            $digest = hash('sha256', json_encode([$source, $snapshot, $label], JSON_THROW_ON_ERROR) . $entries);
            if ($review === null) {
                return [
                    'digest' => $digest, 'total' => $total, 'id' => $db->fetchOne('SELECT gen_random_uuid()'),
                    'loads' => (int) $summary['loads'], 'vr' => (int) $summary['vr'],
                ];
            }
            if (!hash_equals($review['digest'], $digest)) {
                return null;
            }
            $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_timeline_archive (archive_id, source_scope, snapshot_id, label, entries)
                VALUES (?, ?, ?, ?, CAST(? AS jsonb))
                SQL, [$review['id'], $source, $snapshot, $label, $entries]);
            return ['id' => $review['id'], 'total' => $total];
        });
    }
}

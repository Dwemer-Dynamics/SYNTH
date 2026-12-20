<?php

// Reviewed server state belongs to one runtime scope and its original player identity.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class TimelineStateDao {
    use UsesEntityManager;

    /** Fence new loads and writers. Never guess which scope an unbound worker owns. */
    private function lockOwner(string $source): ?array {
        $db = $this->connection();
        if ($db->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            return null;
        }
        $db->executeStatement("SET LOCAL lock_timeout = '1s'");
        $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('recent:save:' || ?, 0))", [$source]);
        $db->executeStatement(<<<'SQL'
            LOCK TABLE public.core_runtime_session, public.core_runtime_context, public.core_worker_job,
                public.core_request_execution, public.core_location, public.core_bgl_enrollment IN SHARE MODE NOWAIT
            SQL);
        $db->executeStatement(<<<'SQL'
            LOCK TABLE public.core_location_state, public.core_bgl_npc_rule IN SHARE ROW EXCLUSIVE MODE NOWAIT
            SQL);
        if ($db->fetchOne("SELECT 1 FROM public.core_worker_job WHERE state IN ('pending', 'running') LIMIT 1")
            || $db->fetchOne("SELECT 1 FROM public.core_request_execution WHERE state IN ('claimed', 'streaming') LIMIT 1")) {
            return null;
        }
        // Replacing whole rows must never erase an extension column or cascade into dependants.
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_constraint WHERE confrelid IN
                ('public.core_location_state'::regclass, 'public.core_bgl_npc_rule'::regclass)
            UNION ALL
            SELECT 1 FROM pg_attribute WHERE attnum > 0 AND NOT attisdropped AND (
                (attrelid = 'public.core_location_state'::regclass AND attname NOT IN
                    ('playthrough_id', 'location_id', 'cleared', 'discovered', 'updated_at'))
                OR (attrelid = 'public.core_bgl_npc_rule'::regclass AND attname NOT IN
                    ('id', 'playthrough_id', 'npc_form_id', 'drive', 'job', 'merchant', 'updated_at')))
            LIMIT 1
            SQL)) {
            return null;
        }
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM public.core_bgl_npc_rule r
            LEFT JOIN public.core_bgl_enrollment e USING (playthrough_id, npc_form_id)
            WHERE r.playthrough_id = ? AND e.id IS NULL LIMIT 1
            SQL, [$source])) {
            return null;
        }
        $sessions = $db->fetchAllAssociative(<<<'SQL'
            SELECT session_id, active_generation, state, runtime_variant, client_version, runtime_version,
                game, xmin::text AS revision FROM public.core_runtime_session
            WHERE playthrough_id = ? ORDER BY session_id
            SQL, [$source]);
        foreach ($sessions as $row) {
            if ($row['game'] !== 'fo4' || !in_array($row['state'], ['halted', 'expired'], true)
                || !in_array($row['runtime_variant'], ['flat', 'vr'], true)) {
                return null;
            }
        }

        // Require a completed context for a current binding and one unambiguous player across loads.
        $anchor = $db->fetchAssociative(<<<'SQL'
            SELECT a.id, a.full_form_id, a.origin_plugin, a.first_seen_at AT TIME ZONE 'UTC' AS first_seen,
                c.session_id, c.generation, c.snapshot_sequence, p.event_sha256
            FROM public.core_runtime_session r
            JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                AND c.playthrough_id = r.playthrough_id AND c.history_event_id IS NOT NULL
                AND c.context_payload->>'playthrough_id' = r.playthrough_id
                AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
            JOIN public.core_actor_identity a ON a.id = c.player_identity_id AND a.game = 'fo4'
                AND a.playthrough_id = r.playthrough_id AND c.context_payload#>>'{player,playthrough_id}' = a.playthrough_id
                AND upper(a.full_form_id) = upper(c.context_payload#>>'{player,form_id}')
                AND lower(a.origin_plugin) = lower(c.context_payload#>>'{player,origin_plugin}')
            JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                AND p.event_type = 'context' AND p.canonical_event->'payload' = c.context_payload
                AND p.canonical_event @> jsonb_build_object('protocol_version', 2, 'type', 'context', 'game', 'fo4',
                    'session_id', p.session_id, 'request_id', p.request_id, 'turn_id', p.turn_id,
                    'generation', p.generation, 'runtime_variant', r.runtime_variant,
                    'client_version', r.client_version, 'runtime_version', r.runtime_version)
            JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.generation = p.generation
                AND e.request_id = p.request_id AND e.turn_id = p.turn_id AND e.event_type = p.event_type
                AND e.request_sha256 = p.event_sha256 AND e.state = 'complete' AND e.error_code IS NULL
            WHERE r.playthrough_id = ?
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context later
                    WHERE later.playthrough_id = r.playthrough_id AND later.received_at > c.received_at)
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context other
                    WHERE other.playthrough_id = r.playthrough_id AND other.player_identity_id <> a.id)
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer
                    WHERE newer.session_id = c.session_id AND newer.generation = c.generation
                        AND newer.snapshot_sequence > c.snapshot_sequence)
            ORDER BY c.received_at DESC, c.session_id, p.request_id LIMIT 1 FOR SHARE OF a, p
            SQL, [$source]);
        if (!$anchor) {
            return null;
        }
        return [
            'owner' => hash('sha256', json_encode([$source, $anchor['id'], $anchor['full_form_id'],
                $anchor['origin_plugin'], $anchor['first_seen']], JSON_THROW_ON_ERROR)),
            'load' => hash('sha256', json_encode([$sessions, $anchor], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Only mutable location flags and authored rules are portable. No text, jobs or runtime row IDs. */
    private function projection(string $source): string {
        return $this->connection()->fetchOne(<<<'SQL'
            SELECT jsonb_build_object(
                'versions', (SELECT jsonb_agg(DISTINCT jsonb_build_array(runtime_variant, client_version, runtime_version)
                    ORDER BY jsonb_build_array(runtime_variant, client_version, runtime_version))
                    FROM public.core_runtime_session WHERE playthrough_id = ?),
                'locations', COALESCE((SELECT jsonb_agg(to_jsonb(loc) ORDER BY location_id) FROM (
                    SELECT s.location_id, l.plugin, l.baseid, l.kind, s.cleared, s.discovered
                    FROM public.core_location_state s JOIN public.core_location l USING (location_id)
                    WHERE s.playthrough_id = ? LIMIT 10001) loc), '[]'::jsonb),
                'rules', COALESCE((SELECT jsonb_agg(to_jsonb(rule) ORDER BY npc_form_id) FROM (
                    SELECT npc_form_id, npc_plugin, drive, job, merchant FROM public.core_bgl_npc_rule
                    JOIN public.core_bgl_enrollment USING (playthrough_id, npc_form_id)
                    WHERE playthrough_id = ? LIMIT 10001) rule), '[]'::jsonb))::text
            SQL, [$source, $source, $source]);
    }

    /** Save the preimage on restore. The reviewed UUID also makes an accidental replay fail atomically. */
    public function change(string $source, ?string $archive, string $label, ?array $review): ?array {
        return $this->inTransaction(function () use ($source, $archive, $label, $review): ?array {
            $db = $this->connection();
            $binding = $this->lockOwner($source);
            if (!$binding) {
                return null;
            }
            $current = $this->projection($source);
            $target = $current;
            if ($archive !== null) {
                $row = $db->fetchAssociative(<<<'SQL'
                    SELECT state_copy::text AS payload, state_digest FROM public.core_timeline_archive
                    WHERE archive_id = ? AND source_scope = ? AND state_copy IS NOT NULL FOR SHARE
                    SQL, [$archive, $source]);
                if (!$row || !hash_equals($row['state_digest'], hash('sha256', $archive . $binding['owner'] . $row['payload']))) {
                    return null;
                }
                $target = $row['payload'];
                // A Form ID can be reused after a load-order change. Require its original plugin too.
                if ($db->fetchOne(<<<'SQL'
                    SELECT 1 FROM jsonb_to_recordset(CAST(? AS jsonb)->'rules') AS r(npc_form_id text, npc_plugin text)
                    LEFT JOIN public.core_bgl_enrollment e ON e.playthrough_id = ?
                        AND e.npc_form_id = r.npc_form_id AND e.npc_plugin = r.npc_plugin
                    WHERE e.id IS NULL LIMIT 1
                    SQL, [$target, $source])) {
                    return null;
                }
            }
            if (max(strlen($current), strlen($target)) > 4194304) {
                return null;
            }
            $before = json_decode($current, true, 8, JSON_THROW_ON_ERROR);
            $after = json_decode($target, true, 8, JSON_THROW_ON_ERROR);
            $counts = [
                'locations' => count($after['locations']), 'rules' => count($after['rules']),
                'oldLocations' => count($before['locations']), 'oldRules' => count($before['rules']),
            ];
            if (max($counts) > 10000 || ($archive === null && array_sum($counts) === 0)) {
                return null;
            }
            $digest = hash('sha256', json_encode([$source, $archive, $label, $binding, $current, $target], JSON_THROW_ON_ERROR));
            if ($review === null) {
                return $counts + ['id' => $db->fetchOne('SELECT gen_random_uuid()'), 'digest' => $digest];
            }
            if (!hash_equals($review['digest'], $digest)) {
                return null;
            }
            $id = $review['id'];
            $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_timeline_archive
                    (archive_id, source_scope, snapshot_id, label, entries, state_copy, state_digest)
                VALUES (?, ?, ?, ?, '[]', CAST(? AS jsonb), ?)
                SQL, [$id, $source, $archive, $label, $current, hash('sha256', $id . $binding['owner'] . $current)]);
            if ($archive !== null) {
                $this->replace($source, $target);
                $actual = json_decode($this->projection($source), true, 8, JSON_THROW_ON_ERROR);
                if ($actual['locations'] !== $after['locations'] || $actual['rules'] !== $after['rules']) {
                    throw new \RuntimeException('State verification failed.');
                }
            }
            return $counts + ['id' => $id];
        });
    }

    /** Resolve location identity again and allocate fresh rule IDs. A mismatch rolls back the undo row too. */
    private function replace(string $source, string $target): void {
        $db = $this->connection();
        $db->executeStatement('DELETE FROM public.core_location_state WHERE playthrough_id = ?', [$source]);
        $db->executeStatement('DELETE FROM public.core_bgl_npc_rule WHERE playthrough_id = ?', [$source]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.core_location_state (playthrough_id, location_id, cleared, discovered)
            SELECT ?, l.location_id, s.cleared, s.discovered
            FROM jsonb_to_recordset(CAST(? AS jsonb)->'locations')
                AS s(location_id bigint, plugin text, baseid integer, kind text, cleared boolean, discovered boolean)
            JOIN public.core_location l USING (location_id, plugin, baseid, kind)
            SQL, [$source, $target]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.core_bgl_npc_rule (playthrough_id, npc_form_id, drive, job, merchant)
            SELECT ?, npc_form_id, drive, job, merchant FROM jsonb_to_recordset(CAST(? AS jsonb)->'rules')
                AS r(npc_form_id text, drive text, job text, merchant text)
            SQL, [$source, $target]);
    }
}

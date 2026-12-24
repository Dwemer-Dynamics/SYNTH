<?php

// Reviewed server state belongs to one runtime scope and its original player identity.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

final class TimelineStateDao {
    use UsesEntityManager;
    use TimelineProgress;
    use TimelineObservations;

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
        if (!$this->portable($source)) {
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
            'player' => (int)$anchor['id'],
            'sequence' => $anchor['snapshot_sequence'],
            'session' => $anchor['session_id'], 'generation' => $anchor['generation'],
            'load' => hash('sha256', json_encode([$sessions, $anchor], JSON_THROW_ON_ERROR)),
        ];
    }

    /** Bind branches to the first context's exact saved reference, never a timestamp or a save notice. */
    private function branchAnchor(string $source, array $binding): ?string {
        $db = $this->connection();
        $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$source]);
        $db->executeStatement('LOCK TABLE public.core_actor_identity, public.core_protocol_event IN SHARE MODE NOWAIT');
        $db->executeStatement('LOCK TABLE public.core_npc_place IN SHARE ROW EXCLUSIVE MODE NOWAIT');
        if (!$this->portablePlaces($source)) {
            return null;
        }
        return $this->anchorProof($source, $binding['session'], (int)$binding['generation'], true);
    }

    /** Recheck a retained load without requiring it to still be the newest session. */
    private function anchorProof(string $source, string $session, int $generation, bool $latest): ?string {
        $db = $this->connection();
        // Both endpoints need completed v2 evidence. Repeated loads may have different session IDs.
        $rows = $db->fetchAllAssociative(<<<'SQL'
            WITH first AS (
                SELECT * FROM public.core_runtime_context WHERE session_id = ? AND generation = ?
                ORDER BY snapshot_sequence LIMIT 1
            )
            SELECT a.session_id, a.generation, a.snapshot_sequence, a.history_event_id, r.runtime_variant,
                r.runtime_version, r.client_version, proof.event_sha256
            FROM first f
            JOIN public.core_runtime_session r ON r.session_id = f.session_id AND r.playthrough_id = f.playthrough_id
            JOIN public.core_runtime_context a ON a.session_id = f.context_payload#>>'{loaded_context,session_id}'
                AND a.generation::text = f.context_payload#>>'{loaded_context,generation}'
                AND a.snapshot_sequence::text = f.context_payload#>>'{loaded_context,context_sequence}'
                AND a.playthrough_id = f.playthrough_id AND a.player_identity_id = f.player_identity_id
                AND a.received_at < f.received_at AND a.history_event_id IS NOT NULL
                AND (a.session_id <> f.session_id OR a.generation < f.generation)
            JOIN public.core_runtime_session s ON s.session_id = a.session_id AND s.runtime_variant = r.runtime_variant
                AND s.game = r.game AND s.client_version = r.client_version AND s.runtime_version = r.runtime_version
            JOIN LATERAL (
                SELECT max(p.event_sha256) FILTER (WHERE c.session_id = a.session_id AND c.generation = a.generation)
                    AS event_sha256
                FROM (VALUES (a.session_id, a.generation, a.snapshot_sequence, a.context_payload),
                             (f.session_id, f.generation, f.snapshot_sequence, f.context_payload))
                    AS c(session_id, generation, sequence, payload)
                JOIN public.core_protocol_event p USING (session_id, generation)
                JOIN public.core_request_execution e USING (session_id, generation, request_id, turn_id, event_type)
                JOIN public.core_actor_identity player ON player.id = f.player_identity_id
                WHERE p.event_type = 'context' AND p.canonical_event->'payload' = c.payload
                    AND c.payload @> jsonb_build_object('snapshot_sequence', c.sequence, 'playthrough_id', f.playthrough_id)
                    AND c.payload#>>'{player,playthrough_id}' = f.playthrough_id
                    AND upper(c.payload#>>'{player,form_id}') = upper(player.full_form_id)
                    AND lower(c.payload#>>'{player,origin_plugin}') = lower(player.origin_plugin)
                    AND p.canonical_event @> jsonb_build_object('protocol_version', 2, 'type', 'context', 'game', 'fo4',
                        'session_id', p.session_id, 'request_id', p.request_id, 'turn_id', p.turn_id,
                        'generation', p.generation, 'runtime_variant', r.runtime_variant,
                        'client_version', r.client_version, 'runtime_version', r.runtime_version)
                    AND e.request_sha256 = p.event_sha256 AND e.state = 'complete' AND e.error_code IS NULL
                HAVING count(*) = 2 AND count(DISTINCT (c.session_id, c.generation)) = 2
            ) proof ON true
            WHERE f.playthrough_id = ? AND f.history_event_id IS NOT NULL
                AND f.history_parent IS DISTINCT FROM 'null'::jsonb
                AND jsonb_exists(r.capabilities, 'context.saved_anchor')
                AND f.context_payload->'loaded_context' = jsonb_build_object('session_id', a.session_id,
                    'generation', a.generation, 'context_sequence', a.snapshot_sequence, 'playthrough_id', a.playthrough_id)
                AND s.playthrough_id = f.playthrough_id AND jsonb_exists(s.capabilities, 'context.saved_anchor')
                AND (CAST(? AS bigint) = 0 OR NOT EXISTS (SELECT 1 FROM public.core_runtime_context c WHERE c.playthrough_id = f.playthrough_id
                    AND (c.session_id, c.generation) <> (f.session_id, f.generation)
                    AND c.received_at >= f.received_at))
            LIMIT 2
            SQL, [$session, $generation, $source, (int)$latest]);
        return count($rows) === 1 ? hash('sha256', json_encode($rows[0], JSON_THROW_ON_ERROR)) : null;
    }

    /** Management and runtime swaps must reject the same schema and ownership changes. */
    private function portable(string $source): bool {
        $db = $this->connection();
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
            return false;
        }
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM public.core_bgl_npc_rule r
            LEFT JOIN public.core_bgl_enrollment e USING (playthrough_id, npc_form_id)
            WHERE r.playthrough_id = ? AND e.id IS NULL LIMIT 1
            SQL, [$source])) {
            return false;
        }
        return true;
    }

    /** Confirm all remembered places still belong to identified actors. */
    private function portablePlaces(string $source): bool {
        $db = $this->connection();
        // Replacing remembered places must not lose unknown fields or strand another owner's records.
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_constraint WHERE confrelid = 'public.core_npc_place'::regclass
            UNION ALL SELECT 1 FROM pg_attribute WHERE attrelid = 'public.core_npc_place'::regclass
                AND attnum > 0 AND NOT attisdropped AND attname NOT IN ('id', 'playthrough_id', 'npc_form_id',
                    'npc_plugin', 'npc_name', 'place_name', 'location_form_id', 'location_plugin', 'location_name',
                    'gamets', 'created_at', 'updated_at')
            UNION ALL SELECT 1 FROM public.core_npc_place n WHERE n.playthrough_id = ?
                AND NOT EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.playthrough_id = n.playthrough_id
                    AND a.game = 'fo4' AND upper(a.full_form_id) = upper(n.npc_form_id) AND lower(a.origin_plugin) = lower(n.npc_plugin))
            LIMIT 1
            SQL, [$source])) {
            return false;
        }
        return true;
    }

    /** Active saved world UUID for $source, or null for the natural world. */
    public function activeWorld(string $source): ?string {
        $world = $this->connection()->fetchOne(
            'SELECT archive_id FROM public.core_timeline_archive WHERE source_scope = ? AND natural_state IS NOT NULL',
            [$source]
        );
        return is_string($world) && $world !== '' ? $world : null;
    }

    /** Hold the world switch lock and require $source to still own $expected (null for natural) before $edit runs. */
    public function editExpectedWorld(string $source, ?string $expected, \Closure $edit): mixed {
        $db = $this->connection();
        $write = function () use ($db, $source, $expected, $edit): mixed {
            $db->executeStatement('LOCK TABLE public.core_timeline_archive IN ROW EXCLUSIVE MODE');
            if ($db->fetchOne('SHOW transaction_isolation') !== 'read committed'
                || $this->activeWorld($source) !== $expected) {
                throw new \DomainException('World changed during edit. Reload before retrying.');
            }
            return $edit();
        };
        $driver = $db->getDriver();
        if ($db->isTransactionActive()
            || ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver && !$driver->session()->isTransactionIdle())) {
            return $write();
        }
        return $this->inTransaction($write);
    }

    /** Bind an edit before it can queue behind a switch. The second read must see the lock holder's commit.
     * Keep the conflicting lock through the write, including when the caller owns the transaction.
     */
    public function editWorld(?string $source, \Closure $edit): mixed {
        $db = $this->connection();
        // Quest steps carry only a quest ID, and a journal wipe spans all playthroughs.
        // Capture every active owner for those edits before any other lookup can queue.
        $active = static fn () => $source === null
            ? $db->fetchFirstColumn('SELECT archive_id FROM public.core_timeline_archive
                WHERE natural_state IS NOT NULL ORDER BY archive_id')
            : $db->fetchOne('SELECT archive_id FROM public.core_timeline_archive
                WHERE source_scope = ? AND natural_state IS NOT NULL', [$source]);
        $expected = $active();
        $write = static function () use ($db, $active, $expected, $edit): mixed {
            $db->executeStatement('LOCK TABLE public.core_timeline_archive IN ROW EXCLUSIVE MODE');
            if ($db->fetchOne('SHOW transaction_isolation') !== 'read committed'
                || $active() !== $expected) {
                throw new \DomainException('World changed during edit. Reload before retrying.');
            }
            return $edit();
        };
        $driver = $db->getDriver();
        if ($db->isTransactionActive()
            || ($driver instanceof \Synth\Core\Doctrine\SharedSessionDriver && !$driver->session()->isTransactionIdle())) {
            return $write();
        }
        return $this->inTransaction($write);
    }

    /** Resolve a world once per load inside the caller's context transaction.
     * Keep the wire anchor unchanged even when the history parent is overridden.
     */
    public function admitHistory(string $session, int $generation, string $source, int $player, string $payload, bool $v2): array {
        $db = $this->connection();
        $stamped = $v2 && preg_match('/:save:([a-f0-9-]{36})$/D', $session, $match);
        // Take the management fence before reading selection, even for a natural or repeat load.
        // No swap may outlive a failed context insert.
        $inTransaction = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();
        if (!$inTransaction || $db->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            throw new \DomainException('World admission needs a current transaction.');
        }
        $db->executeStatement("SET LOCAL lock_timeout = '1s'");
        $db->fetchOne("SELECT pg_advisory_xact_lock_shared(hashtextextended('recent:save:' || ?, 0))", [$source]);
        $active = $db->fetchOne('SELECT archive_id FROM public.core_timeline_archive
            WHERE source_scope = ? AND natural_state IS NOT NULL', [$source]) ?: null;
        if (!$stamped && !$active && !$db->fetchOne('SELECT 1 FROM public.core_timeline_archive
            WHERE source_scope = ? AND world_state IS NOT NULL LIMIT 1', [$source])) {
            return [null, null];
        }
        if (!$db->fetchOne("SELECT 1 FROM public.core_runtime_session WHERE session_id = ? AND active_generation = ?
            AND state = 'active' AND game = 'fo4' AND playthrough_id IN (?, 'unbound:' || runtime_variant) FOR SHARE",
            [$session, $generation, $source])) {
            throw new \DomainException('Stale world admission.');
        }
        $prior = $db->fetchAssociative(<<<'SQL'
            SELECT history_parent::text AS parent, history_world, (player_identity_id = ? AND playthrough_id = ? AND context_payload->'loaded_context'
                IS NOT DISTINCT FROM CAST(? AS jsonb)->'loaded_context')::int AS same
            FROM public.core_runtime_context WHERE session_id = ? AND generation = ?
            ORDER BY snapshot_sequence LIMIT 1
            SQL, [$player, $source, $payload, $session, $generation]);
        if ($prior) {
            if (($v2 && !$prior['same']) || $active !== $prior['history_world']) {
                throw new \DomainException('Save or world changed within a load.');
            }
            return [$prior['parent'], $active];
        }
        [$parent, $world] = $stamped
            ? $this->selectedHistory($session, $generation, $source, $player, $payload, $match[1])
            : [null, null];
        if ($v2 && !$parent) {
            // A replacement session loses the disk stamp after acknowledgement. Follow the wire anchor only.
            $world = $db->fetchOne(<<<'SQL'
                SELECT c.history_world FROM public.core_runtime_context c
                JOIN public.core_runtime_session r USING (session_id, playthrough_id)
                JOIN public.core_runtime_session n ON n.session_id = ? AND n.active_generation = ? AND n.state = 'active'
                    AND n.playthrough_id IN (c.playthrough_id, 'unbound:' || n.runtime_variant)
                    AND n.game = 'fo4' AND n.game = r.game AND n.runtime_variant = r.runtime_variant
                    AND n.client_version = r.client_version AND n.runtime_version = r.runtime_version
                    AND jsonb_exists(n.capabilities, 'context.saved_anchor')
                WHERE c.playthrough_id = ? AND c.player_identity_id = ? AND c.history_event_id IS NOT NULL
                    AND c.history_world IS NOT NULL
                    AND EXISTS (
                        SELECT 1 FROM public.core_protocol_event p
                        JOIN public.core_request_execution e USING (session_id, generation, request_id, turn_id, event_type)
                        WHERE p.session_id = c.session_id AND p.generation = c.generation AND p.event_type = 'context'
                            AND p.canonical_event->'payload' = c.context_payload
                            AND p.canonical_event @> '{"protocol_version":2}'::jsonb
                            AND e.request_sha256 = p.event_sha256 AND e.state = 'complete' AND e.error_code IS NULL
                    )
                    AND c.session_id = CAST(? AS jsonb)#>>'{loaded_context,session_id}'
                    AND CAST(? AS jsonb)->'loaded_context' = jsonb_build_object('session_id', c.session_id,
                        'generation', c.generation, 'context_sequence', c.snapshot_sequence, 'playthrough_id', c.playthrough_id)
                SQL, [$session, $generation, $source, $player, $payload, $payload]) ?: null;
        }
        // SQL NULL permits wire ancestry. JSON null explicitly ends it on both recursive paths,
        // including later snapshots of this load. Keep the original payload for receipt comparison.
        if (!$parent && !$world && $db->fetchOne(<<<'SQL'
            SELECT 1 FROM public.core_runtime_context c
            CROSS JOIN (SELECT CAST(? AS jsonb)->'loaded_context' AS anchor) wire
            WHERE c.session_id = wire.anchor->>'session_id' AND c.generation::text = wire.anchor->>'generation'
                AND c.snapshot_sequence::text = wire.anchor->>'context_sequence'
                AND c.playthrough_id = ? AND c.history_world IS NOT NULL
            SQL, [$payload, $source])) {
            $parent = 'null';
        }
        if ($world !== $active) {
            // Refuse an upgrade while another load or memory freeze still owns the previous world.
            if (!$db->fetchOne("SELECT pg_try_advisory_xact_lock(hashtextextended('recent:save:' || ?, 0))::int", [$source])) {
                throw new \DomainException('World is busy.');
            }
            $this->switchWorld($source, $session, $generation, $player, $active, $world);
        }
        return [$parent, $world];
    }

    /** Legacy bookmarks still switch only the parent. */
    private function selectedHistory(string $session, int $generation, string $source, int $player, string $payload, string $stamp): array {
        $db = $this->connection();
        $row = $db->fetchAssociative(<<<'SQL'
            SELECT t.state_copy::text AS copy, t.archive_id, t.state_digest
            FROM public.core_timeline_archive t
            JOIN public.core_runtime_session r ON r.session_id = ?
                AND r.playthrough_id IN (t.source_scope, 'unbound:' || r.runtime_variant)
            JOIN public.core_actor_identity a ON a.id = ? AND a.playthrough_id = t.source_scope AND a.game = 'fo4'
            WHERE t.selected_save = ? AND t.source_scope = ? AND r.game = 'fo4' AND r.active_generation = ?
                AND r.state = 'active' AND jsonb_exists(r.capabilities, 'context.saved_anchor')
                AND t.state_copy->'save' = CAST(? AS jsonb)->'loaded_context'
                AND t.state_copy->'identity' = jsonb_build_array(a.id, a.full_form_id, a.origin_plugin,
                    a.first_seen_at AT TIME ZONE 'UTC', r.runtime_variant, r.client_version, r.runtime_version)
            SQL, [$session, $player, $stamp, $source, $generation, $payload]);
        if (!$row) {
            return [null, null];
        }
        $copy = json_decode($row['copy'], true, 12, JSON_THROW_ON_ERROR);
        if ($copy['stamp'] !== $stamp || $copy['head']['session_id'] === $session
            || !hash_equals($row['state_digest'], hash('sha256', 'history:' . $row['archive_id'] . $row['copy']))
            || !$this->intact($copy)) {
            // An explicit deletion must not prevent the game from loading its original context.
            return [null, null];
        }
        return [json_encode($copy['head'], JSON_THROW_ON_ERROR), $copy['world'] ?? null];
    }

    /** Save only the reviewed mutable sets. A world never owns work queues, receipts or actor records. */
    private function worldProjection(string $source, int $player, bool $fork = false): string {
        $db = $this->connection();
        $db->executeStatement('LOCK TABLE public.core_location_place, public.core_worldspace IN SHARE MODE NOWAIT');
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_constraint WHERE confrelid = 'public.core_location_place'::regclass
            UNION ALL SELECT 1 FROM pg_attribute WHERE attrelid = 'public.core_location_place'::regclass
                AND attnum > 0 AND NOT attisdropped AND attname NOT IN ('place_id', 'playthrough_id', 'name',
                    'description', 'map_worldspace_id', 'map_x', 'map_y', 'radius', 'tags', 'created_at', 'updated_at')
            LIMIT 1
            SQL)) {
            throw new \DomainException('Map storage changed.');
        }
        // Preserve the database representation of coordinates and arbitrary JSON tags through PHP.
        $state = $db->fetchOne(<<<'SQL'
            SELECT (CAST(? AS jsonb) || jsonb_build_object('map', COALESCE(jsonb_agg(to_jsonb(m) ORDER BY m.name), '[]'::jsonb)))::text
            FROM (SELECT p.name, p.description, p.tags::text, p.map_worldspace_id, w.plugin, w.baseid,
                    p.map_x::text, p.map_y::text, p.radius::text
                FROM public.core_location_place p JOIN public.core_worldspace w ON w.worldspace_id = p.map_worldspace_id
                WHERE p.playthrough_id = ? LIMIT 10001) m
            SQL, [$this->branchProjection($source, '', $this->projection($source)), $source]);
        if (strlen($state) > 4194304) {
            throw new \DomainException('World exceeds the snapshot limit.');
        }
        $data = json_decode($state, true, 8, JSON_THROW_ON_ERROR);
        unset($data['versions'], $data['branch']);
        foreach ($data as $rows) {
            if (count($rows) > 10000) {
                throw new \DomainException('World exceeds the row limit.');
            }
        }
        $data['progress'] = $this->progressSnapshot($source, $player, $fork);
        $data['observations'] = $this->observations($source);
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 4194304) {
            throw new \DomainException('World exceeds the snapshot limit.');
        }
        return $encoded;
    }

    /** Bind parked data to the player and world even when a different bookmark selects it. */
    private function seal(string $world, string $owner, string $state): string {
        return json_encode(['state' => $state, 'digest' => hash('sha256', $world . $owner . $state)], JSON_THROW_ON_ERROR);
    }

    /** Reject damaged or recycled ownership before replacing any live data. */
    private function openWorld(string $world, string $owner, string $envelope): string {
        $data = json_decode($envelope, true, 4, JSON_THROW_ON_ERROR);
        if (!hash_equals($data['digest'], hash('sha256', $world . $owner . $data['state']))) {
            throw new \DomainException('World ownership or contents changed.');
        }
        return $data['state'];
    }

    /** Park outgoing edits and restore the destination under the same transaction as the first context.
     * The unique active row carries the original world until a natural load resumes it.
     */
    private function switchWorld(string $source, string $session, int $generation, int $player, ?string $active, ?string $world): void {
        $db = $this->connection();
        $db->executeStatement(<<<'SQL'
            LOCK TABLE public.core_timeline_archive, public.core_location_state, public.core_bgl_npc_rule,
                public.core_npc_place, public.core_location_place IN SHARE ROW EXCLUSIVE MODE NOWAIT
            SQL);
        $db->executeStatement(<<<'SQL'
            LOCK TABLE public.core_runtime_session, public.core_runtime_context, public.core_worker_job,
                public.core_request_execution, public.core_location, public.core_bgl_enrollment,
                public.core_actor_identity IN SHARE MODE NOWAIT
            SQL);
        if ($db->fetchOne('SHOW transaction_isolation') !== 'read committed') {
            throw new \DomainException('World switch needs a current snapshot.');
        }
        $previous = $db->fetchAssociative('SELECT archive_id, natural_state, world_state FROM public.core_timeline_archive
            WHERE source_scope = ? AND natural_state IS NOT NULL', [$source]);
        if (($previous['archive_id'] ?? null) !== $active || !$this->portable($source) || !$this->portablePlaces($source)
            || $db->fetchOne(<<<'SQL'
                SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = ? AND session_id <> ?
                    AND state NOT IN ('halted', 'expired')
                UNION ALL SELECT 1 FROM public.core_worker_job WHERE state IN ('pending', 'running')
                UNION ALL SELECT 1 FROM public.core_request_execution WHERE state IN ('claimed', 'streaming')
                    AND (session_id <> ? OR generation <> ? OR event_type <> 'context')
                LIMIT 1
                SQL, [$source, $session, $session, $generation])) {
            throw new \DomainException('World is busy or incompatible.');
        }
        $actor = $db->fetchAssociative("SELECT id, full_form_id, origin_plugin, first_seen_at AT TIME ZONE 'UTC' AS first_seen
            FROM public.core_actor_identity WHERE playthrough_id = ? AND id = ? AND game = 'fo4'", [$source, $player]);
        if (!$actor) {
            throw new \DomainException('Missing world owner.');
        }
        $owner = hash('sha256', json_encode([$source, $actor['id'], $actor['full_form_id'],
            $actor['origin_plugin'], $actor['first_seen']], JSON_THROW_ON_ERROR));
        $live = $this->worldProjection($source, $player);
        $natural = $active ? $this->openWorld('natural', $owner, $previous['natural_state']) : $live;
        $current = json_decode($live, true, 8, JSON_THROW_ON_ERROR);
        $original = json_decode($natural, true, 8, JSON_THROW_ON_ERROR);
        $outgoing = $current;
        // Earlier worlds shared these observations with natural. Keep that contract without
        // attributing the shared rows to a specific historical branch during an upgrade.
        if ($active && !isset(json_decode($this->openWorld($active, $owner, $previous['world_state']),
            true, 8, JSON_THROW_ON_ERROR)['observations'])) {
            $original['observations'] = $current['observations'];
            unset($outgoing['observations']);
            $natural = json_encode($original, JSON_THROW_ON_ERROR);
            if (strlen($natural) > 4194304) {
                throw new \DomainException('Original world exceeds the snapshot limit.');
            }
        }
        $target = $natural;
        if ($world) {
            $parked = $db->fetchOne('SELECT world_state FROM public.core_timeline_archive
                WHERE archive_id = ? AND source_scope = ?', [$world, $source]);
            if (!$parked) {
                throw new \DomainException('Missing saved world.');
            }
            $target = $this->openWorld($world, $owner, $parked);
        }
        if ($active && $db->executeStatement('UPDATE public.core_timeline_archive
            SET world_state = CAST(? AS jsonb), natural_state = NULL WHERE archive_id = ?',
            [$this->seal($active, $owner, json_encode($outgoing, JSON_THROW_ON_ERROR)), $active]) !== 1) {
            throw new \RuntimeException('Could not park outgoing world.');
        }
        if ($world && $db->executeStatement('UPDATE public.core_timeline_archive
            SET natural_state = CAST(? AS jsonb) WHERE archive_id = ?',
            [$this->seal('natural', $owner, $natural), $world]) !== 1) {
            throw new \RuntimeException('Could not preserve original world.');
        }
        $destination = json_decode($target, true, 8, JSON_THROW_ON_ERROR);
        $destination['observations'] ??= $original['observations'];
        $this->restoreObservations($source, $current['observations'], $destination['observations']);
        $target = json_encode($destination, JSON_THROW_ON_ERROR);
        $this->restoreProgress($source, $current['progress'],
            $destination['progress'] ?? []);
        $this->replace($source, $target);
        $this->replacePlaces($source, $target);
        $db->executeStatement('DELETE FROM public.core_location_place WHERE playthrough_id = ?', [$source]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.core_location_place (playthrough_id, name, description, tags, map_worldspace_id, map_x, map_y, radius)
            SELECT ?, m.name, m.description, m.tags::jsonb, m.map_worldspace_id, m.map_x, m.map_y, m.radius
            FROM jsonb_to_recordset(CAST(? AS jsonb)->'map') AS m(name text, description text, tags text,
                map_worldspace_id integer, plugin text, baseid integer, map_x float8, map_y float8, radius float8)
            JOIN public.core_worldspace w ON w.worldspace_id = m.map_worldspace_id AND w.plugin = m.plugin AND w.baseid = m.baseid
            SQL, [$source, $target]);
        if ($target !== $this->worldProjection($source, $player) || !$this->portable($source) || !$this->portablePlaces($source)) {
            throw new \RuntimeException('World restore verification failed.');
        }
    }

    /** Fingerprint retained events through the frozen context only. No receipt or work row is recreated. */
    private function evidence(array $head): ?array {
        // Serialize both timestamptz fields in UTC regardless of the connection's time zone.
        $row = $this->connection()->fetchAssociative(<<<'SQL'
            WITH RECURSIVE path AS (
                SELECT c.session_id, c.generation, c.snapshot_sequence, c.playthrough_id, c.player_identity_id,
                    c.history_event_id, c.received_at, r.runtime_variant, 1 AS depth,
                    COALESCE(c.history_parent, c.context_payload->'loaded_context') AS parent,
                    encode(sha256(convert_to(c.context_payload::text, 'UTF8')), 'hex') AS payload
                FROM public.core_runtime_context c JOIN public.core_runtime_session r USING (session_id, playthrough_id)
                WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ? AND c.playthrough_id = ?
                    AND c.history_event_id IS NOT NULL AND r.game = 'fo4'
                UNION ALL
                SELECT c.session_id, c.generation, c.snapshot_sequence, c.playthrough_id, c.player_identity_id,
                    c.history_event_id, c.received_at, r.runtime_variant, p.depth + 1,
                    COALESCE(c.history_parent, c.context_payload->'loaded_context'),
                    encode(sha256(convert_to(c.context_payload::text, 'UTF8')), 'hex')
                FROM path p JOIN public.core_runtime_context c ON c.session_id = p.parent->>'session_id'
                    AND c.playthrough_id = p.playthrough_id AND c.playthrough_id = p.parent->>'playthrough_id'
                    AND c.generation::text = p.parent->>'generation' AND c.snapshot_sequence::text = p.parent->>'context_sequence'
                    AND c.player_identity_id = p.player_identity_id AND c.history_event_id IS NOT NULL
                JOIN public.core_runtime_session r ON r.session_id = c.session_id AND r.playthrough_id = c.playthrough_id
                    AND r.runtime_variant = p.runtime_variant AND r.game = 'fo4'
                WHERE p.depth < 63
            ), events AS (
                SELECT h.id, encode(sha256(convert_to((to_jsonb(h) ||
                    jsonb_build_object('recorded_at', h.recorded_at AT TIME ZONE 'UTC'))::text, 'UTF8')), 'hex') AS fingerprint
                FROM path p JOIN public.core_history_event h USING (session_id, generation, playthrough_id)
                WHERE h.id <= p.history_event_id LIMIT 10001
            )
            SELECT count(*) AS total, encode(sha256(convert_to(string_agg(fingerprint, '' ORDER BY id), 'UTF8')), 'hex') AS digest,
                (SELECT encode(sha256(convert_to(jsonb_agg(to_jsonb(p) ||
                    jsonb_build_object('received_at', p.received_at AT TIME ZONE 'UTC') ORDER BY depth)::text, 'UTF8')), 'hex')
                    FROM path p) AS lineage
            FROM events HAVING count(*) <= 10000 AND EXISTS (SELECT 1 FROM path WHERE parent IS NULL)
            SQL, [$head['session_id'], $head['generation'], $head['context_sequence'], $head['playthrough_id']]);
        return $row ?: null;
    }

    /** Recheck both the selected history and the unmodified save anchor. */
    private function intact(array $copy): bool {
        $head = $copy['head'];
        // Natural undo has no separate load endpoint. It clears the selection on restore.
        if ($head != $copy['save'] && $this->anchorProof($head['playthrough_id'], $head['session_id'],
            $head['generation'], false) !== $copy['anchor']) {
            return false;
        }
        $evidence = $this->evidence($head);
        return $evidence !== null && $evidence == $copy['evidence'] && $this->evidence($copy['save']) == $copy['origin'];
    }

    /** A restore switches the next matching load. Undo retains the previous selection, including the original save. */
    public function history(string $source, ?string $archive, string $label, ?array $review): ?array {
        return $this->inTransaction(function () use ($source, $archive, $label, $review): ?array {
            $db = $this->connection();
            $binding = $this->lockOwner($source);
            if (!$binding || !preg_match('/:save:([a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12})$/D',
                $binding['session'], $match) || !($anchor = $this->branchAnchor($source, $binding))) {
                return null;
            }
            $db->executeStatement('LOCK TABLE public.core_history_event IN SHARE MODE NOWAIT');
            $db->executeStatement('LOCK TABLE public.core_timeline_archive IN SHARE ROW EXCLUSIVE MODE NOWAIT');
            $stamp = $match[1];
            $info = $db->fetchAssociative(<<<'SQL'
                SELECT (c.context_payload->'loaded_context')::text AS save, jsonb_build_array(a.id, a.full_form_id,
                    a.origin_plugin, a.first_seen_at AT TIME ZONE 'UTC', r.runtime_variant, r.client_version, r.runtime_version)::text AS identity
                FROM public.core_runtime_context c JOIN public.core_runtime_session r USING (session_id)
                JOIN public.core_actor_identity a ON a.id = c.player_identity_id
                WHERE c.session_id = ? AND c.generation = ? ORDER BY c.snapshot_sequence LIMIT 1
                SQL, [$binding['session'], $binding['generation']]);
            $save = json_decode($info['save'], true, 8, JSON_THROW_ON_ERROR);
            $head = ['playthrough_id' => $source, 'session_id' => $binding['session'],
                'generation' => (int)$binding['generation'], 'context_sequence' => (int)$binding['sequence']];
            $base = ['stamp' => $stamp, 'anchor' => $anchor, 'save' => $save,
                'identity' => json_decode($info['identity'], true, 8, JSON_THROW_ON_ERROR), 'origin' => $this->evidence($save)];
            if (!$base['origin']) {
                return null;
            }
            $previous = $db->fetchOne('SELECT archive_id FROM public.core_timeline_archive WHERE selected_save = ?', [$stamp]);
            $head = $archive === null ? $head : $save;
            $current = $base + ['head' => $head, 'evidence' => $this->evidence($head)];
            if (!$current['evidence']) {
                return null;
            }
            $target = $current;
            foreach (['current' => $archive === null ? false : $previous, 'target' => $archive] as $role => $id) {
                if (!$id) {
                    continue;
                }
                $row = $db->fetchAssociative('SELECT state_copy::text AS copy, state_digest FROM public.core_timeline_archive
                    WHERE archive_id = ? AND source_scope = ? AND state_copy IS NOT NULL AND deleted_at IS NULL', [$id, $source]);
                if (!$row || !hash_equals($row['state_digest'], hash('sha256', 'history:' . $id . $row['copy']))) {
                    return null;
                }
                $copy = json_decode($row['copy'], true, 12, JSON_THROW_ON_ERROR);
                // Older clients could carry this stamp into a replacement session with a later ACK.
                // That selection never applied to this save. Keep natural ancestry for its undo.
                if ($role === 'current' && $copy['stamp'] === $stamp && $copy['identity'] === $base['identity']
                    && $copy['save'] != $save) {
                    continue;
                }
                $intact = $this->intact($copy);
                if ($role === 'current' && $copy['stamp'] === $stamp && $copy['save'] == $save
                    && $copy['identity'] === $base['identity'] && !$intact) {
                    // This selection already falls back to the natural parent on load.
                    continue;
                }
                if (array_intersect_key($copy, $base) != $base || !$intact) {
                    return null;
                }
                if ($role === 'target') {
                    $target = $copy;
                } elseif ($archive !== null) {
                    $current = $copy;
                }
            }
            $counts = ['saveTag' => substr($stamp, 0, 8), 'events' => (int)$target['evidence']['total'],
                'oldEvents' => (int)$current['evidence']['total']];
            $player = $binding['player'];
            $seed = $archive === null ? $this->worldProjection($source, $player, true) : null;
            $destination = $recorded = $seed;
            if (isset($target['world'])) {
                $row = $db->fetchAssociative('SELECT world_state, (natural_state IS NOT NULL)::int AS active
                    FROM public.core_timeline_archive WHERE archive_id = ? AND source_scope = ?', [$target['world'], $source]);
                if (!$row || !$row['world_state']) {
                    return null;
                }
                $recorded = $this->openWorld($target['world'], $binding['owner'], $row['world_state']);
                $destination = $row['active'] ? $this->worldProjection($source, $player) : $recorded;
            }
            if ($destination !== null && !isset(json_decode($destination, true, 8, JSON_THROW_ON_ERROR)['progress'])) {
                return null;
            }
            $counts['world'] = $destination !== null;
            $counts['observations'] = $recorded !== null && isset(json_decode($recorded, true, 8, JSON_THROW_ON_ERROR)['observations']);
            $digest = hash('sha256', json_encode(['history', $counts['observations'], $destination, $binding, $previous, $archive, $label, $current, $target], JSON_THROW_ON_ERROR));
            if ($review === null) {
                return $counts + ['id' => $db->fetchOne('SELECT gen_random_uuid()'), 'digest' => $digest];
            }
            if (!hash_equals($review['digest'], $digest)) {
                return null;
            }
            $id = $review['id'];
            if ($seed !== null) {
                $current['world'] = $id;
            }
            $payload = $db->fetchOne('SELECT CAST(? AS jsonb)::text', [json_encode($current, JSON_THROW_ON_ERROR)]);
            $db->executeStatement(<<<'SQL'
                INSERT INTO public.core_timeline_archive
                    (archive_id, source_scope, snapshot_id, label, entries, state_copy, state_digest)
                VALUES (?, ?, ?, ?, '[]', CAST(? AS jsonb), ?)
                SQL, [$id, $source, $archive, $label, $payload, hash('sha256', 'history:' . $id . $payload)]);
            if ($seed !== null && $db->executeStatement('UPDATE public.core_timeline_archive SET world_state = CAST(? AS jsonb) WHERE archive_id = ?',
                    [$this->seal($id, $binding['owner'], $seed), $id]) !== 1) {
                throw new \RuntimeException('Could not save world.');
            }
            if ($archive !== null) {
                $db->executeStatement('UPDATE public.core_timeline_archive SET selected_save = NULL WHERE selected_save = ?', [$stamp]);
                if ($target['head'] != $save && $db->executeStatement(
                    'UPDATE public.core_timeline_archive SET selected_save = ? WHERE archive_id = ?', [$stamp, $archive]) !== 1) {
                    throw new \RuntimeException('History switch failed.');
                }
            }
            return $counts + ['id' => $id];
        });
    }

    /** Preserve authored names and locations, with identity evidence but no reusable row IDs. */
    private function branchProjection(string $source, string $anchor, string $state): string {
        return $this->connection()->fetchOne(<<<'SQL'
            SELECT (CAST(? AS jsonb) || jsonb_build_object('branch', CAST(? AS text),
                'places', COALESCE(jsonb_agg(to_jsonb(place) ORDER BY npc_form_id, npc_plugin, place_name), '[]'::jsonb)))::text
            FROM (SELECT n.npc_form_id, n.npc_plugin, n.npc_name, n.place_name, n.location_form_id,
                    n.location_plugin, n.location_name, n.gamets, a.id AS actor, a.first_seen_at AT TIME ZONE 'UTC' AS first_seen
                FROM public.core_npc_place n LEFT JOIN public.core_actor_identity a
                    ON a.game = 'fo4' AND a.playthrough_id = n.playthrough_id AND upper(a.full_form_id) = upper(n.npc_form_id)
                    AND lower(a.origin_plugin) = lower(n.npc_plugin)
                WHERE n.playthrough_id = ? LIMIT 10001) place
            SQL, [$state, $anchor, $source]);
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
    public function change(string $source, ?string $archive, string $label, ?array $review, bool $branch = false): ?array {
        return $this->inTransaction(function () use ($source, $archive, $label, $review, $branch): ?array {
            $db = $this->connection();
            $binding = $this->lockOwner($source);
            if (!$binding) {
                return null;
            }
            $current = $this->projection($source);
            if ($branch) {
                $anchor = $this->branchAnchor($source, $binding);
                if ($anchor === null) {
                    return null;
                }
                $current = $this->branchProjection($source, $anchor, $current);
                // Older two-set restores must reject a branch even if they are given its UUID.
                $binding['owner'] = hash('sha256', 'branch:' . $anchor . $binding['owner']);
            }
            $target = $current;
            if ($archive !== null) {
                $row = $db->fetchAssociative(<<<'SQL'
                    SELECT state_copy::text AS payload, state_digest FROM public.core_timeline_archive
                    WHERE archive_id = ? AND source_scope = ? AND state_copy IS NOT NULL AND deleted_at IS NULL FOR SHARE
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
            if ($branch) {
                if ($after['branch'] !== $anchor) {
                    return null;
                }
                $counts += ['places' => count($after['places']), 'oldPlaces' => count($before['places'])];
            }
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
                $state = $this->projection($source);
                if ($branch) {
                    $this->replacePlaces($source, $target);
                    $state = $this->branchProjection($source, $anchor, $state);
                }
                $actual = json_decode($state, true, 8, JSON_THROW_ON_ERROR);
                if ($branch && $actual['places'] !== $after['places']) {
                    throw new \RuntimeException('Remembered place ownership changed.');
                }
                if ($actual['locations'] !== $after['locations'] || $actual['rules'] !== $after['rules']) {
                    throw new \RuntimeException('State verification failed.');
                }
            }
            return $counts + ['id' => $id];
        });
    }

    /** Allocate fresh identities for restored place rows. */
    private function replacePlaces(string $source, string $target): void {
        $db = $this->connection();
        $db->executeStatement('DELETE FROM public.core_npc_place WHERE playthrough_id = ?', [$source]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.core_npc_place (playthrough_id, npc_form_id, npc_plugin, npc_name, place_name,
                location_form_id, location_plugin, location_name, gamets)
            SELECT ?, npc_form_id, npc_plugin, npc_name, place_name, location_form_id, location_plugin,
                location_name, gamets FROM jsonb_to_recordset(CAST(? AS jsonb)->'places')
                AS p(npc_form_id text, npc_plugin text, npc_name text, place_name text, location_form_id text,
                    location_plugin text, location_name text, gamets bigint)
            SQL, [$source, $target]);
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

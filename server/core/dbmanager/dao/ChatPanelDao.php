<?php

// The in-game chat panel's statements (P48): speaker names of visible history lines, which of those lines the player may
// delete and their deletion, the addressed NPC's latest mood, and the player's scene note.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes the rows behind the in-game chat panel. */
final class ChatPanelDao
{
    use UsesEntityManager;

    /** The core_config_setting scope of the latest mood per NPC name. */
    private const MOOD_SCOPE = 'npc_mood';

    /** @param list<int> $ids @return array<int, string> display name per actor identity id */
    public function speakerNames(array $ids): array
    {
        if ($ids === []) return [];
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, display_name FROM public.core_actor_identity WHERE id = ANY(CAST(:ids AS bigint[]))',
            ['ids' => self::idArray($ids)]
        );
        $names = [];
        foreach ($rows as $row) {
            if (is_string($row['display_name'] ?? null) && trim($row['display_name']) !== '') $names[(int) $row['id']] = trim($row['display_name']);
        }

        return $names;
    }

    /**
     * Sorts history events into those the player may delete now and those kept: only events of this playthrough recorded in
     * the active load (this session and generation) that no other row references. History of earlier loads belongs to saved
     * ancestry and is answered by the save rollback (HistoryRollbackDao), never by a single-line delete.
     *
     * @param list<int> $ids
     * @return array{deletable: list<int>, kept: array<int, string>, absent: list<int>} kept: reason per id
     */
    public function classify(string $sessionId, int $generation, string $playthroughId, array $ids, bool $lock = false): array
    {
        $result = ['deletable' => [], 'kept' => [], 'absent' => []];
        if ($ids === []) return $result;
        $referenced = $this->referencedSql();
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT h.id, (h.session_id = :session AND h.generation = :generation) AS current_load, ({$referenced}) AS referenced
               FROM public.core_history_event h
              WHERE h.id = ANY(CAST(:ids AS bigint[])) AND h.playthrough_id = :playthrough".($lock ? ' FOR UPDATE OF h' : ''),
            ['session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId, 'ids' => self::idArray($ids)]
        );
        $found = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $found[$id] = true;
            if (!self::truthy($row['current_load'])) $result['kept'][$id] = 'earlier_load';
            elseif (self::truthy($row['referenced'])) $result['kept'][$id] = 'referenced';
            else $result['deletable'][] = $id;
        }
        foreach ($ids as $id) {
            if (!isset($found[$id])) $result['absent'][] = $id;
        }

        return $result;
    }

    /**
     * Deletes the deletable events among $ids (as classify() decides, under a row lock) and the legacy event log rows only
     * they pointed at, in one transaction.
     *
     * @param list<int> $ids
     * @return array{deleted: list<int>, kept: array<int, string>, absent: list<int>}
     * @throws \Throwable When a statement fails; the transaction is rolled back and nothing changes.
     */
    public function deleteEvents(string $sessionId, int $generation, string $playthroughId, array $ids, ?array $context): array
    {
        $connection = $this->connection();
        $sorted = $this->inTransaction(function () use ($connection, $sessionId, $generation, $playthroughId, $ids, $context): array {
            $connection->executeStatement("SET LOCAL lock_timeout = '5s'");
            if ($ids === []) return ['deletable' => [], 'kept' => [], 'absent' => []];

            // Match the editor's session then save lock order. A name alone cannot identify the reader.
            $connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$sessionId]);
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            $this->lockReader($sessionId, $generation, $playthroughId, $context);

            // Pin both FK parents before taking the dependency snapshot. A publisher may have committed while we waited.
            $keys = ['ids' => self::idArray($ids), 'playthrough' => $playthroughId];
            $connection->fetchFirstColumn(
                'SELECT id FROM public.core_history_event WHERE id = ANY(CAST(:ids AS bigint[]))
                    AND playthrough_id = :playthrough ORDER BY id FOR UPDATE', $keys);
            $eventLog = $connection->fetchOne("SELECT to_regclass('public.core_context_event')") !== null;
            if ($eventLog) {
                $connection->fetchFirstColumn(
                    'SELECT e.rowid FROM public.core_context_event e JOIN public.core_history_event h ON h.eventlog_rowid = e.rowid
                      WHERE h.id = ANY(CAST(:ids AS bigint[])) AND h.playthrough_id = :playthrough ORDER BY e.rowid FOR UPDATE OF e', $keys);
            }
            $sorted = $this->classify($sessionId, $generation, $playthroughId, $ids, true);
            if ($sorted['deletable'] !== []) {
                $parameters = ['ids' => self::idArray($sorted['deletable'])];
                $rowids = $eventLog ? $connection->fetchFirstColumn(
                    'SELECT DISTINCT eventlog_rowid FROM public.core_history_event WHERE id = ANY(CAST(:ids AS bigint[]))', $parameters) : [];
                $connection->executeStatement('DELETE FROM public.core_history_event WHERE id = ANY(CAST(:ids AS bigint[]))', $parameters);
                if ($rowids !== []) {
                    $connection->executeStatement(
                        'DELETE FROM public.core_context_event e WHERE e.rowid = ANY(CAST(:rowids AS bigint[]))
                            AND NOT EXISTS (SELECT 1 FROM public.core_history_event h WHERE h.eventlog_rowid = e.rowid)',
                        ['rowids' => self::idArray(array_map('intval', $rowids))]
                    );
                }
            }

            return $sorted;
        });

        return ['deleted' => $sorted['deletable'], 'kept' => $sorted['kept'], 'absent' => $sorted['absent']];
    }

    private function lockReader(string $sessionId, int $generation, string $playthroughId, ?array $context): void
    {
        $connection = $this->connection();
        $actor = (int) ($context['target_identity_id'] ?? 0);
        if ($actor < 1 || !$connection->fetchOne(
            "SELECT 1 FROM public.core_runtime_session r
               JOIN public.core_runtime_context c USING (session_id, playthrough_id)
              WHERE r.session_id = ? AND r.playthrough_id = ? AND r.state = 'active'
                AND r.active_generation = ? AND c.generation = r.active_generation
                AND c.snapshot_sequence = ? AND c.target_identity_id = ? AND c.player_identity_id = ?
                AND c.context_payload->'target'->>'display_name' = ?
                AND c.history_event_id = ? AND r.runtime_variant = ?
                AND NOT EXISTS (SELECT FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                    AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
              FOR SHARE OF r, c",
            [$sessionId, $playthroughId, $generation, $context['snapshot_sequence'], $actor, $context['player_identity_id'],
                $context['target'], $context['history_event_id'], $context['runtime_variant']]
        )) throw new \DomainException('session not active');
        if (!self::truthy($connection->fetchOne("SELECT pg_try_advisory_xact_lock(hashtextextended('synth-memory:' || ?, 0))", [$actor]))) {
            throw new \RuntimeException('history reader busy');
        }
    }

    /** Spend the ticket before attempting deletion. A failed delete cannot reopen a spent confirmation. */
    public function recentDelete(array $request, \Closure $read): array
    {
        $connection = $this->connection();
        $sessionId = $request['session_id'];
        $generation = $request['generation'];
        $playthroughId = $request['playthrough_id'];
        $count = $request['count'];
        $offer = $request['offer'] ?? null;
        $refused = ['status' => 'stale'];
        if ($offer !== null) {
            // Spend once in an independent commit. The offer and claim may both be locked.
            $key = [$sessionId, hash('sha256', $offer)];
            try {
                $claimed = $this->inTransaction(static function () use ($connection, $key) {
                    $connection->executeStatement("SET LOCAL lock_timeout = '1s'");
                    // Serialize only with offer rotation. Session contention must not prevent spending.
                    $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtext('recent:spend'), hashtext(?))", [$key[0]]);
                    return $connection->fetchOne(
                        "INSERT INTO public.core_config_setting (scope, config_key, config_value, updated_at)
                         SELECT 'recent_history_spent', config_key, config_value, clock_timestamp() AT TIME ZONE 'UTC'
                           FROM public.core_config_setting WHERE scope = 'recent_history_claim'
                            AND config_key = ? AND config_value = ?
                         ON CONFLICT (scope, config_key) DO NOTHING RETURNING 1", $key);
                });
            } catch (\Throwable) {
                // One independent revocation attempt only. Never resume deletion on this path.
                try {
                    $revoked = $this->inTransaction(static function () use ($connection, $key) {
                        $connection->executeStatement("SET LOCAL lock_timeout = '1s'");
                        return $connection->fetchOne(
                            "DELETE FROM public.core_config_setting WHERE scope = 'recent_history_offer'
                                AND config_key = ? AND split_part(config_value, ':', 1) = ? RETURNING 1", $key);
                    });
                    if ($revoked) return ['status' => 'confirmation_consumed'];
                } catch (\Throwable) {
                    // Neither independent commit was acknowledged.
                }
                return ['status' => 'claim_uncertain'];
            }
            if (!$claimed) return $refused;
        }

        $work = function () use ($connection, $sessionId, $generation, $playthroughId, $count,
            $offer, $read, $request, $refused): array {
            $connection->executeStatement("SET LOCAL lock_timeout = '2s'");
            $connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$sessionId]);
            $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthroughId]);
            if ($offer !== null) {
                // A new offer may have superseded this claim while we waited for the session.
                $ticket = $connection->fetchAssociative(
                    "DELETE FROM public.core_config_setting WHERE scope = 'recent_history_offer' AND config_key = ?
                        AND split_part(config_value, ':', 1) = ?
                        AND updated_at BETWEEN (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '2 minutes'
                                           AND (clock_timestamp() AT TIME ZONE 'UTC')
                     RETURNING split_part(config_value, ':', 2) AS digest, updated_at AS issued",
                    [$sessionId, hash('sha256', $offer)]);
                if (!$ticket) return $refused;
                if (!$connection->fetchOne(
                    "DELETE FROM public.core_config_setting WHERE scope = 'recent_history_claim'
                        AND config_key = ? AND config_value = ? RETURNING 1", [$sessionId, hash('sha256', $offer)])) {
                    throw new \RuntimeException('Claim was not removed');
                }
            }
            self::lockRecentWriters($connection, $playthroughId, $sessionId);

            // Require the completed native scene receipt and its exact placed target on both actions.
            $owner = $connection->fetchAssociative(
                "SELECT r.xmin AS owner_version, p.xmin AS receipt_version, e.xmin AS execution_version FROM public.core_runtime_session r
                   JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                    AND c.playthrough_id = r.playthrough_id
                   JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                    AND p.request_id = ? AND p.event_type = 'context' AND p.canonical_event->>'protocol_version' = '2'
                    AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
                    AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
                    AND p.canonical_event->>'generation' = p.generation::text AND p.canonical_event->>'turn_id' = p.turn_id
                    AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
                    AND c.history_event_id IS NOT NULL
                    AND p.canonical_event->'payload' = c.context_payload
                   JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
                    AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
                    AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
                   JOIN public.core_actor_identity pc ON pc.id = c.player_identity_id AND pc.playthrough_id = r.playthrough_id
                    AND upper(c.context_payload#>>'{player,form_id}') = upper(pc.full_form_id)
                    AND lower(c.context_payload#>>'{player,origin_plugin}') = lower(pc.origin_plugin)
                   JOIN public.core_actor_identity a ON a.id = c.target_identity_id AND a.playthrough_id = r.playthrough_id
                    AND upper(a.full_form_id) = upper(?) AND lower(a.origin_plugin) = lower(?)
                    AND upper(c.context_payload#>>'{target,form_id}') = upper(a.full_form_id)
                    AND lower(c.context_payload#>>'{target,origin_plugin}') = lower(a.origin_plugin)
                    AND c.context_payload#>>'{target,playthrough_id}' = r.playthrough_id
                    AND COALESCE(c.context_payload#>>'{target,reference_kind}', 'placed') = 'placed'
                    AND NOT jsonb_exists(c.context_payload->'target', 'runtime_actor_id')
                  WHERE c.snapshot_sequence = ? AND r.active_turn_id IS NULL
                    AND r.session_id = ? AND r.active_generation = ? AND r.playthrough_id = ? AND r.state = 'active'
                    AND r.game = 'fo4' AND r.runtime_variant = 'flat'
                    AND r.capabilities @> '[\"menu.profile_scene.v1\",\"control.menu\"]'::jsonb
                    AND r.playthrough_id <> 'unknown' AND r.playthrough_id NOT LIKE 'unbound:%'
                    AND c.context_payload->>'playthrough_id' = r.playthrough_id
                    AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
                    AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                        AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
                  LIMIT 1 FOR SHARE OF r, c, p, e, a, pc",
                [$request['context_request_id'], $request['form_id'], $request['origin_plugin'], $request['context_sequence'],
                    $sessionId, $generation, $playthroughId]
            );
            if (!$owner) throw new \DomainException('session not active');

            [$active, $context, $lines] = $read();
            if ($active !== $generation || !$context || !$lines) return $refused;
            $this->lockReader($sessionId, $generation, $playthroughId, $context);
            $ids = array_column($lines, 'id');
            if (in_array('other', array_column($lines, 'role'), true)
                || count(array_unique($ids)) !== count($lines) || in_array(false, array_column($lines, 'deletable'), true)) {
                return ['status' => 'protected'];
            }

            // Ordinary unscoped publications only. An extra hearer list, witness proof, a private marker or a
            // mismatched log row must never be treated as a plain conversation line. Do not follow dependencies.
            $rows = $connection->fetchAllAssociative(
                "SELECT h.id, e.rowid, h.xmin AS history_version, e.xmin AS log_version,
                        ingress.xmin AS input_version, execution.xmin AS execution_version,
                        reader.xmin AS snapshot_version, origin.xmin AS origin_version,
                        encode(sha256(convert_to(h.event_payload::text, 'UTF8')), 'hex') AS content
                   FROM public.core_history_event h JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid
                   JOIN public.core_runtime_context reader USING (session_id, generation, playthrough_id)
                   JOIN public.core_runtime_context origin USING (session_id, generation, playthrough_id)
                   JOIN public.core_runtime_session runtime ON runtime.session_id = h.session_id AND runtime.active_turn_id IS NULL
                   JOIN public.core_protocol_event ingress ON ingress.session_id = h.session_id AND ingress.generation = h.generation
                    AND ingress.request_id = h.request_id AND ingress.event_type IN ('input_text', 'input_audio')
                    AND ingress.canonical_event->>'protocol_version' = '2' AND ingress.canonical_event->>'runtime_variant' = runtime.runtime_variant
                    AND ingress.canonical_event->>'generation' = h.generation::text AND ingress.canonical_event->>'session_id' = h.session_id
                    AND ingress.canonical_event->>'request_id' = h.request_id AND ingress.canonical_event->>'turn_id' = ingress.turn_id
                    AND ingress.canonical_event->>'type' = ingress.event_type AND ingress.canonical_event->>'context_sequence' = h.context_sequence::text
                    AND jsonb_typeof(ingress.canonical_event->'payload') = 'object'
                    AND (NOT jsonb_exists(ingress.canonical_event->'payload', 'control')
                        OR ingress.canonical_event#>>'{payload,control,mode}' = 'STANDARD')
                   JOIN public.core_request_execution execution ON execution.session_id = ingress.session_id
                    AND execution.generation = ingress.generation AND execution.request_id = ingress.request_id
                    AND execution.turn_id = ingress.turn_id AND execution.event_type = ingress.event_type
                    AND execution.request_sha256 = ingress.event_sha256 AND execution.state = 'complete'
                   JOIN public.core_actor_identity target ON target.id = reader.target_identity_id AND target.playthrough_id = h.playthrough_id
                   JOIN public.core_actor_identity player ON player.id = reader.player_identity_id AND player.playthrough_id = h.playthrough_id
                  WHERE reader.snapshot_sequence = ? AND origin.snapshot_sequence = h.context_sequence
                    AND origin.target_identity_id = target.id AND player.id <> target.id AND origin.player_identity_id = player.id
                    AND h.id = ANY(CAST(? AS bigint[])) AND h.session_id = ? AND h.generation = ? AND h.playthrough_id = ?
                    AND e.synth_session_id = h.session_id AND e.synth_generation = h.generation
                    AND e.synth_context_sequence = h.context_sequence AND e.synth_request_id = h.request_id
                    AND h.scene_context_sequence IS NULL AND h.event_payload = to_jsonb(e)
                    AND ((e.type = 'inputtext' AND e.delivery_state = 'received')
                        OR (e.type = 'chat' AND e.delivery_state IN ('spoken', 'presented')))
                  ORDER BY h.id FOR UPDATE OF h, e FOR SHARE OF reader, origin, target, player, ingress, execution",
                [$context['snapshot_sequence'], self::idArray($ids), $sessionId, $generation, $playthroughId]);
            if (array_map('intval', array_column($rows, 'id')) !== $ids || $connection->fetchOne(
                "SELECT 1 FROM public.core_runtime_context WHERE playthrough_id = ?
                    AND context_payload#>>'{loaded_context,session_id}' = ?
                    AND context_payload#>>'{loaded_context,generation}' = ? LIMIT 1",
                [$playthroughId, $sessionId, (string) $generation])) return ['status' => 'protected'];

            // A dependency may have committed while the parent locks were being acquired.
            $safe = $this->classify($sessionId, $generation, $playthroughId, $ids, true);
            if (count($safe['deletable']) !== count($ids)) return ['status' => 'protected'];
            $digest = hash('sha256', json_encode([$playthroughId, $sessionId, $generation, $context, $count,
                $request['offer_request_id'] ?? $request['request_id'], $request['context_request_id'],
                $request['form_id'], $request['origin_plugin'], $owner, $lines, $rows], JSON_THROW_ON_ERROR));
            if ($offer === null) {
                $token = bin2hex(random_bytes(32));
                $connection->executeStatement(
                    "INSERT INTO public.core_config_setting (scope, config_key, config_value, updated_at)
                     VALUES ('recent_history_offer', ?, ?, clock_timestamp() AT TIME ZONE 'UTC'),
                            ('recent_history_claim', ?, ?, clock_timestamp() AT TIME ZONE 'UTC')
                     ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = EXCLUDED.updated_at",
                    [$sessionId, hash('sha256', $token).':'.$digest, $sessionId, hash('sha256', $token)]);
                // Rotate the spend marker only after both ticket rows are writable. A blocked
                // replacement must leave the previous confirmation free to spend independently.
                $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtext('recent:spend'), hashtext(?))", [$sessionId]);
                $connection->executeStatement(
                    "DELETE FROM public.core_config_setting WHERE scope = 'recent_history_spent' AND config_key = ?",
                    [$sessionId]);
                return ['status' => 'offered', 'offer' => $token, 'found' => count($ids)];
            }
            if (!hash_equals((string) $ticket['digest'], $digest)) return $refused;
            EventRemovalDao::archiveGame($connection, $ids, $request['context_sequence'], $request['context_request_id']);
            $deleted = $connection->executeStatement(
                'DELETE FROM public.core_history_event WHERE id = ANY(CAST(? AS bigint[]))', [self::idArray($ids)]);
            $logs = $connection->executeStatement(
                'DELETE FROM public.core_context_event WHERE rowid = ANY(CAST(? AS bigint[]))',
                [self::idArray(array_column($rows, 'rowid'))]);
            if ((int) $deleted !== count($ids) || (int) $logs !== count($ids)) {
                throw new \RuntimeException('recent history deletion incomplete');
            }
            // A row wait or slow DELETE must not extend the preview lifetime.
            if (!$connection->fetchOne(
                "SELECT 1 WHERE CAST(? AS timestamp) > (clock_timestamp() AT TIME ZONE 'UTC') - INTERVAL '2 minutes'",
                [$ticket['issued']])) {
                throw new \DomainException('Confirmation expired');
            }
            return ['status' => 'deleted', 'deleted' => count($ids)];
        };

        try {
            return $this->inTransaction($work);
        } catch (\DomainException $error) {
            throw $error;
        } catch (\Throwable $error) {
            if ($offer === null) throw $error;
            return ['status' => 'confirmation_consumed'];
        }
    }

    /** Offers, confirmations and Events undo hold the session and rollback locks before entering here. */
    public static function lockRecentWriters(\Doctrine\DBAL\Connection $connection, string $playthroughId, string $sessionId): void
    {
        // Fence phantoms before taking a fresh READ COMMITTED snapshot. Writers share these keys.
        $connection->executeStatement('LOCK TABLE public.core_history_event, public.core_runtime_context, public.core_runtime_session IN ROW EXCLUSIVE MODE');
        if ((int) $connection->fetchOne(
            "SELECT count(*) FROM pg_trigger WHERE tgname = 'synth_recent_history_writer'
               AND tgrelid IN ('public.core_history_event'::regclass, 'public.core_runtime_context'::regclass, 'public.core_runtime_session'::regclass)
               AND tgtype = 31 AND tgqual IS NULL AND tgattr = ''::int2vector
               AND tgenabled IN ('O', 'A') AND tgfoid = 'public.synth_recent_history_writer()'::regprocedure
               AND current_setting('transaction_isolation') = 'read committed'
               AND current_setting('session_replication_role') = 'origin'") !== 3) {
            throw new \RuntimeException('Recent history writer guard unavailable');
        }
        $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('recent:save:' || ?, 0))", [$playthroughId]);
        $connection->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('recent:session:' || ?, 0))", [$sessionId]);

        // Init is claimed with the session upsert. Pin the parents before reading init receipts
        // to exclude concurrent FK inserts. Refuse a busy row instead of waiting on a writer
        // that may itself be waiting for the save guard.
        $connection->fetchFirstColumn(
            'SELECT session_id FROM public.core_runtime_session WHERE playthrough_id = ? ORDER BY session_id FOR UPDATE NOWAIT',
            [$playthroughId]);
        if (!$connection->fetchOne(self::RECENT_OWNER.' FOR SHARE OF p, e',
            ['save_id' => $playthroughId, 'owner_id' => $sessionId])) {
            throw new \DomainException('session not active');
        }
    }

    // Init IDs order loads across sessions. Include retired loads and prior bindings in the
    // ranking so a halt or rebind cannot promote an older reader. Never rank by last activity.
    // The archive list uses the same predicate. Mutations also lock the winning receipt.
    public const RECENT_OWNER = <<<'SQL'
        WITH bound AS (
            SELECT session_id, active_generation AS generation FROM public.core_runtime_session WHERE playthrough_id = :save_id
            UNION
            SELECT session_id, generation FROM public.core_runtime_context WHERE playthrough_id = :save_id
        ), loads AS (
            SELECT b.session_id, b.generation, max(p.id) AS init_id, count(p.id) AS receipts
              FROM bound b LEFT JOIN public.core_protocol_event p
                ON p.session_id = b.session_id AND p.generation = b.generation AND p.event_type = 'init'
             GROUP BY b.session_id, b.generation
        )
        SELECT 1 FROM loads l
          JOIN public.core_runtime_session r ON r.session_id = l.session_id AND r.active_generation = l.generation
          JOIN public.core_protocol_event p ON p.id = l.init_id
          JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
           AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'init'
           AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
         WHERE l.session_id = :owner_id AND r.playthrough_id = :save_id AND r.state = 'active' AND r.game = 'fo4'
           AND l.init_id = (SELECT max(init_id) FROM loads)
           AND NOT EXISTS (SELECT FROM loads WHERE receipts <> 1)
           AND p.canonical_event->>'protocol_version' = '2' AND p.canonical_event->>'type' = 'init'
           AND p.canonical_event->>'session_id' = r.session_id AND p.canonical_event->>'runtime_variant' = r.runtime_variant
           AND p.canonical_event->>'generation' = r.active_generation::text
           AND p.canonical_event->>'request_id' = p.request_id AND p.canonical_event->>'turn_id' = p.turn_id
        SQL;

    /** Stores the latest mood of the NPC named $name, bound to the load it was spoken in. */
    public function recordMood(string $sessionId, int $generation, string $name, string $mood): void
    {
        $value = json_encode(['session_id' => $sessionId, 'generation' => $generation, 'mood' => $mood], JSON_THROW_ON_ERROR);
        $this->connection()->executeStatement(
            'INSERT INTO public.core_config_setting (scope, config_key, config_value) VALUES (?, ?, ?)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = CURRENT_TIMESTAMP',
            [self::MOOD_SCOPE, self::moodKey($name), $value]
        );
    }

    /** The NPC's latest mood in this load, or null when it has not spoken in it. */
    public function mood(string $sessionId, int $generation, string $name): ?string
    {
        $value = $this->connection()->fetchOne(
            'SELECT config_value FROM public.core_config_setting WHERE scope = ? AND config_key = ?',
            [self::MOOD_SCOPE, self::moodKey($name)]
        );
        $stored = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($stored) || ($stored['session_id'] ?? null) !== $sessionId || ($stored['generation'] ?? null) !== $generation) return null;

        return is_string($stored['mood'] ?? null) ? $stored['mood'] : null;
    }

    /**
     * Hold the session binding through the panel operation. A new generation must publish its own context first,
     * since init can leave the previous generation's playthrough id on the session.
     * @return array{text: string, expires_at: int}|null
     */
    public function playerNote(string $sessionId, int $generation, string $playthroughId, string $contextRequestId,
        int $now, bool $replace, ?string $text, int $ttl): ?array
    {
        $connection = $this->connection();
        return $this->inTransaction(static function () use ($connection, $sessionId, $generation, $playthroughId,
            $contextRequestId, $now, $replace, $text, $ttl): ?array {
            // Order the binding check with claim, cancel and supersession on this same session.
            $connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$sessionId]);
            $active = $connection->fetchOne(
                "SELECT 1 FROM public.core_runtime_session r
                   JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                    AND c.playthrough_id = r.playthrough_id
                   JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
                    AND p.request_id = ? AND p.event_type = 'context' AND p.canonical_event->>'protocol_version' = '2'
                    AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
                    AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
                    AND p.canonical_event->>'generation' = p.generation::text AND p.canonical_event->>'turn_id' = p.turn_id
                    AND c.context_payload->>'snapshot_sequence' = c.snapshot_sequence::text
                    AND c.history_event_id IS NOT NULL
                    AND p.canonical_event->'payload' = c.context_payload
                   JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
                    AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
                    AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
                  WHERE r.session_id = ? AND r.active_generation = ? AND r.playthrough_id = ? AND r.state = 'active'
                    AND r.game = 'fo4' AND r.runtime_variant = 'flat'
                    AND r.capabilities @> '[\"menu.profile_scene.v1\"]'::jsonb
                    AND r.playthrough_id <> 'unknown' AND r.playthrough_id NOT LIKE 'unbound:%'
                    AND c.context_payload->>'playthrough_id' = r.playthrough_id
                    AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
                    AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                        AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
                  LIMIT 1 FOR SHARE OF r, c, p, e",
                [$contextRequestId, $sessionId, $generation, $playthroughId]
            );
            if ($active === false) throw new \DomainException('session not active');

            if ($replace) {
                // Serialize clear and save across sessions even when there is no note row to lock yet.
                $connection->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['player_scene_note', $playthroughId]);
                if ($text === null) {
                    $connection->executeStatement('DELETE FROM public.core_player_scene_note WHERE playthrough_id = ?', [$playthroughId]);
                    return null;
                }
                $connection->executeStatement(
                    'INSERT INTO public.core_player_scene_note (playthrough_id, data, localts, expires_at) VALUES (?, ?, ?, ?)
                     ON CONFLICT (playthrough_id) DO UPDATE SET data = EXCLUDED.data, localts = EXCLUDED.localts, expires_at = EXCLUDED.expires_at',
                    [$playthroughId, $text, $now, $now + $ttl]
                );
            }
            $row = $connection->fetchAssociative(
                'SELECT data, expires_at FROM public.core_player_scene_note WHERE playthrough_id = ? AND expires_at > ?',
                [$playthroughId, $now]
            );

            return $row === false ? null : ['text' => $row['data'], 'expires_at' => (int) $row['expires_at']];
        });
    }

    /** Global director notes and only the player note owned by this exact active capture, oldest first. @return list<string> */
    public function liveSceneNotes(int $now, string $sessionId, int $generation, int $sequence, bool $includeGlobal = true): array
    {
        return $this->connection()->fetchFirstColumn(
            "SELECT data FROM (
                SELECT data, localts, rowid FROM public.core_director_note
                 WHERE ? = 1 AND type = 'scenenote' AND localts + ttl > ?
                UNION ALL
                SELECT n.data, n.localts, NULL FROM public.core_player_scene_note n
                  JOIN public.core_runtime_context c ON c.playthrough_id = n.playthrough_id
                  JOIN public.core_runtime_session r ON r.session_id = c.session_id AND r.active_generation = c.generation
                   AND r.playthrough_id = c.playthrough_id AND r.state = 'active'
                 WHERE c.session_id = ? AND c.generation = ? AND c.snapshot_sequence = ?
                   AND c.context_payload->>'playthrough_id' = n.playthrough_id
                   AND c.context_payload#>>'{player,playthrough_id}' = n.playthrough_id
                   AND n.playthrough_id <> 'unknown' AND n.playthrough_id NOT LIKE 'unbound:%'
                   AND c.history_event_id IS NOT NULL
                   AND n.expires_at > ?
             ) live ORDER BY localts, rowid",
            [(int)$includeGlobal, $now, $sessionId, $generation, $sequence, $now]
        );
    }

    // True when another row references h (or the event log row only h points at), so deleting h would break that row.
    // Built from the catalog's foreign keys; names are checked before use in SQL.
    private function referencedSql(): string
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT child.relname AS child, parent.relname AS parent,
                    (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(f.conkey) WITH ORDINALITY k(attnum, ord)
                       JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = k.attnum) AS child_columns,
                    (SELECT string_agg(a.attname, ',' ORDER BY k.ord) FROM unnest(f.confkey) WITH ORDINALITY k(attnum, ord)
                       JOIN pg_attribute a ON a.attrelid = f.confrelid AND a.attnum = k.attnum) AS parent_columns
               FROM pg_constraint f
               JOIN pg_class child ON child.oid = f.conrelid
               JOIN pg_class parent ON parent.oid = f.confrelid
               JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
              WHERE f.contype = 'f' AND parent.relname IN ('core_history_event', 'core_context_event')"
        );
        $checks = [];
        foreach ($rows as $row) {
            $child = (string) $row['child'];
            $parent = (string) $row['parent'];
            // The history event's own link to its event log row is what the delete follows, not a reference to it.
            if ($child === 'core_history_event' && $parent === 'core_context_event') continue;
            $childColumns = explode(',', (string) $row['child_columns']);
            $parentColumns = explode(',', (string) $row['parent_columns']);
            $names = [$child, ...$childColumns, ...$parentColumns];
            if (count($childColumns) !== count($parentColumns)
                || array_filter($names, static fn (string $name): bool => preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $name) !== 1) !== []) {
                throw new \RuntimeException('chat history delete found an unexpected foreign key name');
            }
            $pairs = [];
            foreach ($childColumns as $index => $column) {
                $pairs[] = 'c.'.$column.' = '.($parent === 'core_history_event' ? 'h.' : 'e.').$parentColumns[$index];
            }
            $match = implode(' AND ', $pairs);
            $checks[] = $parent === 'core_history_event'
                ? "EXISTS (SELECT 1 FROM public.{$child} c WHERE {$match})"
                : "EXISTS (SELECT 1 FROM public.core_context_event e JOIN public.{$child} c ON {$match} WHERE e.rowid = h.eventlog_rowid)";
        }

        return $checks === [] ? 'false' : implode(' OR ', $checks);
    }

    private static function moodKey(string $name): string
    {
        return mb_substr(mb_strtolower(trim($name)), 0, 128);
    }

    /** @param list<int> $ids */
    private static function idArray(array $ids): string
    {
        return '{'.implode(',', array_map('intval', $ids)).'}';
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}

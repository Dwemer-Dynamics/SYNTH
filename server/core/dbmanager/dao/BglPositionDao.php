<?php

// Reads and writes core_bgl_position, the raw position samples of Background Life NPCs (managers/BglManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Position samples per NPC and playthrough, newest last, a bounded number each. */
final class BglPositionDao
{
    use UsesEntityManager;

    private const FORMS = ['cell', 'worldspace', 'location'];

    /** A saved event supplies only the cutoff anchor. Return the original inventories and admitted receipt for verification. */
    public function merchantReceipts(string $session, string $playthrough, string $form, array $pin): array
    {
        return $this->connection()->fetchAllAssociative(NativeHistorySql::merchantScopes().<<<'SQL'
            SELECT i.arguments, t.result, c.context_payload
            FROM scopes s
            JOIN public.core_action_intent i ON i.session_id=s.session_id AND i.generation=s.generation
                AND i.actor_identity_id=s.reader_identity_id AND i.target_identity_id=s.reader_player_id
                AND i.action_name='Barter' AND i.capability='action.barter' AND i.state='complete'
            JOIN public.core_action_result t ON t.action_id=i.action_id AND t.idempotency_key=i.idempotency_key
                AND t.status='succeeded' AND t.result->>'status'='succeeded'
                AND t.result->>'schema'='synth.action.transfer-result.v2'
                AND t.result->>'action_id'=i.action_id AND t.result->>'idempotency_key'=i.idempotency_key
            JOIN public.core_protocol_event o ON o.session_id=i.session_id AND o.request_id=i.request_id
                AND o.generation=i.generation AND o.turn_id=i.turn_id AND o.event_type IN ('input_text','input_audio')
                AND o.canonical_event->>'protocol_version'='2' AND o.canonical_event->>'runtime_variant'='flat'
            JOIN public.core_request_execution oe ON oe.session_id=o.session_id AND oe.request_id=o.request_id
                AND oe.generation=o.generation AND oe.turn_id=o.turn_id AND oe.event_type=o.event_type
                AND oe.request_sha256=o.event_sha256 AND oe.state='complete'
            JOIN public.core_runtime_context c ON c.session_id=o.session_id AND c.generation=o.generation
                AND c.snapshot_sequence::text=o.canonical_event->>'context_sequence' AND c.playthrough_id=s.playthrough_id
                AND c.player_identity_id=s.reader_player_id AND c.target_identity_id=s.reader_identity_id
            JOIN LATERAL (
                SELECT min(h.id) AS anchor
                FROM public.core_protocol_event e
                JOIN public.core_request_execution x ON x.session_id=e.session_id AND x.request_id=e.request_id
                    AND x.generation=e.generation AND x.turn_id=e.turn_id AND x.event_type=e.event_type
                    AND x.request_sha256=e.event_sha256 AND x.state='complete'
                JOIN public.core_history_event h ON h.session_id=e.session_id AND h.request_id=e.request_id
                    AND h.generation=e.generation AND h.playthrough_id=s.playthrough_id AND h.id<=s.cutoff
                    AND h.context_sequence=c.snapshot_sequence AND h.event_payload->>'type'='barter_receipt'
                    AND h.event_payload->>'barter_action_id'=i.action_id
                WHERE e.session_id=i.session_id AND e.generation=i.generation AND e.turn_id=i.turn_id
                    AND e.event_type='action_result' AND e.canonical_event->>'protocol_version'='2'
                    AND e.canonical_event->>'runtime_variant'='flat'
                    AND e.canonical_event->>'context_sequence'=c.snapshot_sequence::text
                    AND e.canonical_event#>'{payload,result}'=t.result
            ) receipt ON receipt.anchor IS NOT NULL
            ORDER BY receipt.anchor DESC LIMIT 4
            SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $playthrough,
                $pin['members'][$form]['actor_identity_id'], $pin['player_identity_id']]);
    }

    /** Capture the existing same-snapshot sample IDs per actor before dispatching a vendor RPC. */
    public function merchantBaseline(string $session, string $playthrough, array $actors, array $pin): array
    {
        return $this->readMerchantBaseline($session, $playthrough, $actors, $pin);
    }

    /** Same-snapshot stock and display sample IDs for each pinned actor, used to fence overlapping writes. */
    private function readMerchantBaseline(string $session, string $playthrough, array $actors, array $pin): array
    {
        $baseline = [];
        $byActor = [];
        foreach ($actors as $actor) {
            $form = $actor['form_id'] ?? null;
            if (!is_string($form) || !isset($pin['members'][$form]['actor_identity_id'])) {
                throw new \DomainException('Invalid merchant baseline roster');
            }
            $baseline[$form] = ['stock' => [], 'displays' => []];
            $byActor[(int) $pin['members'][$form]['actor_identity_id']] = $form;
        }
        if (!$byActor) {
            return $baseline;
        }
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT actor_id, sample_id, (stock <> '[]'::jsonb)::int AS has_stock,
                   (displays <> '[]'::jsonb)::int AS has_displays
            FROM public.core_bgl_merchant_sample
            WHERE session_id = ? AND generation = ? AND context_sequence = ?
              AND playthrough_id = ? AND player_id = ?
              AND actor_id = ANY(CAST(? AS bigint[]))
            ORDER BY actor_id, sample_id
            SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $playthrough,
                $pin['player_identity_id'], '{' . implode(',', array_keys($byActor)) . '}']);
        foreach ($rows as $row) {
            $form = $byActor[(int) $row['actor_id']] ?? null;
            if ($form === null) {
                continue;
            }
            if ((int) $row['has_stock'] === 1) {
                $baseline[$form]['stock'][] = (string) $row['sample_id'];
            }
            if ((int) $row['has_displays'] === 1) {
                $baseline[$form]['displays'][] = (string) $row['sample_id'];
            }
        }

        return $baseline;
    }

    /** Recheck the whole reply under the publication and roster locks. No partial meeting writes. */
    public function observeMerchants(string $session, string $playthrough, array $actors, array $pin,
        string $sample, array $rows, ?string $request, ?array $baseline = null): void {
        $this->inTransaction(function () use ($session, $playthrough, $actors, $pin, $sample, $rows, $request, $baseline): void {
            if ($this->lockSnapshot($session, $playthrough, $actors, true) !== $pin) {
                throw new \DomainException('Stale merchant observation');
            }
            $currentBaseline = $baseline === null ? null : $this->readMerchantBaseline($session, $playthrough, $actors, $pin);
            foreach ($rows as $form => $row) {
                $actor = $pin['members'][$form]['actor_identity_id'];
                $hasStock = $row['stock'] !== [];
                $hasDisplays = $row['displays'] !== [];
                if ($currentBaseline !== null) {
                    if ($hasStock && ($currentBaseline[$form]['stock'] ?? null) !== ($baseline[$form]['stock'] ?? null)) {
                        throw new \DomainException('Concurrent merchant observation');
                    }
                    if ($hasDisplays && ($currentBaseline[$form]['displays'] ?? null) !== ($baseline[$form]['displays'] ?? null)) {
                        throw new \DomainException('Concurrent merchant observation');
                    }
                }
                // An input can be cancelled later. Only completed requests are readable.
                if ($request !== null) {
                    $inputOrder = $this->connection()->fetchAssociative(<<<'SQL'
                        SELECT p.id AS event_id, e.claimed_at
                        FROM public.core_runtime_context c
                        JOIN public.core_protocol_event p USING (session_id, generation)
                        JOIN public.core_request_execution e USING (session_id, generation, request_id, turn_id, event_type)
                        WHERE c.session_id=? AND c.generation=? AND c.snapshot_sequence=? AND c.target_identity_id=?
                            AND p.request_id=? AND p.event_type IN ('input_text','input_audio')
                            AND p.canonical_event->>'context_sequence'=c.snapshot_sequence::text
                            AND p.canonical_event @> '{"protocol_version":2,"runtime_variant":"flat"}'
                            AND e.request_sha256=p.event_sha256 AND e.state IN ('claimed','streaming') AND e.error_code IS NULL
                        FOR SHARE OF e NOWAIT
                        SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $actor, $request]);
                    if (!is_array($inputOrder)) {
                        throw new \DomainException('Inactive merchant input');
                    }
                    // Reject a delayed older request when a newer same-snapshot observation of the same kind already landed.
                    if ($this->connection()->fetchOne(<<<'SQL'
                        SELECT 1 FROM public.core_bgl_merchant_sample m
                        LEFT JOIN LATERAL (
                            SELECT mi.id AS event_id, me.claimed_at
                            FROM public.core_protocol_event mi
                            JOIN public.core_request_execution me USING (session_id, generation, request_id, turn_id, event_type)
                            WHERE m.input_request IS NOT NULL
                                AND mi.session_id = m.session_id AND mi.generation = m.generation
                                AND mi.request_id = m.input_request AND mi.event_type IN ('input_text','input_audio')
                                AND mi.canonical_event->>'context_sequence' = m.context_sequence::text
                                AND me.request_sha256 = mi.event_sha256
                                AND me.state IN ('claimed','streaming','complete') AND me.error_code IS NULL
                            ORDER BY mi.id DESC LIMIT 1
                        ) prior ON true
                        WHERE m.session_id = ? AND m.generation = ? AND m.context_sequence = ?
                            AND m.playthrough_id = ? AND m.actor_id = ? AND m.player_id = ?
                            AND ((? = 1 AND m.stock <> '[]'::jsonb) OR (? = 1 AND m.displays <> '[]'::jsonb))
                            AND (
                                (prior.event_id IS NOT NULL AND (prior.event_id > CAST(? AS bigint) OR prior.claimed_at > CAST(? AS timestamptz)))
                                OR (m.input_request IS NULL AND m.observed_at > CAST(? AS timestamptz))
                            )
                        LIMIT 1
                        SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $playthrough, $actor, $pin['player_identity_id'],
                            (int) $hasStock, (int) $hasDisplays, $inputOrder['event_id'], $inputOrder['claimed_at'], $inputOrder['claimed_at']])) {
                        throw new \DomainException('Stale merchant observation');
                    }
                }
                // Expired rows cannot serve any branch. Reclaim them on the next observation for this owner.
                $this->connection()->executeStatement(<<<'SQL'
                    DELETE FROM public.core_bgl_merchant_sample
                    WHERE playthrough_id=? AND actor_id=? AND player_id=?
                        AND observed_at < statement_timestamp()-interval '24 hours'
                    SQL, [$playthrough, $actor, $pin['player_identity_id']]);
                $this->connection()->executeStatement(<<<'SQL'
                    INSERT INTO public.core_bgl_merchant_sample
                        (session_id,generation,context_sequence,context_request,context_hash,actor_id,player_id,
                         playthrough_id,input_request,sample_id,stock,displays)
                    VALUES (?,?,?,?,?,?,?,?,?,?,CAST(? AS jsonb),CAST(? AS jsonb))
                    SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $pin['request_id'], $pin['event_sha256'],
                        $actor, $pin['player_identity_id'], $playthrough, $request, $sample,
                        json_encode($row['stock'], JSON_THROW_ON_ERROR), json_encode($row['displays'], JSON_THROW_ON_ERROR)]);
            }
        });
    }

    /** Require a later frozen snapshot covering the observation, even on a parent branch. */
    public function merchantSamples(string $session, string $playthrough, string $form, array $pin, bool $dialogue): array
    {
        $actor = $pin['members'][$form]['actor_identity_id'];
        $rows = $this->connection()->fetchAllAssociative(NativeHistorySql::merchantScopes(!$dialogue).<<<'SQL'
            , eligible AS (
                SELECT m.session_id, m.generation, m.context_sequence, m.input_request, m.sample_id,
                       m.stock, CASE WHEN ? = 1 THEN m.displays ELSE '[]'::jsonb END AS displays,
                       to_char(m.observed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') AS observed_at,
                       cover.depth, req.event_id AS req_event_id, req.claimed_at AS req_claimed_at,
                       dense_rank() OVER (ORDER BY cover.depth ASC, m.context_sequence DESC) AS snap_rank
                FROM public.core_bgl_merchant_sample m
                JOIN public.core_runtime_context c ON c.session_id=m.session_id AND c.generation=m.generation
                    AND c.snapshot_sequence=m.context_sequence AND c.playthrough_id=m.playthrough_id AND c.player_identity_id=m.player_id
                JOIN public.core_protocol_event p ON p.session_id=m.session_id AND p.generation=m.generation
                    AND p.request_id=m.context_request AND p.event_sha256=m.context_hash AND p.event_type='context'
                    AND p.canonical_event->'payload'=c.context_payload
                JOIN public.core_request_execution e ON e.session_id=p.session_id AND e.generation=p.generation
                    AND e.request_id=p.request_id AND e.turn_id=p.turn_id AND e.event_type=p.event_type
                    AND e.request_sha256=p.event_sha256 AND e.state='complete' AND e.error_code IS NULL
                JOIN LATERAL (
                    SELECT min(n.depth) AS depth
                    FROM native_ancestry n
                    JOIN public.core_runtime_context a USING (session_id,generation,snapshot_sequence,playthrough_id)
                    WHERE n.session_id=m.session_id AND n.generation=m.generation AND n.playthrough_id=m.playthrough_id
                        AND n.snapshot_sequence>m.context_sequence AND n.history_event_id>=c.history_event_id
                        AND a.history_world IS NOT DISTINCT FROM c.history_world
                        AND c.history_world IS NOT DISTINCT FROM CAST(? AS uuid)
                ) cover ON cover.depth IS NOT NULL
                LEFT JOIN LATERAL (
                    SELECT i.id AS event_id,
                           to_char(x.claimed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') AS claimed_at
                    FROM public.core_protocol_event i
                    JOIN public.core_request_execution x USING (session_id,generation,request_id,turn_id,event_type)
                    WHERE m.input_request IS NOT NULL AND c.target_identity_id=m.actor_id
                        AND i.session_id=m.session_id AND i.generation=m.generation AND i.request_id=m.input_request
                        AND i.event_type IN ('input_text','input_audio') AND i.canonical_event->>'context_sequence'=m.context_sequence::text
                        AND x.request_sha256=i.event_sha256 AND x.state='complete' AND x.error_code IS NULL
                    ORDER BY i.id DESC LIMIT 1
                ) req ON true
                WHERE m.playthrough_id=? AND m.actor_id=? AND m.player_id=?
                    AND m.observed_at BETWEEN statement_timestamp()-interval '24 hours' AND statement_timestamp()
                    AND (? = 1 OR m.stock <> '[]')
                    AND (m.input_request IS NULL OR req.event_id IS NOT NULL)
            )
            SELECT session_id, generation, context_sequence, input_request, sample_id, stock, displays,
                   observed_at, req_event_id, req_claimed_at
            FROM eligible
            WHERE snap_rank <= 8
            ORDER BY depth ASC, context_sequence DESC, req_event_id DESC NULLS LAST,
                     req_claimed_at DESC NULLS LAST, observed_at DESC, sample_id ASC
            SQL, [$session, $pin['generation'], $pin['snapshot_sequence'], $playthrough,
                ...($dialogue ? [$actor] : []), $pin['player_identity_id'], (int) $dialogue,
                $pin['history_world'], $playthrough, $actor, $pin['player_identity_id'], (int) $dialogue]);

        return self::resolveMerchantSamples($rows, $dialogue);
    }

    /**
     * Resolve latest stock and latest displays independently along causal snapshot order.
     * Within a single snapshot, never let DB insertion time pick between conflicting rows:
     * require trustworthy request ordering or decline the ambiguous kind.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{stock: string, displays: string}>
     */
    private static function resolveMerchantSamples(array $rows, bool $dialogue): array
    {
        $bySnapshot = [];
        foreach ($rows as $row) {
            $key = $row['session_id'] . "\0" . $row['generation'] . "\0" . $row['context_sequence'];
            $bySnapshot[$key][] = $row;
        }
        $stockWinner = self::resolveKind($bySnapshot, 'stock');
        $displayWinner = $dialogue ? self::resolveKind($bySnapshot, 'displays') : null;
        if ($stockWinner !== null && $displayWinner !== null && $stockWinner['sample_id'] === $displayWinner['sample_id']) {
            return [['stock' => (string) $stockWinner['stock'], 'displays' => (string) $displayWinner['displays']]];
        }
        $resolved = [];
        if ($stockWinner !== null) {
            $resolved[] = ['stock' => (string) $stockWinner['stock'], 'displays' => '[]'];
        }
        if ($displayWinner !== null) {
            $resolved[] = ['stock' => '[]', 'displays' => (string) $displayWinner['displays']];
        }

        return $resolved;
    }

    /** @param array<string, list<array<string, mixed>>> $bySnapshot */
    private static function resolveKind(array $bySnapshot, string $field): ?array
    {
        foreach ($bySnapshot as $snapshotRows) {
            $group = array_values(array_filter(
                $snapshotRows,
                static fn (array $row): bool => (string) $row[$field] !== '[]'
            ));
            if ($group !== []) {
                // Only inspect the newest covered snapshot carrying this kind; never fall back past ambiguity.
                return self::pickUnambiguous($group, $field);
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $group */
    private static function pickUnambiguous(array $group, string $field): ?array
    {
        if (count($group) === 1) {
            return $group[0];
        }
        $firstValue = (string) $group[0][$field];
        $allSame = true;
        foreach ($group as $row) {
            if ((string) $row[$field] !== $firstValue) {
                $allSame = false;
                break;
            }
        }
        if ($allSame) {
            return $group[0];
        }
        // Multiple conflicting observations on the same snapshot: require one strictly newer request owner.
        $winner = null;
        foreach ($group as $candidate) {
            if ($candidate['input_request'] === null || $candidate['req_event_id'] === null || $candidate['req_claimed_at'] === null) {
                continue;
            }
            $dominates = true;
            foreach ($group as $other) {
                if ($other['sample_id'] === $candidate['sample_id'] || (string) $other[$field] === (string) $candidate[$field]) {
                    continue;
                }
                if ($other['input_request'] === null) {
                    if ((string) $other['observed_at'] > (string) $candidate['req_claimed_at']) {
                        $dominates = false;
                        break;
                    }
                    continue;
                }
                if ($other['input_request'] === $candidate['input_request']
                    || (int) $candidate['req_event_id'] <= (int) $other['req_event_id']
                    || (string) $candidate['req_claimed_at'] < (string) $other['req_claimed_at']) {
                    $dominates = false;
                    break;
                }
            }
            if ($dominates) {
                if ($winner !== null && (string) $winner[$field] !== (string) $candidate[$field]) {
                    return null;
                }
                $winner = $candidate;
            }
        }

        return $winner;
    }

    /** Capture the receipt and every requested membership before dispatch. */
    public function pin(string $session, string $playthrough, array $actors, bool $noWait = false): array {
        return $this->inTransaction(fn (): array => $this->lockSnapshot($session, $playthrough, $actors, $noWait));
    }

    // Serialize with context publication and membership edits. Both passes release locks before returning.
    private function lockSnapshot(string $session, string $playthrough, array $actors, bool $noWait = false): array {
        $db = $this->connection();
        // Optional dialogue reads must yield to context publication and enrollment edits.
        if ($noWait) {
            if ((int) $db->fetchOne('SELECT pg_try_advisory_xact_lock(hashtext(?))::int', [$session]) !== 1) {
                throw new \DomainException('Busy session');
            }
            $db->fetchOne('SELECT session_id FROM public.core_runtime_session WHERE session_id = ? FOR UPDATE NOWAIT', [$session]);
            $roster = "SELECT pg_try_advisory_xact_lock(hashtextextended('synth-bgl-roster:' || ?, 0))::int";
            if ((int) $db->fetchOne($roster, [$playthrough]) !== 1) {
                throw new \DomainException('Busy roster');
            }
        } else {
            $db->executeStatement('SELECT pg_advisory_xact_lock(hashtext(?))', [$session]);
            $db->fetchOne('SELECT session_id FROM public.core_runtime_session WHERE session_id = ? FOR UPDATE', [$session]);
            BglEnrollmentDao::using($this->entityManager)->lockRoster($playthrough);
        }
        // Owner checks guard each form until commit. Never wait for rows while holding those guards.
        $rows = $db->fetchAllAssociative(<<<'SQL'
            SELECT c.history_world, c.generation, c.snapshot_sequence, c.history_event_id, c.player_identity_id,
                   p.request_id, p.event_sha256
            FROM public.core_runtime_session r
            JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
               AND c.playthrough_id = r.playthrough_id AND c.history_event_id >= 0
            JOIN public.core_protocol_event p ON p.session_id = c.session_id AND p.generation = c.generation
               AND p.event_type = 'context' AND p.canonical_event->'protocol_version' = '2'::jsonb
               AND p.canonical_event->>'runtime_variant' = r.runtime_variant AND p.canonical_event->>'type' = 'context'
               AND p.canonical_event->>'session_id' = p.session_id AND p.canonical_event->>'request_id' = p.request_id
               AND p.canonical_event->'generation' = to_jsonb(p.generation) AND p.canonical_event->>'turn_id' = p.turn_id
               AND p.canonical_event->'payload' = c.context_payload
            JOIN public.core_request_execution e ON e.session_id = p.session_id AND e.request_id = p.request_id
               AND e.generation = p.generation AND e.turn_id = p.turn_id AND e.event_type = 'context'
               AND e.request_sha256 = p.event_sha256 AND e.state = 'complete'
            WHERE r.session_id = ? AND r.playthrough_id = ? AND r.state = 'active'
              AND r.game = 'fo4' AND r.runtime_variant = 'flat' AND r.playthrough_id <> 'unknown'
              AND r.playthrough_id NOT LIKE 'unbound:%' AND c.snapshot_sequence > 0 AND c.player_identity_id > 0
              AND p.event_sha256 ~ '^[0-9a-f]{64}$'
              AND c.context_payload#>>'{player,form_id}' = '0x00000014'
              AND c.context_payload#>>'{player,origin_plugin}' = 'Fallout4.esm'
              AND c.player_identity_id = public.bgl_snapshot_owner(r.playthrough_id, '0x00000014', 'Fallout4.esm')
              AND c.context_payload->'snapshot_sequence' = to_jsonb(c.snapshot_sequence)
              AND c.context_payload->>'playthrough_id' = r.playthrough_id
              AND c.context_payload#>>'{player,playthrough_id}' = r.playthrough_id
              AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context newer WHERE newer.session_id = c.session_id
                  AND newer.generation = c.generation AND newer.snapshot_sequence > c.snapshot_sequence)
            LIMIT 2 FOR UPDATE OF c, p, e NOWAIT
            SQL, [$session, $playthrough]);
        if (count($rows) !== 1 || !array_is_list($actors) || !$actors || count($actors) > 20) {
            throw new \DomainException('Missing or ambiguous snapshot');
        }
        $pin = $rows[0];
        foreach ($actors as $actor) {
            $form = $actor['form_id'] ?? null;
            if (!is_string($form) || isset($pin['members'][$form])) {
                throw new \DomainException('Invalid roster');
            }
            $member = $db->fetchAssociative(
                "SELECT id, npc_plugin, updated_at::text AS revision, snapshot_actor_identity_id AS actor_identity_id
                   FROM public.core_bgl_enrollment
                 WHERE playthrough_id = ? AND npc_form_id = ? AND state = 'enrolled'
                   AND npc_form_id ~ '^0x(?!FF|00000014|00000000)[0-9A-F]{8}$'
                   AND snapshot_actor_identity_id <> ?
                   AND snapshot_actor_identity_id = public.bgl_snapshot_owner(playthrough_id, npc_form_id, npc_plugin)
                 FOR UPDATE NOWAIT",
                [$playthrough, $form, $pin['player_identity_id']]
            );
            if (!$member || $member['npc_plugin'] !== ($actor['origin_plugin'] ?? null)) {
                throw new \DomainException('Enrollment changed');
            }
            $pin['members'][$form] = $member;
        }

        return $pin;
    }

    /** Recheck even missing and unsent members before publishing the batch atomically. */
    public function retain(string $session, string $playthrough, array $actors, array $pin, string $request,
        array $samples, int $keep): void {
        $this->inTransaction(function () use ($session, $playthrough, $actors, $pin, $request, $samples, $keep): void {
            if ($this->lockSnapshot($session, $playthrough, $actors) !== $pin) {
                throw new \DomainException('Stale snapshot');
            }
            $db = $this->connection();
            foreach ($samples as $sample) {
                $form = $sample['form_id'];
                $member = $pin['members'][$form];
                $db->executeStatement(
                    'INSERT INTO public.core_bgl_position_snapshot
                        (playthrough_id, npc_form_id, npc_plugin, enrollment_id, enrollment_revision, session_id,
                         generation, context_request_id, context_sequence, history_event_id,
                         player_identity_id, actor_identity_id, context_event_sha256, request_id, sample)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))',
                    [$playthrough, $form, $member['npc_plugin'], $member['id'], $member['revision'], $session,
                        $pin['generation'], $pin['request_id'], $pin['snapshot_sequence'], $pin['history_event_id'],
                        $pin['player_identity_id'], $member['actor_identity_id'], $pin['event_sha256'],
                        $request, json_encode($sample, JSON_THROW_ON_ERROR)]
                );
                $db->executeStatement(
                    'DELETE FROM public.core_bgl_position_snapshot WHERE id IN (
                        SELECT id FROM public.core_bgl_position_snapshot WHERE playthrough_id = ? AND npc_form_id = ?
                        ORDER BY id DESC OFFSET CAST(? AS integer))',
                    [$playthrough, $form, $keep]
                );
            }
        });
    }

    /**
     * Capture the active load and active world for position tracking before dispatching actors.positions.
     *
     * @return array{session_id: string, playthrough_id: string, generation: int, runtime_variant: string, world: ?string}|null
     */
    public function trackGuard(string $sessionId, string $playthroughId): ?array
    {
        $state = $this->readTrackGuard($sessionId, $playthroughId, false);

        return $state === null ? null : $state['guard'];
    }

    /**
     * Revalidate the captured load and active world inside one publication transaction before storing
     * any position samples or updating miss counters. Rejects the entire stale batch atomically.
     *
     * @param array{session_id: string, playthrough_id: string, generation: int, runtime_variant: string, world: ?string} $guard
     * @param array<string, array<string, mixed>> $samples
     * @param list<string> $missing
     */
    public function publishTracked(array $guard, array $samples, array $missing, int $keep, int $missBaseSeconds): void
    {
        $sessionId = $guard['session_id'] ?? null;
        $playthroughId = $guard['playthrough_id'] ?? null;
        if (!is_string($sessionId) || $sessionId === '' || !is_string($playthroughId) || $playthroughId === ''
            || !is_int($guard['generation'] ?? null) || !is_string($guard['runtime_variant'] ?? null)
            || !array_key_exists('world', $guard) || ($guard['world'] !== null && !is_string($guard['world']))) {
            throw new \DomainException('Invalid position tracking guard.');
        }
        $expected = [
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'generation' => $guard['generation'],
            'runtime_variant' => $guard['runtime_variant'],
            'world' => $guard['world'],
        ];
        TimelineStateDao::using($this->entityManager)->editExpectedWorld(
            $playthroughId,
            $expected['world'],
            function () use ($sessionId, $playthroughId, $expected, $samples, $missing, $keep, $missBaseSeconds): void {
                $current = $this->readTrackGuard($sessionId, $playthroughId, true);
                if ($current === null || $current['guard'] !== $expected) {
                    throw new \DomainException('World changed or load became stale during position read.');
                }
                foreach ($samples as $formId => $sample) {
                    $this->insertSample($playthroughId, $formId, $current['gamets'], $sample, $keep);
                }
                $enrollment = BglEnrollmentDao::using($this->entityManager);
                $enrollment->clearMisses($playthroughId, array_keys($samples));
                $enrollment->recordMisses($playthroughId, $missing, $missBaseSeconds);
            }
        );
    }

    /** @return array{guard: array{session_id: string, playthrough_id: string, generation: int, runtime_variant: string, world: ?string}, gamets: int}|null */
    private function readTrackGuard(string $sessionId, string $playthroughId, bool $lock): ?array
    {
        $sql = <<<'SQL'
            SELECT r.active_generation AS generation,
                   r.runtime_variant,
                   c.history_world,
                   c.context_payload#>>'{world,game_time_ticks}' AS gamets,
                   (SELECT t.archive_id FROM public.core_timeline_archive t
                     WHERE t.source_scope = r.playthrough_id AND t.natural_state IS NOT NULL
                     LIMIT 1) AS active_world
              FROM public.core_runtime_session r
              JOIN public.core_runtime_context c
                ON c.session_id = r.session_id
               AND c.generation = r.active_generation
               AND c.playthrough_id = r.playthrough_id
             WHERE r.session_id = ?
               AND r.playthrough_id = ?
               AND r.state = 'active'
               AND r.game = 'fo4'
               AND NOT EXISTS (
                   SELECT 1 FROM public.core_runtime_session other
                    WHERE other.playthrough_id = r.playthrough_id
                      AND other.state = 'active'
                      AND other.session_id <> r.session_id
               )
             ORDER BY c.snapshot_sequence DESC
             LIMIT 1
            SQL;
        if ($lock) {
            $sql .= ' FOR SHARE OF r';
        }
        $row = $this->connection()->fetchAssociative($sql, [$sessionId, $playthroughId]);
        if (!is_array($row)) {
            return null;
        }
        $activeWorld = is_string($row['active_world']) && $row['active_world'] !== '' ? $row['active_world'] : null;
        $historyWorld = is_string($row['history_world']) && $row['history_world'] !== '' ? $row['history_world'] : null;
        if ($historyWorld !== $activeWorld) {
            return null;
        }
        $gamets = is_string($row['gamets']) && preg_match('/^[0-9]{1,18}$/D', $row['gamets']) === 1 ? (int) $row['gamets'] : 0;

        return [
            'guard' => [
                'session_id' => $sessionId,
                'playthrough_id' => $playthroughId,
                'generation' => (int) $row['generation'],
                'runtime_variant' => (string) $row['runtime_variant'],
                'world' => $activeWorld,
            ],
            'gamets' => $gamets,
        ];
    }

    /**
     * Stores one checked sample (BglTracker::sample()) and keeps only the NPC's newest $keep samples.
     *
     * @param array<string, mixed> $sample
     */
    public function add(string $playthroughId, string $npcFormId, int $gamets, array $sample, int $keep): void
    {
        TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->insertSample($playthroughId, $npcFormId, $gamets, $sample, $keep));
    }

    /** @param array<string, mixed> $sample */
    private function insertSample(string $playthroughId, string $npcFormId, int $gamets, array $sample, int $keep): void
    {
        $columns = ['playthrough_id', 'npc_form_id', 'gamets', 'loaded', 'interior', 'dead', 'x', 'y', 'z'];
        $values = [$playthroughId, $npcFormId, $gamets, $sample['loaded'] ? 't' : 'f', $sample['interior'] ? 't' : 'f',
            $sample['dead'] ? 't' : 'f', $sample['x'], $sample['y'], $sample['z']];
        foreach (self::FORMS as $form) {
            foreach (['form_id', 'plugin', 'name'] as $part) {
                $columns[] = "{$form}_{$part}";
                $values[] = $sample[$form][$part] ?? null;
            }
        }
        $connection = $this->connection();
        $connection->executeStatement(
            'INSERT INTO public.core_bgl_position (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_fill(0, count($columns), '?')) . ')',
            $values
        );
        $connection->executeStatement(
            'DELETE FROM public.core_bgl_position WHERE playthrough_id = ? AND npc_form_id = ? AND id < (
                SELECT id FROM public.core_bgl_position WHERE playthrough_id = ? AND npc_form_id = ?
                 ORDER BY id DESC OFFSET ' . max(0, $keep - 1) . ' LIMIT 1)',
            [$playthroughId, $npcFormId, $playthroughId, $npcFormId]
        );
    }

    /**
     * The NPC's newest sample: whether it is in an interior, its coordinates and its cell and worldspace, or null.
     *
     * @return array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string}|null
     */
    public function newest(string $playthroughId, string $npcFormId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT interior, x, y, z, cell_form_id, cell_plugin, worldspace_form_id, worldspace_plugin FROM public.core_bgl_position
              WHERE playthrough_id = ? AND npc_form_id = ? ORDER BY id DESC LIMIT 1',
            [$playthroughId, $npcFormId]
        );
        if (!is_array($row)) {
            return null;
        }

        return ['interior' => $row['interior'] === true || $row['interior'] === 't', 'x' => (float) $row['x'], 'y' => (float) $row['y'],
            'z' => (float) $row['z'], 'cell_form_id' => $row['cell_form_id'], 'cell_plugin' => $row['cell_plugin'],
            'worldspace_form_id' => $row['worldspace_form_id'], 'worldspace_plugin' => $row['worldspace_plugin']];
    }
}

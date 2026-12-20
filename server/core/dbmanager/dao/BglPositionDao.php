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
            SELECT c.generation, c.snapshot_sequence, c.history_event_id, c.player_identity_id,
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
     * Stores one checked sample (BglTracker::sample()) and keeps only the NPC's newest $keep samples.
     *
     * @param array<string, mixed> $sample
     */
    public function add(string $playthroughId, string $npcFormId, int $gamets, array $sample, int $keep): void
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
        $this->inTransaction(static function () use ($connection, $columns, $values, $playthroughId, $npcFormId, $keep): void {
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
        });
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

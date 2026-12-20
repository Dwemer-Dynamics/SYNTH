<?php

// Reads and writes core_bgl_position, the raw position samples of Background Life NPCs (managers/BglManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Position samples per NPC and playthrough, newest last, a bounded number each. */
final class BglPositionDao
{
    use UsesEntityManager;

    private const FORMS = ['cell', 'worldspace', 'location'];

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

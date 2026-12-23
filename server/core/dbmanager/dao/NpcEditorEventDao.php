<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\Exception;
use LogicException;
use RuntimeException;
use Synth\Core\Doctrine\SharedSessionDriver;

final class NpcEditorEventDao
{
    use UsesEntityManager;

    // The marker text of a note the NPC editor wrote, and of one the NPC noticed itself (recordSights).
    private const NOTE = 'Private event';
    public const SIGHT = 'Private sighting';

    /** Web transaction boundary. A claimed native request must instead own the outer transaction. */
    public function write(array $scope, array $bindings, ?string $body, ?int $eventId): array
    {
        if ($this->connection()->isTransactionActive()) {
            throw new LogicException('Editor write needs its own transaction.');
        }
        try {
            return $this->inTransaction(function () use ($scope, $bindings, $body, $eventId): array {
                $db = $this->connection();
                $db->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $db->executeStatement("SET LOCAL lock_timeout='1000ms'");
                $db->executeStatement("SET LOCAL statement_timeout='3000ms'");
                $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$scope['session_id']]);
                return $this->writeLocked($scope, $bindings, $body, $eventId);
            });
        } catch (\UnexpectedValueException | Exception\ForeignKeyConstraintViolationException) {
            if ($eventId !== null) {
                return ['status' => 'conflict'];
            }
            throw new RuntimeException('Editor event write failed.');
        } catch (Exception) {
            // Do not propagate bound text or driver diagnostics to the editor. Never retry an uncertain commit.
            throw new RuntimeException('Editor event write failed.');
        }
    }

    /** Native clients can create only one copy, under their existing claim on this same connection. */
    public function createClaimed(\SYNTHClaimedRequest $claim, array $scope, array $bindings, string $body): array
    {
        $driver = $this->connection()->getDriver();
        if (!$driver instanceof SharedSessionDriver || count($bindings) !== 1
            || $claim->event['session_id'] !== $scope['session_id'] || $claim->event['generation'] !== $scope['generation']
            || $claim->event['context_sequence'] !== $scope['snapshot_sequence']) {
            throw new LogicException('A matching native request is required.');
        }
        return $driver->session()->withClaimedRequestLock($claim,
            fn (): array => $this->writeLocked($scope, $bindings, $body, null), 2000);
    }

    /**
     * Keeps what one NPC noticed (NotableSights) as private notes at the save's newest context, inside the caller's native
     * request lock on this same connection.
     *
     * @param array{session_id: string, generation: int, playthrough_id: string, runtime_variant: string} $save
     * @param list<string> $bodies
     */
    public function recordSights(array $save, int $actorIdentityId, array $bodies): void
    {
        $npc = $this->connection()->fetchAssociative(
            "SELECT n.id, r.runtime_actor_id FROM public.core_npc n LEFT JOIN public.core_npc_runtime_actor r
                ON r.character_id=n.id AND r.playthrough_id=? AND r.status='active'
             WHERE n.actor_identity_id=? ORDER BY n.id LIMIT 1", [$save['playthrough_id'], $actorIdentityId]
        );
        if (!$npc) {
            return;
        }
        $save['snapshot_sequence'] = (int) $this->connection()->fetchOne(
            'SELECT max(snapshot_sequence) FROM public.core_runtime_context WHERE session_id=? AND generation=?',
            [$save['session_id'], $save['generation']]
        );
        $bindings = [$actorIdentityId => ['npc_id' => (int) $npc['id'], 'runtime_actor_id' => $npc['runtime_actor_id']]];
        foreach ($bodies as $body) {
            $this->writeLocked($save, $bindings, $body, null, self::SIGHT);
        }
    }

    /** Session lock precedes the save rollback lock in both entry points. */
    private function writeLocked(array $scope, array $bindings, ?string $body, ?int $eventId, string $marker = self::NOTE): array
    {
        $db = $this->connection();
        $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$scope['playthrough_id']]);
        $context = $this->scope($scope);
        $this->lockRecipients($bindings, $scope['playthrough_id'], (int) $context['player_identity_id']);
        if ($context !== $this->scope($scope)) {
            throw new RuntimeException('Save changed.');
        }
        return $eventId === null
            ? $this->record($scope, array_keys($bindings), $body, (int) $context['ticks'], $marker)
            : $this->remove($scope, array_key_first($bindings), $eventId);
    }

    private function scope(array $s): array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.player_identity_id,c.history_event_id,c.context_payload#>>'{world,game_time_ticks}' AS ticks
             FROM public.core_runtime_session r JOIN public.core_runtime_context c USING(session_id,playthrough_id)
             JOIN public.core_actor_identity p ON p.id=c.player_identity_id AND p.playthrough_id=c.playthrough_id AND p.game='fo4'
             WHERE r.session_id=? AND r.playthrough_id=? AND r.runtime_variant=? AND r.state='active'
               AND r.active_generation=c.generation AND c.generation=? AND c.snapshot_sequence=?
               AND c.history_event_id IS NOT NULL AND jsonb_typeof(c.context_payload#>'{world,game_time_ticks}')='number'
               AND NOT EXISTS (SELECT FROM public.core_runtime_context later WHERE later.session_id=c.session_id
                   AND later.generation=c.generation AND later.snapshot_sequence>c.snapshot_sequence)
               AND NOT EXISTS (SELECT FROM public.core_runtime_session other WHERE other.playthrough_id=r.playthrough_id
                   AND other.state='active' AND other.session_id<>r.session_id)
             FOR SHARE OF r,c",
            [$s['session_id'], $s['playthrough_id'], $s['runtime_variant'], $s['generation'], $s['snapshot_sequence']]
        );
        if (!$row || !preg_match('/^[1-9][0-9]{0,15}$/D', (string) $row['ticks']) || (int) $row['ticks'] > 9007199254740991) {
            throw new RuntimeException('Missing or stale save.');
        }
        return $row;
    }

    private function lockRecipients(array $bindings, string $save, int $player): void
    {
        $ids = '{'.implode(',', array_keys($bindings)).'}';
        $npcs = $this->connection()->fetchAllAssociative(
            "SELECT id,actor_identity_id FROM public.core_npc WHERE actor_identity_id=ANY(?::bigint[])
                AND lower(btrim(npc_name)) NOT IN ('the narrator','narrator','') ORDER BY id FOR SHARE", [$ids]
        );
        $actors = $this->connection()->fetchAllAssociative(
            "SELECT id,full_form_id FROM public.core_actor_identity WHERE id=ANY(?::bigint[]) AND playthrough_id=?
                AND game='fo4' AND id<>? ORDER BY id FOR SHARE", [$ids, $save, $player]
        );
        $runtime = $this->connection()->fetchAllAssociative(
            'SELECT character_id,runtime_actor_id,status,replaced_by_runtime_actor_id FROM public.core_npc_runtime_actor
             WHERE character_id=ANY(?::int[]) AND playthrough_id=? ORDER BY character_id,runtime_actor_id FOR SHARE',
            ['{'.implode(',', array_column($npcs, 'id')).'}', $save]
        );
        $registry = [];
        foreach ($runtime as $row) {
            $registry[$row['character_id']][] = $row;
        }
        $selected = array_column($npcs, 'id', 'actor_identity_id');
        if (!$bindings || count($actors) !== count($bindings) || count($npcs) !== count($bindings)) {
            throw new RuntimeException('Unresolved recipient.');
        }
        foreach ($actors as $actor) {
            $binding = $bindings[$actor['id']];
            $npc = $binding['npc_id'];
            $rows = $registry[$npc] ?? [];
            if ((int) ($selected[$actor['id']] ?? 0) !== $npc
                || (($rows || $binding['runtime_actor_id'] !== null || str_starts_with(strtoupper($actor['full_form_id']), '0XFF'))
                    && (count($rows) !== 1 || $rows[0]['status'] !== 'active' || $rows[0]['replaced_by_runtime_actor_id'] !== null
                        || $rows[0]['runtime_actor_id'] !== $binding['runtime_actor_id']))) {
                throw new RuntimeException('Stale recipient.');
            }
        }
    }

    private function record(array $s, array $actors, string $body, int $ticks, string $marker): array
    {
        $now = time();
        $id = $this->connection()->fetchOne(
            "WITH marker AS (
                INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
                    synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
                VALUES ('npc_editor',?,?,?,?,?,'','','','derived',?,?,?,NULL) RETURNING *
             ) INSERT INTO public.core_history_event(session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
               SELECT synth_session_id,synth_generation,synth_context_sequence,NULL,sess,rowid,to_jsonb(marker) FROM marker RETURNING id",
            [$marker, $s['playthrough_id'], $ticks, $now, $now, $s['session_id'], $s['generation'], $s['snapshot_sequence']]
        );
        if (!$id || $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_editor_memory(history_event_id,actor_identity_id,body)
             SELECT ?,id,? FROM public.core_actor_identity WHERE playthrough_id=? AND id=ANY(?::bigint[]) ORDER BY id',
            [$id, $body, $s['playthrough_id'], '{'.implode(',', $actors).'}']
        ) !== count($actors)) {
            throw new RuntimeException('Incomplete event.');
        }
        return ['event_id' => (int) $id, 'game_time_ticks' => $ticks];
    }

    /** Include unfrozen events only in this exact active load. Older loads require a frozen ancestry cutoff. */
    private function remove(array $s, int $owner, int $id): array
    {
        $marker = $this->connection()->fetchAssociative(
            "WITH RECURSIVE ancestry AS (
                SELECT c.session_id,c.generation,c.playthrough_id,c.history_event_id,
                    COALESCE(c.history_parent,c.context_payload->'loaded_context') AS parent,1 AS depth FROM public.core_runtime_context c
                WHERE session_id=? AND generation=? AND snapshot_sequence=? AND playthrough_id=?
                UNION ALL
                SELECT p.session_id,p.generation,p.playthrough_id,p.history_event_id,
                    COALESCE(p.history_parent,p.context_payload->'loaded_context'),n.depth+1 FROM ancestry n
                JOIN public.core_runtime_context p ON p.session_id=n.parent->>'session_id'
                    AND p.playthrough_id=n.playthrough_id AND p.playthrough_id=n.parent->>'playthrough_id'
                    AND p.generation=CASE WHEN n.parent->>'generation' ~ '^[1-9][0-9]{0,15}$'
                        THEN (n.parent->>'generation')::bigint END
                    AND p.snapshot_sequence=CASE WHEN n.parent->>'context_sequence' ~ '^[1-9][0-9]{0,15}$'
                        THEN (n.parent->>'context_sequence')::bigint END
                JOIN public.core_runtime_session r ON r.session_id=p.session_id AND r.playthrough_id=p.playthrough_id AND r.runtime_variant=?
                WHERE n.depth<64 AND p.history_event_id IS NOT NULL
             )
             SELECT h.eventlog_rowid
             FROM public.core_history_event h
             JOIN public.core_runtime_context origin ON origin.session_id=h.session_id AND origin.generation=h.generation
                 AND origin.snapshot_sequence=h.context_sequence AND origin.playthrough_id=h.playthrough_id
             WHERE h.id=? AND h.request_id IS NULL AND h.event_payload->>'type'='npc_editor'
                 AND h.event_payload->>'delivery_state'='derived' AND h.playthrough_id=?
                 AND EXISTS (SELECT FROM ancestry a WHERE a.session_id=h.session_id AND a.generation=h.generation
                     GROUP BY a.session_id,a.generation HAVING h.id<=min(a.history_event_id)
                     OR (min(depth)=1 AND h.context_sequence<=? AND h.id<=(SELECT max(id) FROM public.core_history_event
                         WHERE session_id=h.session_id AND generation=h.generation)))
             FOR UPDATE OF h",
            [$s['session_id'], $s['generation'], $s['snapshot_sequence'], $s['playthrough_id'], $s['runtime_variant'],
                $id, $s['playthrough_id'], $s['snapshot_sequence']]
        );
        if (!$marker) {
            return ['status' => 'missing'];
        }
        $copies = $this->connection()->fetchAllAssociative(
            'SELECT m.actor_identity_id,a.playthrough_id FROM public.core_npc_editor_memory m
             JOIN public.core_actor_identity a ON a.id=m.actor_identity_id WHERE m.history_event_id=?
             ORDER BY m.actor_identity_id FOR UPDATE OF m', [$id]
        );
        if (!in_array($owner, array_map('intval', array_column($copies, 'actor_identity_id')), true)) {
            return ['status' => 'missing'];
        }
        $row = $marker['eventlog_rowid'];
        if (array_unique(array_column($copies, 'playthrough_id')) !== [$s['playthrough_id']]
            || !$this->connection()->fetchOne(
                "SELECT 1 FROM public.core_context_event e JOIN public.core_history_event h ON h.eventlog_rowid=e.rowid
                 WHERE e.rowid=? AND h.id=? AND to_jsonb(e)=h.event_payload AND e.sess=h.playthrough_id
                   AND e.synth_session_id=h.session_id AND e.synth_generation=h.generation AND e.synth_context_sequence=h.context_sequence
                   AND e.synth_request_id IS NULL AND e.data IN ('Private event','Private sighting') AND e.people='' AND e.party='' AND e.location=''
                   AND e.utterance_id IS NULL AND e.gamets>0 FOR UPDATE OF e", [$row, $id])) {
            return ['status' => 'conflict'];
        }
        $deleted = $this->connection()->executeStatement(
            'DELETE FROM public.core_npc_editor_memory WHERE history_event_id=? AND actor_identity_id=?', [$id, $owner]
        );
        $left = (int) $this->connection()->fetchOne('SELECT count(*) FROM public.core_npc_editor_memory WHERE history_event_id=?', [$id]);
        if ($deleted !== 1 || $left !== count($copies) - 1) {
            throw new \UnexpectedValueException('Recipient count changed.');
        }
        if ($left > 0) {
            return ['removed' => 'recipient', 'remaining' => $left];
        }
        try {
            if ($this->connection()->executeStatement('DELETE FROM public.core_history_event WHERE id=?', [$id]) !== 1
                || $this->connection()->executeStatement('DELETE FROM public.core_context_event WHERE rowid=?', [$row]) !== 1) {
                throw new \UnexpectedValueException('Marker changed.');
            }
        } catch (Exception) {
            // The shared driver does not retain SQLSTATE. Abort before mapping a referenced marker to conflict.
            throw new \UnexpectedValueException('Marker deletion blocked.');
        }
        return ['removed' => 'event', 'remaining' => 0];
    }
}

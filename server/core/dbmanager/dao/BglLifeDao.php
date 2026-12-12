<?php

// Reads and writes core_bgl_run and core_bgl_entry, the inner life of Background Life NPCs (managers/BglManager), and copies
// their diary entries into core_memory.
//
// Visibility follows the saved history: a run or entry was written in one load (session, generation, newest context
// sequence then), and a reader sees it only when that load is in the ancestry of the reader's own load, at or before the
// context the ancestry passes through. The ancestry is the chain of `loaded_context` anchors every context carries, as
// NativeHistorySql walks it, in the reader's runtime lane only. Loading an earlier save so hides what was written after it,
// and playing on past that game time does not bring it back.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/** Background Life runs and what they wrote, read through the loaded save's ancestry. */
final class BglLifeDao
{
    use UsesEntityManager;

    /** The tags value that marks the core_memory copy of a diary entry; the entry id follows it. */
    public const MEMORY_COPY_TAG = 'Bgl-diary,';

    // A failed or invalid run holds its NPC back this long; this many in an hour hold it back for the rest of the hour.
    private const FAILURE_WAIT_MINUTES = 10;
    private const FAILURES_PER_HOUR = 3;

    /**
     * The load a reader is in: that session's active generation and its newest context of the playthrough, with the game
     * time and the player's name there. Without a session, the playthrough's newest load (an active session first). Null
     * when the playthrough has no context.
     *
     * @return array{session_id: string, generation: int, sequence: int, gamets: int, player: string, location: string}|null
     */
    public function load(?string $sessionId, string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT c.session_id, c.generation, c.snapshot_sequence, c.context_payload#>>'{world,game_time_ticks}' AS gamets,
                    COALESCE(c.context_payload#>>'{player,display_name}', '') AS player,
                    COALESCE(c.context_payload#>>'{world,location}', '') AS location
               FROM public.core_runtime_session r
               JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                AND c.playthrough_id = r.playthrough_id
              WHERE r.playthrough_id = :playthrough AND (CAST(:session AS text) IS NULL OR (r.session_id = :session AND r.state = 'active'))
              ORDER BY (r.state = 'active') DESC, c.received_at DESC, c.snapshot_sequence DESC LIMIT 1",
            ['playthrough' => $playthroughId, 'session' => $sessionId]
        );
        if (!is_array($row)) {
            return null;
        }
        $gamets = is_string($row['gamets']) && preg_match('/^[0-9]{1,18}$/D', $row['gamets']) === 1 ? (int) $row['gamets'] : 0;

        return ['session_id' => (string) $row['session_id'], 'generation' => (int) $row['generation'],
            'sequence' => (int) $row['snapshot_sequence'], 'gamets' => $gamets, 'player' => (string) $row['player'],
            'location' => (string) $row['location']];
    }

    /**
     * Enrolled NPCs whose inner life is due in this slot, oldest run first: no visible `done` run in $slot, the newest position
     * not near the player and not dead, and not held back after failed runs.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public function due(string $playthroughId, array $load, int $slot, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT e.npc_form_id, e.npc_plugin, e.npc_name, e.reason, p.interior, p.x, p.y,
                    p.cell_name, p.worldspace_name, p.location_name
               FROM public.core_bgl_enrollment e
               LEFT JOIN LATERAL (SELECT * FROM public.core_bgl_position q
                    WHERE q.playthrough_id = e.playthrough_id AND q.npc_form_id = e.npc_form_id ORDER BY q.id DESC LIMIT 1) p ON true
              WHERE e.playthrough_id = :playthrough AND e.state = 'enrolled'
                AND NOT COALESCE(p.loaded, false) AND NOT COALESCE(p.dead, false)
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_run r WHERE r.playthrough_id = e.playthrough_id
                     AND r.npc_form_id = e.npc_form_id AND r.slot = :slot AND r.status = 'done' AND " . self::visible('r') . ")
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_run f WHERE f.playthrough_id = e.playthrough_id
                     AND f.npc_form_id = e.npc_form_id AND f.status <> 'done'
                     AND f.created_at > now() - make_interval(mins => " . self::FAILURE_WAIT_MINUTES . "))
                AND (SELECT count(*) FROM public.core_bgl_run f WHERE f.playthrough_id = e.playthrough_id
                     AND f.npc_form_id = e.npc_form_id AND f.status <> 'done' AND f.created_at > now() - interval '1 hour')
                     < " . self::FAILURES_PER_HOUR . "
              ORDER BY (SELECT max(r.id) FROM public.core_bgl_run r WHERE r.playthrough_id = e.playthrough_id
                     AND r.npc_form_id = e.npc_form_id) NULLS FIRST, e.id
              LIMIT :limit",
            self::loadParameters($playthroughId, $load) + ['slot' => $slot, 'limit' => max(1, $limit)],
            ['slot' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
    }

    /** Runs started in the last real hour, over every playthrough: the hourly call budget. */
    public function runsLastHour(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_bgl_run WHERE created_at > now() - interval '1 hour'"
        );
    }

    /**
     * The NPC's visible entries of the given kinds, newest game time first.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<string> $kinds
     * @return list<array{id: int, kind: string, title: ?string, body: string, location_name: string, gamets: int}>
     */
    public function entries(string $playthroughId, string $npcFormId, array $load, array $kinds, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT x.id, x.kind, x.title, x.body, x.location_name, x.gamets FROM public.core_bgl_entry x
              WHERE x.playthrough_id = :playthrough AND x.npc_form_id = :npc AND x.kind = ANY(CAST(:kinds AS text[]))
                AND " . self::visible('x') . "
              ORDER BY x.gamets DESC, x.id DESC LIMIT :limit",
            self::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'kinds' => '{' . implode(',', $kinds) . '}',
                'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'kind' => (string) $row['kind'],
            'title' => $row['title'] === null ? null : (string) $row['title'], 'body' => (string) $row['body'],
            'location_name' => (string) $row['location_name'], 'gamets' => (int) $row['gamets']], $rows);
    }

    /**
     * The NPC's profile texts for its inner life: the profile bound to its actor in this playthrough, else an unbound
     * profile of the same name. Empty texts are left out.
     *
     * @return array<string, string>
     */
    public function profile(string $playthroughId, string $npcFormId, string $npcName): array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.core, n.npc_static_bio, n.personality, n.occupation, n.goals FROM public.core_npc n
               LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
              WHERE (a.playthrough_id = :playthrough AND a.game = 'fo4' AND upper(substr(a.full_form_id, 3)) = :hex)
                 OR (n.actor_identity_id IS NULL AND lower(n.npc_name) = lower(:name))
              ORDER BY (a.id IS NOT NULL) DESC, n.id LIMIT 1",
            ['playthrough' => $playthroughId, 'hex' => substr($npcFormId, 2), 'name' => $npcName]
        );

        return is_array($row) ? array_filter(array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $row),
            static fn (string $value): bool => $value !== '') : [];
    }

    /**
     * Stores one run and what it wrote, unless a `done` run of the same NPC and slot is already visible from that load.
     * Returns whether it was stored. Call inside the caller's transaction (the shared session refuses DBAL ones): its
     * advisory lock keeps two writers of one NPC apart.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{kind: string, title: ?string, recipient: ?string, body: string}> $entries
     */
    public function storeRun(string $playthroughId, string $npcFormId, string $npcName, array $load, int $slot,
        string $locationName, array $entries): bool
    {
        $connection = $this->connection();
        $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-life:' || ? || ':' || ?, 0))",
            [$playthroughId, $npcFormId]);
        $parameters = self::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'slot' => $slot];
        $types = ['slot' => ParameterType::INTEGER];
        $taken = $connection->fetchOne(
            self::lineage() . " SELECT 1 FROM public.core_bgl_run r WHERE r.playthrough_id = :playthrough AND r.npc_form_id = :npc
                AND r.slot = :slot AND r.status = 'done' AND " . self::visible('r'),
            $parameters, $types
        );
        if ($taken !== false) {
            return false;
        }
        $connection->executeStatement(
            "WITH run AS (
                INSERT INTO public.core_bgl_run (playthrough_id, npc_form_id, slot, gamets, session_id, generation, context_sequence, status)
                VALUES (:playthrough, :npc, :slot, :gamets, :lsession, :lgeneration, :lsequence, 'done') RETURNING id
             ) INSERT INTO public.core_bgl_entry (run_id, playthrough_id, npc_form_id, npc_name, kind, title, recipient, body,
                    location_name, gamets, session_id, generation, context_sequence)
               SELECT run.id, CAST(:playthrough AS text), CAST(:npc AS text), CAST(:name AS text), x.kind, x.title, x.recipient,
                    x.body, CAST(:location AS text), CAST(:gamets AS bigint), CAST(:lsession AS text), CAST(:lgeneration AS bigint),
                    CAST(:lsequence AS bigint)
                 FROM run CROSS JOIN jsonb_to_recordset(CAST(:entries AS jsonb)) AS x(kind text, title text, recipient text, body text)",
            $parameters + ['gamets' => $load['gamets'], 'name' => $npcName, 'location' => $locationName,
                'entries' => json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
            $types + ['gamets' => ParameterType::INTEGER]
        );

        return true;
    }

    /**
     * Records a run that wrote nothing: `invalid` (an unusable answer) or `failed` (no answer), with a fixed error code. It
     * counts toward the hourly budget and holds the NPC back.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function recordFailure(string $playthroughId, string $npcFormId, array $load, int $slot, string $status, string $error): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_bgl_run (playthrough_id, npc_form_id, slot, gamets, session_id, generation, context_sequence,
                status, error) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$playthroughId, $npcFormId, $slot, $load['gamets'], $load['session_id'], $load['generation'], $load['sequence'],
                $status, $error]
        );
    }

    /** How many diary entries have no core_memory copy yet (memory-sources worker). */
    public function countUncopiedDiaries(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_bgl_entry x WHERE x.kind = 'diary' AND " . self::uncopied()
        );
    }

    /**
     * Copies at most $limit diary entries, oldest first, into core_memory as diary rows of their author alone (as published
     * native diaries are copied), each once; returns how many were copied. Call inside the caller's transaction: its
     * advisory lock keeps two runs from copying an entry twice.
     */
    public function copyDiariesToMemory(int $limit): int
    {
        $this->connection()->executeQuery("SELECT pg_advisory_xact_lock(hashtext('synth.memory-sources.bgl-diary'))");

        return $this->connection()->executeStatement(
            "INSERT INTO public.core_memory (source_type, gamets, gamets_truncated, ts, topic, summary, tags, companions, location, sess, localts)
             SELECT 'diary', x.gamets, x.gamets, x.gamets::text, 'Background Life', x.body, '" . self::MEMORY_COPY_TAG . "' || x.id::text,
                    x.npc_name, x.location_name, 'bgl', extract(epoch FROM x.created_at)::bigint
               FROM public.core_bgl_entry x WHERE x.kind = 'diary' AND " . self::uncopied() . '
              ORDER BY x.id LIMIT ?',
            [max(1, $limit)],
            [ParameterType::INTEGER]
        );
    }

    // The entry has no core_memory copy yet.
    private static function uncopied(): string
    {
        return "NOT EXISTS (SELECT 1 FROM public.core_memory m WHERE m.source_type = 'diary' AND m.tags = '"
            . self::MEMORY_COPY_TAG . "' || x.id::text)";
    }

    /**
     * The ancestry of the reader's load as `bgl_lineage`: one row per context the chain passes through. Binds :lsession,
     * :lgeneration, :lsequence and :playthrough.
     */
    private static function lineage(): string
    {
        $anchor = static fn (string $field): string => "CASE WHEN n.context_payload->'loaded_context'->>'{$field}' ~ '^[1-9][0-9]{0,15}$'
            THEN (n.context_payload->'loaded_context'->>'{$field}')::bigint END";

        return "WITH RECURSIVE bgl_lineage AS (
            SELECT c.session_id, c.generation, c.snapshot_sequence, c.context_payload, r.runtime_variant, 1 AS depth
              FROM public.core_runtime_context c JOIN public.core_runtime_session r ON r.session_id = c.session_id
             WHERE c.session_id = :lsession AND c.generation = :lgeneration AND c.snapshot_sequence = :lsequence
               AND c.playthrough_id = :playthrough
            UNION ALL
            SELECT p.session_id, p.generation, p.snapshot_sequence, p.context_payload, n.runtime_variant, n.depth + 1
              FROM bgl_lineage n
              JOIN public.core_runtime_context p ON p.session_id = n.context_payload->'loaded_context'->>'session_id'
                   AND p.generation = ({$anchor('generation')}) AND p.snapshot_sequence = ({$anchor('context_sequence')})
                   AND p.playthrough_id = :playthrough
              JOIN public.core_runtime_session r ON r.session_id = p.session_id AND r.runtime_variant = n.runtime_variant
             WHERE n.depth < 64
        )";
    }

    // The row of alias $alias was written in a load of the reader's ancestry, at or before the context it passes through.
    private static function visible(string $alias): string
    {
        return "EXISTS (SELECT 1 FROM bgl_lineage l WHERE l.session_id = {$alias}.session_id AND l.generation = {$alias}.generation
            AND {$alias}.context_sequence <= l.snapshot_sequence)";
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, int|string>
     */
    private static function loadParameters(string $playthroughId, array $load): array
    {
        return ['playthrough' => $playthroughId, 'lsession' => $load['session_id'], 'lgeneration' => $load['generation'],
            'lsequence' => $load['sequence']];
    }
}

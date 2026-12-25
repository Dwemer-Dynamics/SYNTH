<?php

// Reads and writes core_bgl_run and core_bgl_entry, the inner life of Background Life NPCs (managers/BglManager), the courier
// receipts of their letters (core_bgl_letter_delivery) and the player's letters to them (core_bgl_player_letter), and copies
// their diary entries into core_memory. It also keeps the roster page's Run now requests (core_bgl_run_request), which are
// real-time requests, not saved history: the run that serves one claims it.
//
// Visibility follows the saved history: a run or entry was written in one load (session, generation, newest context
// sequence then), and a reader sees it only when that load is in the ancestry of the reader's own load, at or before the
// context the ancestry passes through. Use the frozen history parent or the natural saved context, as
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
     * Enrolled NPCs whose inner life is due in this slot, oldest run first: no visible `done` run in $slot of $schedule (the
     * two schedules count their slots apart, as CHIM 4's), the newest position not near the player and not dead, and not held
     * back after failed runs.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public function due(string $playthroughId, array $load, int $slot, int $limit, string $schedule = 'standard'): array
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
                     AND r.npc_form_id = e.npc_form_id AND r.slot = CAST(:slot AS bigint) AND r.schedule = :schedule AND r.status = 'done' AND " . self::visible('r') . ")
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_run f WHERE f.playthrough_id = e.playthrough_id
                     AND f.npc_form_id = e.npc_form_id AND f.status <> 'done'
                     AND f.created_at > now() - make_interval(mins => " . self::FAILURE_WAIT_MINUTES . "))
                AND (SELECT count(*) FROM public.core_bgl_run f WHERE f.playthrough_id = e.playthrough_id
                     AND f.npc_form_id = e.npc_form_id AND f.status <> 'done' AND f.created_at > now() - interval '1 hour')
                     < " . self::FAILURES_PER_HOUR . "
              ORDER BY (SELECT max(r.id) FROM public.core_bgl_run r WHERE r.playthrough_id = e.playthrough_id
                     AND r.npc_form_id = e.npc_form_id) NULLS FIRST, e.id
              LIMIT :limit",
            self::loadParameters($playthroughId, $load) + ['slot' => (string) $slot, 'schedule' => $schedule, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );
    }

    /**
     * The oldest waiting Run now request of the playthrough whose NPC is still enrolled and not dead, as a due() row with its
     * request_id. Neither the slot nor the player's presence nor a past failure holds it back; null when none waits.
     *
     * @return array<string, mixed>|null
     */
    public function requestedRun(string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT q.request_id, e.npc_form_id, e.npc_plugin, e.npc_name, e.reason, p.interior, p.x, p.y,
                    p.cell_name, p.worldspace_name, p.location_name
               FROM public.core_bgl_run_request q
               JOIN public.core_bgl_enrollment e ON e.playthrough_id = q.playthrough_id AND e.npc_form_id = q.npc_form_id
                    AND lower(e.npc_plugin) = lower(q.npc_plugin) AND e.state = 'enrolled'
               LEFT JOIN LATERAL (SELECT * FROM public.core_bgl_position s
                    WHERE s.playthrough_id = e.playthrough_id AND s.npc_form_id = e.npc_form_id ORDER BY s.id DESC LIMIT 1) p ON true
              WHERE q.playthrough_id = :playthrough AND q.claimed_at IS NULL AND NOT COALESCE(p.dead, false)
              ORDER BY q.request_id LIMIT 1",
            ['playthrough' => $playthroughId]
        );
        if (!is_array($row)) {
            return null;
        }
        $row['request_id'] = (int) $row['request_id'];

        return $row;
    }

    /**
     * Queues a Run now of an enrolled NPC; a request of that NPC still waiting is answered instead.
     *
     * @return array{request_id: int, created: bool}
     */
    public function requestRun(string $playthroughId, string $npcFormId, string $npcPlugin): array
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $npcFormId, $npcPlugin): array {
            $created = $connection->fetchOne(
                'INSERT INTO public.core_bgl_run_request (playthrough_id, npc_form_id, npc_plugin) VALUES (?, ?, ?)
                 ON CONFLICT (playthrough_id, npc_form_id, npc_plugin) WHERE claimed_at IS NULL DO NOTHING RETURNING request_id',
                [$playthroughId, $npcFormId, $npcPlugin]
            );
            if ($created !== false) {
                return ['request_id' => (int) $created, 'created' => true];
            }
            $waiting = $connection->fetchOne(
                'SELECT request_id FROM public.core_bgl_run_request
                  WHERE playthrough_id = ? AND npc_form_id = ? AND npc_plugin = ? AND claimed_at IS NULL',
                [$playthroughId, $npcFormId, $npcPlugin]
            );

            return ['request_id' => (int) $waiting, 'created' => false];
        });
    }

    /**
     * The NPCs of the playthrough with a Run now request waiting, as form ids.
     *
     * @return list<string>
     */
    public function waitingRunRequests(string $playthroughId): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT npc_form_id FROM public.core_bgl_run_request WHERE playthrough_id = ? AND claimed_at IS NULL',
            [$playthroughId]
        ));
    }

    /**
     * Each NPC's newest run visible from the load: its status, error, game time and whether a Run now request started it.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, array{status: string, error: ?string, gamets: int, manual: bool}> by form id
     */
    public function lastRuns(string $playthroughId, array $load): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT DISTINCT ON (r.npc_form_id) r.npc_form_id, r.status, r.error, r.gamets,
                    EXISTS (SELECT 1 FROM public.core_bgl_run_request q WHERE q.run_id = r.id) AS manual
               FROM public.core_bgl_run r
              WHERE r.playthrough_id = :playthrough AND " . self::visible('r') . '
              ORDER BY r.npc_form_id, r.gamets DESC, r.id DESC',
            self::loadParameters($playthroughId, $load)
        );
        $runs = [];
        foreach ($rows as $row) {
            $runs[(string) $row['npc_form_id']] = [
                'status' => (string) $row['status'],
                'error' => $row['error'] === null ? null : (string) $row['error'],
                'gamets' => (int) $row['gamets'],
                'manual' => self::flag($row['manual']),
            ];
        }

        return $runs;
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
     * The NPC's own recent conversation history at a load, newest $limit rows, oldest first: the lines its dialogue history shows
     * (the player's input, delivered lines of others and its own, first-observed background lines; SaveDao::conversationRows),
     * read through the saved ancestry with its insertion-time visibility, so an abandoned branch stays hidden. Lines without a
     * speaker identity (narrator, talking objects) are left out. Empty when the NPC has no actor identity in the playthrough.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{type: string, data: string, gamets: ?int}>
     */
    public function recentHistory(string $playthroughId, string $npcFormId, string $npcPlugin, array $load, int $limit): array
    {
        $reader = $this->connection()->fetchOne(
            "SELECT id FROM public.core_actor_identity WHERE game = 'fo4' AND upper(full_form_id) = upper(:form)
                AND lower(origin_plugin) = lower(:plugin) AND playthrough_id = :playthrough",
            ['form' => $npcFormId, 'plugin' => $npcPlugin, 'playthrough' => $playthroughId]
        );
        if ($reader === false) {
            return [];
        }
        // The delivered states are SaveState::CONTEXT_STATES.
        $rows = $this->connection()->fetchAllAssociative(
            JsonbOperatorSql::plain(NativeHistorySql::boundReaderHistory()) . "
             SELECT type, data, gamets FROM native_history
              WHERE (type = 'inputtext' AND speaker_identity_id = reader_player_id)
                 OR (type = 'chat' AND speaker_identity_id IS NOT NULL AND speaker_identity_id <> reader_player_id
                     AND delivery_state IN ('spoken', 'presented', 'interrupted'))
                 OR (type = 'backgroundchat' AND witness_basis = 'first_observed' AND speaker_identity_id IS NOT NULL
                     AND speaker_identity_id <> reader_player_id)
              ORDER BY history_event_id DESC LIMIT " . max(1, $limit),
            ['hsession' => $load['session_id'], 'hgeneration' => $load['generation'], 'hsequence' => $load['sequence'],
                'hplaythrough' => $playthroughId, 'hreader' => (int) $reader]
        );

        return array_reverse(array_map(static fn (array $row): array => ['type' => (string) $row['type'],
            'data' => (string) $row['data'], 'gamets' => $row['gamets'] === null ? null : (int) $row['gamets']], $rows));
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
            "SELECT n.core, n.npc_static_bio, n.personality, n.occupation, n.goals, n.worldknowledge_tags,
                    n.actor_identity_id::text AS actor_identity_id,
                    json_build_object('baseid', n.extended_data->'baseid',
                                      'base_origin_plugin', n.extended_data->'base_origin_plugin')::text AS extended_data
               FROM public.core_npc n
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
     * Stores one run and what it wrote, unless a `done` run of the same NPC, slot and schedule is already visible from that load.
     * A run for a Run now request ($requestId) instead needs that request still waiting, and claims it with the run.
     * Returns the new run's id, or null when it was not stored. The player's letters $readLetterIds to this NPC are marked read by the run. Call inside the
     * caller's transaction (the shared session refuses DBAL ones): its advisory lock keeps two writers of one NPC apart.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{kind: string, title: ?string, recipient: ?string, body: string}> $entries
     * @param list<int> $readLetterIds
     */
    public function storeRun(string $playthroughId, string $npcFormId, string $npcName, array $load, int $slot,
        string $locationName, array $entries, array $readLetterIds = [], ?int $requestId = null, string $schedule = 'standard'): ?int
    {
        $connection = $this->connection();
        $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-life:' || ? || ':' || ?, 0))",
            [$playthroughId, $npcFormId]);
        $parameters = self::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'slot' => (string) $slot, 'schedule' => $schedule];
        $taken = $requestId !== null
            ? $connection->fetchOne('SELECT 1 FROM public.core_bgl_run_request WHERE request_id = CAST(? AS bigint) AND claimed_at IS NOT NULL',
                [(string) $requestId])
            : $connection->fetchOne(
                self::lineage() . " SELECT 1 FROM public.core_bgl_run r WHERE r.playthrough_id = :playthrough AND r.npc_form_id = :npc
                    AND r.slot = CAST(:slot AS bigint) AND r.schedule = :schedule AND r.status = 'done' AND " . self::visible('r'),
                $parameters
            );
        if ($taken !== false) {
            return null;
        }
        $runId = $connection->fetchOne(
            "WITH run AS (
                INSERT INTO public.core_bgl_run (playthrough_id, npc_form_id, slot, schedule, gamets, session_id, generation,
                    context_sequence, status)
                VALUES (:playthrough, :npc, CAST(:slot AS bigint), :schedule, CAST(:gamets AS bigint), :lsession, CAST(:lgeneration AS bigint), CAST(:lsequence AS bigint), 'done') RETURNING id
             ), letters AS (
                UPDATE public.core_bgl_player_letter l SET read_run_id = run.id FROM run
                 WHERE l.id = ANY(CAST(:read AS bigint[])) AND l.playthrough_id = :playthrough AND l.npc_form_id = :npc
             ), claim AS (
                UPDATE public.core_bgl_run_request q SET claimed_at = now(), run_id = run.id FROM run
                 WHERE q.request_id = CAST(:request AS bigint) AND q.claimed_at IS NULL
             ), entries AS (
                INSERT INTO public.core_bgl_entry (run_id, playthrough_id, npc_form_id, npc_name, kind, title, recipient, body,
                    location_name, gamets, session_id, generation, context_sequence)
                SELECT run.id, CAST(:playthrough AS text), CAST(:npc AS text), CAST(:name AS text), x.kind, x.title, x.recipient,
                    x.body, CAST(:location AS text), CAST(:gamets AS bigint), CAST(:lsession AS text), CAST(:lgeneration AS bigint),
                    CAST(:lsequence AS bigint)
                  FROM run CROSS JOIN jsonb_to_recordset(CAST(:entries AS jsonb)) AS x(kind text, title text, recipient text, body text)
             ) SELECT id FROM run",
            $parameters + ['gamets' => (string) $load['gamets'], 'name' => $npcName, 'location' => $locationName,
                'entries' => json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'read' => '{' . implode(',', array_map('intval', $readLetterIds)) . '}', 'request' => $requestId === null ? null : (string) $requestId]
        );

        return $runId === false ? null : (int) $runId;
    }

    /**
     * Records a run that wrote nothing: `invalid` (an unusable answer) or `failed` (no answer), with a fixed error code. It
     * counts toward the hourly budget and holds the NPC back. A Run now request it answered ($requestId) is claimed by it, so
     * it is never tried again. One statement, so it needs no transaction.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function recordFailure(string $playthroughId, string $npcFormId, array $load, int $slot, string $status, string $error,
        ?int $requestId = null, string $schedule = 'standard'): void
    {
        $this->connection()->executeStatement(
            'WITH run AS (
                INSERT INTO public.core_bgl_run (playthrough_id, npc_form_id, slot, schedule, gamets, session_id, generation,
                    context_sequence, status, error) VALUES (?, ?, CAST(? AS bigint), ?, CAST(? AS bigint), ?, CAST(? AS bigint), CAST(? AS bigint), ?, ?) RETURNING id
             ) UPDATE public.core_bgl_run_request q SET claimed_at = now(), run_id = run.id FROM run
                WHERE q.request_id = CAST(? AS bigint) AND q.claimed_at IS NULL',
            [$playthroughId, $npcFormId, (string) $slot, $schedule, (string) $load['gamets'], $load['session_id'], (string) $load['generation'], (string) $load['sequence'],
                $status, $error, $requestId === null ? null : (string) $requestId]
        );
    }

    /**
     * Letters NPCs wrote to the player that the courier may carry now: visible from the load, written at least $travel game
     * time before $now and at most $maxAge before it, and not read yet. Oldest first, with whether a visible `delivered`
     * receipt exists.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, npc_form_id: string, npc_name: string, title: string, body: string, gamets: int, delivered: bool}>
     */
    public function lettersToDeliver(string $playthroughId, array $load, int $now, int $travel, int $maxAge, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT x.id, x.npc_form_id, x.npc_name, x.title, x.body, x.gamets,
                    EXISTS (SELECT 1 FROM public.core_bgl_letter_delivery d WHERE d.entry_id = x.id AND d.state = 'delivered'
                         AND " . self::visible('d') . ") AS delivered
               FROM public.core_bgl_entry x
              WHERE x.playthrough_id = :playthrough AND x.kind = 'letter' AND x.recipient = 'player' AND " . self::visible('x') . "
                AND x.gamets <= CAST(:ready AS bigint) AND x.gamets >= CAST(:oldest AS bigint)
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_letter_delivery d WHERE d.entry_id = x.id AND d.state = 'read'
                     AND " . self::visible('d') . ")
              ORDER BY x.gamets, x.id LIMIT :limit",
            self::loadParameters($playthroughId, $load) + ['ready' => (string) ($now - $travel), 'oldest' => (string) ($now - $maxAge), 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'npc_form_id' => (string) $row['npc_form_id'],
            'npc_name' => (string) $row['npc_name'], 'title' => (string) $row['title'], 'body' => (string) $row['body'],
            'gamets' => (int) $row['gamets'], 'delivered' => self::flag($row['delivered'])], $rows);
    }

    /**
     * Stores a courier receipt (`delivered` or `read`) of one letter in the load, unless the same receipt is visible from it
     * already. One statement, so it needs no transaction.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function recordDelivery(string $playthroughId, int $entryId, string $state, array $load): void
    {
        $this->connection()->executeStatement(
            self::lineage() . "
             INSERT INTO public.core_bgl_letter_delivery (entry_id, playthrough_id, state, gamets, session_id, generation, context_sequence)
             SELECT CAST(:entry AS bigint), CAST(:playthrough AS text), CAST(:state AS text), CAST(:gamets AS bigint),
                    CAST(:lsession AS text), CAST(:lgeneration AS bigint), CAST(:lsequence AS bigint)
              WHERE NOT EXISTS (SELECT 1 FROM public.core_bgl_letter_delivery d WHERE d.entry_id = CAST(:entry AS bigint)
                    AND d.state = CAST(:state AS text) AND " . self::visible('d') . ')',
            self::loadParameters($playthroughId, $load) + ['entry' => (string) $entryId, 'state' => $state, 'gamets' => (string) $load['gamets']]
        );
    }

    /**
     * The courier state of each given letter as the load sees it: `read`, `delivered`, or absent when neither receipt is
     * visible.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<int> $entryIds
     * @return array<int, string>
     */
    public function deliveryStates(string $playthroughId, array $load, array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT d.entry_id, bool_or(d.state = 'read') AS read FROM public.core_bgl_letter_delivery d
              WHERE d.playthrough_id = :playthrough AND d.entry_id = ANY(CAST(:ids AS bigint[])) AND " . self::visible('d') . '
              GROUP BY d.entry_id',
            self::loadParameters($playthroughId, $load) + ['ids' => '{' . implode(',', array_map('intval', $entryIds)) . '}']
        );
        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['entry_id']] = self::flag($row['read']) ? 'read' : 'delivered';
        }

        return $states;
    }

    /**
     * Stores a letter from the player to a roster NPC, arriving at $arrives, unless a letter of the player to that NPC that
     * the NPC has not read is visible from the load. With a $fee the letter leaves only once the courier's fee is settled
     * (postage()). Returns the new id, or null when one is still waiting.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function writePlayerLetter(string $playthroughId, string $npcFormId, string $npcName, string $body, array $load,
        int $arrives, int $fee = 0): ?int
    {
        $connection = $this->connection();

        return $this->inTransaction(function () use ($connection, $playthroughId, $npcFormId, $npcName, $body, $load, $arrives, $fee): ?int {
            $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-letter:' || ? || ':' || ?, 0))",
                [$playthroughId, $npcFormId]);
            foreach ($this->playerLetters($playthroughId, $npcFormId, $load, 5) as $letter) {
                if (!$letter['read'] && $letter['postage'] !== 'not_sent') {
                    return null;
                }
            }
            $id = $connection->fetchOne(
                'INSERT INTO public.core_bgl_player_letter (playthrough_id, npc_form_id, npc_name, body, gamets, arrives_gamets,
                    fee, session_id, generation, context_sequence) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$playthroughId, $npcFormId, $npcName, $body, $load['gamets'], $arrives, $fee, $load['session_id'],
                    $load['generation'], $load['sequence']]
            );

            return $id === false ? null : (int) $id;
        });
    }

    /**
     * The player's letters to one NPC visible from the load, newest first, each with whether a visible run of the NPC read it,
     * where its fee stands and when it arrives (postage()).
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, body: string, gamets: int, arrives_gamets: int, postage: string, read: bool}>
     */
    public function playerLetters(string $playthroughId, string $npcFormId, array $load, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT mail.id, mail.body, mail.gamets, postage.state AS postage, postage.arrives_gamets,
                    EXISTS (SELECT 1 FROM public.core_bgl_run r WHERE r.id = mail.read_run_id AND " . self::visible('r') . ") AS read
               FROM public.core_bgl_player_letter mail " . self::postage('mail') . "
              WHERE mail.playthrough_id = :playthrough AND mail.npc_form_id = :npc AND " . self::visible('mail') . '
              ORDER BY mail.gamets DESC, mail.id DESC LIMIT :limit',
            self::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'body' => (string) $row['body'],
            'gamets' => (int) $row['gamets'], 'arrives_gamets' => (int) $row['arrives_gamets'], 'postage' => (string) $row['postage'],
            'read' => self::flag($row['read'])], $rows);
    }

    /**
     * How many letters the player sent to any NPC since game time $from, visible from the load; those the player would not pay
     * the courier for do not count.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     */
    public function countPlayerLetters(string $playthroughId, array $load, int $from): int
    {
        return (int) $this->connection()->fetchOne(
            self::lineage() . " SELECT count(*) FROM public.core_bgl_player_letter mail " . self::postage('mail') . "
              WHERE mail.playthrough_id = :playthrough AND mail.gamets >= CAST(:from AS bigint) AND postage.state <> 'not_sent' AND "
                . self::visible('mail'),
            self::loadParameters($playthroughId, $load) + ['from' => (string) $from]
        );
    }

    /**
     * The player's letters whose courier fee is not settled as the load sees it, oldest first. `asked` is how many real seconds
     * ago the game of this very load was asked for it, null when it was not; `asked_elsewhere` says another load was asked and
     * its answer never came.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, npc_name: string, fee: int, asked: ?int, asked_elsewhere: bool}>
     */
    public function unpaidLetters(string $playthroughId, array $load, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT mail.id, mail.npc_name, mail.fee, asked.seconds, COALESCE(asked.elsewhere, false) AS elsewhere
               FROM public.core_bgl_player_letter mail " . self::postage('mail') . "
               CROSS JOIN LATERAL (
                   SELECT CAST(floor(extract(epoch FROM now() - min(f.created_at)
                              FILTER (WHERE f.session_id = :lsession AND f.generation = :lgeneration))) AS bigint) AS seconds,
                          bool_or(f.session_id <> :lsession OR f.generation <> :lgeneration) AS elsewhere
                     FROM public.core_bgl_letter_fee f
                    WHERE f.letter_id = mail.id AND f.state = 'asked' AND " . self::visible('f') . "
               ) asked
              WHERE mail.playthrough_id = :playthrough AND postage.state = 'courier' AND " . self::visible('mail') . '
              ORDER BY mail.id LIMIT :limit',
            self::loadParameters($playthroughId, $load) + ['limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'npc_name' => (string) $row['npc_name'],
            'fee' => (int) $row['fee'], 'asked' => $row['seconds'] === null ? null : max(0, (int) $row['seconds']),
            'asked_elsewhere' => self::flag($row['elsewhere'])], $rows);
    }

    /**
     * Stores a step of one letter's courier fee in the load: `asked` before the game is asked, then once how it ended (`paid`,
     * `free` or `declined`). A step already visible from the load is not stored again, and a settled fee never changes. One
     * statement, so it needs no transaction.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function recordFee(string $playthroughId, int $letterId, string $state, int $caps, array $load): void
    {
        $this->connection()->executeStatement(
            self::lineage() . "
             INSERT INTO public.core_bgl_letter_fee (letter_id, playthrough_id, state, caps, gamets, session_id, generation,
                    context_sequence)
             SELECT CAST(:letter AS bigint), CAST(:playthrough AS text), CAST(:state AS text), CAST(:caps AS integer),
                    CAST(:gamets AS bigint), CAST(:lsession AS text), CAST(:lgeneration AS bigint), CAST(:lsequence AS bigint)
              WHERE NOT EXISTS (SELECT 1 FROM public.core_bgl_letter_fee f WHERE f.letter_id = CAST(:letter AS bigint)
                    AND (f.state <> 'asked' OR CAST(:state AS text) = 'asked') AND " . self::visible('f') . ')',
            self::loadParameters($playthroughId, $load) + ['letter' => (string) $letterId, 'state' => $state, 'caps' => $caps,
                'gamets' => (string) $load['gamets']],
            ['caps' => ParameterType::INTEGER]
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
     * :lgeneration, :lsequence and :playthrough. Shared with BglEncounterDao, as are visible() and loadParameters().
     */
    public static function lineage(): string
    {
        return self::lineageFrom("
            SELECT c.session_id, c.generation, c.snapshot_sequence, c.context_payload, c.history_parent, r.runtime_variant, 1 AS depth
              FROM public.core_runtime_context c JOIN public.core_runtime_session r ON r.session_id = c.session_id
             WHERE c.session_id = :lsession AND c.generation = :lgeneration AND c.snapshot_sequence = :lsequence
               AND c.playthrough_id = :playthrough");
    }

    // Resolve ownership before joining snapshots. A second active session with no context is still ambiguous.
    private static function activeMapContext(): string
    {
        return "SELECT c.session_id, c.generation, c.snapshot_sequence, c.context_payload, c.history_parent, r.runtime_variant, 1 AS depth
                  FROM public.core_runtime_session r
                  JOIN public.core_runtime_context c ON c.session_id = r.session_id AND c.generation = r.active_generation
                       AND c.playthrough_id = r.playthrough_id
                 WHERE r.session_id = (SELECT min(session_id) FROM public.core_runtime_session
                                        WHERE playthrough_id = :playthrough AND state = 'active' HAVING count(*) = 1)
                   AND r.runtime_variant = 'flat'
                 ORDER BY c.snapshot_sequence DESC LIMIT 1";
    }

    /** @return array<string, mixed>|null */
    public function mapWorld(string $playthroughId): ?array
    {
        $value = $this->connection()->fetchOne(
            "SELECT context_payload->'world' FROM (" . self::activeMapContext() . ") current_load",
            ['playthrough' => $playthroughId]
        );
        $world = is_string($value) ? json_decode($value, true) : null;

        return is_array($world) ? $world : null;
    }

    /** Only player observations through each load's exact anchor, including the current generation. */
    public function playerLocationRefs(string $playthroughId): array
    {
        return $this->connection()->fetchAllAssociative(
            self::lineageFrom(self::activeMapContext()) . "
             SELECT DISTINCT c.context_payload#>>'{world,location_ref,form_id}' AS form_id,
                    c.context_payload#>>'{world,location_ref,origin_plugin}' AS origin_plugin
               FROM bgl_lineage l
               JOIN public.core_runtime_context c ON c.session_id = l.session_id AND c.generation = l.generation
                    AND c.snapshot_sequence <= l.snapshot_sequence
              WHERE c.playthrough_id = :playthrough
                AND jsonb_typeof(c.context_payload#>'{world,location_ref,form_id}') = 'string'
                AND jsonb_typeof(c.context_payload#>'{world,location_ref,origin_plugin}') = 'string'",
            ['playthrough' => $playthroughId]
        );
    }

    // Both readers walk the same bounded chain. The map resolves its root in the same statement as its observations.
    private static function lineageFrom(string $root): string
    {
        $anchor = static fn (string $field): string => "CASE WHEN COALESCE(n.history_parent, n.context_payload->'loaded_context')->>'{$field}' ~ '^[1-9][0-9]{0,15}$'
            THEN (COALESCE(n.history_parent, n.context_payload->'loaded_context')->>'{$field}')::bigint END";

        return "WITH RECURSIVE bgl_lineage AS (
            ($root)
            UNION ALL
            SELECT p.session_id, p.generation, p.snapshot_sequence, p.context_payload, p.history_parent, n.runtime_variant, n.depth + 1
              FROM bgl_lineage n
              JOIN public.core_runtime_context p ON p.session_id = COALESCE(n.history_parent, n.context_payload->'loaded_context')->>'session_id'
                   AND p.generation = ({$anchor('generation')}) AND p.snapshot_sequence = ({$anchor('context_sequence')})
                   AND p.playthrough_id = :playthrough
              JOIN public.core_runtime_session r ON r.session_id = p.session_id AND r.runtime_variant = n.runtime_variant
             WHERE n.depth < 64
        )";
    }

    // The row of alias $alias was written in a load of the reader's ancestry, at or before the context it passes through.
    public static function visible(string $alias): string
    {
        return "EXISTS (SELECT 1 FROM bgl_lineage l WHERE l.session_id = {$alias}.session_id AND l.generation = {$alias}.generation
            AND {$alias}.context_sequence <= l.snapshot_sequence)";
    }

    /**
     * A join that adds `postage.state` and `postage.arrives_gamets` to a player letter $alias read with lineage(): `sent` for a
     * free letter or one whose fee is settled, which then travels from that moment; `courier` while the fee is open;
     * `not_sent` when the player told the courier no.
     */
    public static function postage(string $alias): string
    {
        return "CROSS JOIN LATERAL (
                   SELECT CASE WHEN {$alias}.fee = 0 OR settled.state IN ('paid', 'free') THEN 'sent'
                               WHEN settled.state = 'declined' THEN 'not_sent' ELSE 'courier' END AS state,
                          {$alias}.arrives_gamets + CASE WHEN {$alias}.fee > 0 AND settled.gamets > {$alias}.gamets
                               THEN settled.gamets - {$alias}.gamets ELSE 0 END AS arrives_gamets
                     FROM (SELECT 1) one LEFT JOIN LATERAL (
                         SELECT f.state, f.gamets FROM public.core_bgl_letter_fee f
                          WHERE f.letter_id = {$alias}.id AND f.state <> 'asked' AND " . self::visible('f') . "
                          ORDER BY f.id LIMIT 1) settled ON true
               ) postage";
    }

    /** A boolean column as either PostgreSQL driver returns it. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }

    /**
     * Bodies of player letters sent to one NPC since $sinceGamets (excluding declined courier letters), newest first.
     * Used to pick up destination place names mentioned in recent player letters (PlaceNameMatcher).
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<string>
     */
    public function recentPlayerLetterTexts(string $playthroughId, string $npcFormId, array $load, int $sinceGamets, int $limit = 10): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            self::lineage() . "
             SELECT mail.body
               FROM public.core_bgl_player_letter mail " . self::postage('mail') . "
              WHERE mail.playthrough_id = :playthrough AND mail.npc_form_id = :npc
                AND mail.gamets >= CAST(:since AS bigint) AND postage.state <> 'not_sent'
                AND " . self::visible('mail') . '
              ORDER BY mail.gamets DESC, mail.id DESC LIMIT :limit',
            self::loadParameters($playthroughId, $load) + ['npc' => $npcFormId, 'since' => (string) $sinceGamets, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_values(array_filter(array_map('strval', $rows), static fn (string $text): bool => trim($text) !== ''));
    }

    /**
     * Known Fallout 4 location names for a playthrough (location catalog, player-marked places, and tracked BGL positions),
     * used as canonical targets for PlaceNameMatcher.
     *
     * @return list<string>
     */
    public function knownLocationNames(string $playthroughId, int $limit = 250): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            "SELECT name FROM (
                SELECT DISTINCT name FROM public.core_location_place WHERE playthrough_id = :playthrough AND btrim(name) <> ''
                UNION
                SELECT DISTINCT location_name AS name FROM public.core_bgl_position WHERE playthrough_id = :playthrough AND COALESCE(btrim(location_name), '') <> ''
                UNION
                SELECT DISTINCT name FROM public.core_location WHERE COALESCE(btrim(name), '') <> ''
             ) places
             ORDER BY name
             LIMIT :limit",
            ['playthrough' => $playthroughId, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER]
        );

        return array_values(array_filter(array_map('strval', $rows), static fn (string $name): bool => trim($name) !== ''));
    }

    /**
     * The player's current place context at $load (location, cell, worldspace, interior, ancestry chain), or null.
     *
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{location: string, cell: string, worldspace: string, interior: bool, ancestry: list<string>}|null
     */
    public function playerContextPlace(string $playthroughId, array $load): ?array
    {
        $raw = $this->connection()->fetchOne(
            "SELECT context_payload->'world' FROM public.core_runtime_context
              WHERE session_id = :lsession AND generation = CAST(:lgeneration AS bigint)
                AND snapshot_sequence = CAST(:lsequence AS bigint) AND playthrough_id = :playthrough
              LIMIT 1",
            self::loadParameters($playthroughId, $load)
        );
        $world = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($world)) {
            return null;
        }
        $ancestry = [];
        $chain = $world['location_ancestry']['chain'] ?? null;
        if (is_array($chain)) {
            foreach ($chain as $node) {
                $display = is_array($node) && is_string($node['display_name'] ?? null) ? trim($node['display_name']) : '';
                if ($display !== '') {
                    $ancestry[] = $display;
                }
            }
        }

        return [
            'location' => trim((string) ($world['location'] ?? '')),
            'cell' => trim((string) ($world['cell'] ?? '')),
            'worldspace' => trim((string) ($world['worldspace'] ?? '')),
            'interior' => ($world['interior'] ?? false) === true,
            'ancestry' => $ancestry,
        ];
    }

    /**
     * Records a private Background Life context event (`bgl.travel`, `bgl.diary`, `bgl.trade`) in public.core_context_event.
     * Visible only to the listed $people (stored in `|Name|` pipe notation). Optional $dedupe key/value pairs skip duplicates.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<string> $people
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $dedupe
     */
    public function recordBglContextEvent(string $playthroughId, array $load, string $type, string $data, array $people,
        string $location, array $metadata = [], array $dedupe = [], array $altDedupe = []): bool
    {
        $cleanPeople = array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => trim(str_replace('|', '', $name)),
            $people
        ), static fn (string $name): bool => $name !== '')));
        $data = trim($data);
        if ($cleanPeople === [] || $data === '') {
            return false;
        }
        $peopleText = '|' . implode('|', $cleanPeople) . '|';
        $metaJson = json_encode($metadata === [] ? (object) [] : $metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $now = time();
        $params = [
            'type' => $type,
            'data' => $data,
            'playthrough' => $playthroughId,
            'gamets' => (string) $load['gamets'],
            'now' => (string) $now,
            'people' => $peopleText,
            'location' => mb_substr(trim($location), 0, 255, 'UTF-8'),
            'session' => (string) $load['session_id'],
            'generation' => (string) $load['generation'],
            'sequence' => (string) $load['sequence'],
            'meta' => $metaJson,
        ];
        if ($dedupe !== [] || $altDedupe !== []) {
            $clauses = [];
            $extraParams = [];
            if ($dedupe !== []) {
                $clauses[] = 'e.context_metadata @> CAST(:dedupe AS jsonb)';
                $extraParams['dedupe'] = json_encode($dedupe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            if ($altDedupe !== []) {
                $clauses[] = 'e.context_metadata @> CAST(:alt_dedupe AS jsonb)';
                $extraParams['alt_dedupe'] = json_encode($altDedupe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            $affected = $this->connection()->executeStatement(
                "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                    synth_session_id, synth_generation, synth_context_sequence, context_metadata)
                 SELECT CAST(:type AS varchar(128)), CAST(:data AS text), CAST(:playthrough AS varchar(1024)), CAST(:gamets AS bigint),
                        CAST(:now AS bigint), CAST(:now AS bigint), CAST(:people AS text), CAST(:location AS text), '[]', 'received',
                        CAST(:session AS text), CAST(:generation AS bigint), CAST(:sequence AS bigint), CAST(:meta AS jsonb)
                  WHERE NOT EXISTS (
                      SELECT 1 FROM public.core_context_event e
                       WHERE e.sess = CAST(:playthrough AS varchar(1024))
                         AND e.type = CAST(:type AS varchar(128))
                         AND (" . implode(' OR ', $clauses) . ")
                  )",
                $params + $extraParams
            );

            return $affected > 0;
        }

        $affected = $this->connection()->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                synth_session_id, synth_generation, synth_context_sequence, context_metadata)
             VALUES (CAST(:type AS varchar(128)), CAST(:data AS text), CAST(:playthrough AS varchar(1024)), CAST(:gamets AS bigint),
                CAST(:now AS bigint), CAST(:now AS bigint), CAST(:people AS text), CAST(:location AS text), '[]', 'received',
                CAST(:session AS text), CAST(:generation AS bigint), CAST(:sequence AS bigint), CAST(:meta AS jsonb))",
            $params
        );

        return $affected > 0;
    }

    /**
     * Playthroughs that have settled Background Life merchant deals in core_bgl_activity (for bgl-trade-backfill.php --all).
     *
     * @return list<string>
     */
    public function playthroughsWithMerchantDeals(): array
    {
        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT playthrough_id FROM public.core_bgl_activity
              WHERE action IN ('buy', 'sell') AND status = 'done' AND other_form_id IS NOT NULL
              ORDER BY playthrough_id"
        ));
    }

    /**
     * Settled Background Life merchant deals for one playthrough that do not yet have a bgl.trade event (for backfill).
     *
     * @return list<array<string, mixed>>
     */
    public function settledMerchantDealsMissingEvents(string $playthroughId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT a.id, a.run_id, a.playthrough_id, a.npc_form_id, a.npc_name, a.action, a.status, a.refusal,
                    a.place_name, a.other_form_id, a.other_name, a.goods, a.goods_count, a.caps, a.reason,
                    a.gamets, a.session_id, a.generation, a.context_sequence
               FROM public.core_bgl_activity a
              WHERE a.playthrough_id = :playthrough
                AND a.action IN ('buy', 'sell')
                AND a.status = 'done'
                AND a.other_form_id IS NOT NULL
                AND a.other_name IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM public.core_context_event e
                     WHERE e.sess = a.playthrough_id
                       AND e.type = 'bgl.trade'
                       AND (
                           e.context_metadata->>'activity_id' = a.id::text
                           OR (
                               e.context_metadata->>'run_id' = a.run_id::text
                               AND e.context_metadata->>'other_form_id' = a.other_form_id
                           )
                       )
                )
              ORDER BY a.gamets, a.id",
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'run_id' => (int) $row['run_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'npc_form_id' => (string) $row['npc_form_id'],
            'npc_name' => (string) $row['npc_name'],
            'action' => (string) $row['action'],
            'status' => (string) $row['status'],
            'refusal' => $row['refusal'] === null ? null : (string) $row['refusal'],
            'place_name' => (string) $row['place_name'],
            'other_form_id' => (string) $row['other_form_id'],
            'other_name' => (string) $row['other_name'],
            'goods' => $row['goods'] === null ? null : (string) $row['goods'],
            'goods_count' => (int) $row['goods_count'],
            'caps' => (int) $row['caps'],
            'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'gamets' => (int) $row['gamets'],
            'session_id' => (string) $row['session_id'],
            'generation' => (int) $row['generation'],
            'sequence' => (int) $row['context_sequence'],
        ], $rows);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, int|string>
     */
    public static function loadParameters(string $playthroughId, array $load): array
    {
        return ['playthrough' => $playthroughId, 'lsession' => $load['session_id'], 'lgeneration' => $load['generation'],
            'lsequence' => $load['sequence']];
    }

    /**
     * Reads strictly one NPC's own metadata JSON object from public.core_npc (never profile or global settings).
     *
     * @return array<string, mixed>
     */
    public function npcMetadata(string $playthroughId, string $npcFormId, string $npcName = ''): array
    {
        $hex = str_starts_with($npcFormId, '0x') || str_starts_with($npcFormId, '0X')
            ? strtoupper(substr($npcFormId, 2))
            : strtoupper($npcFormId);
        $raw = $this->connection()->fetchOne(
            "SELECT n.metadata::text
               FROM public.core_npc n
               LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
              WHERE (a.playthrough_id = :playthrough AND a.game = 'fo4' AND upper(substr(a.full_form_id, 3)) = :hex)
                 OR (n.actor_identity_id IS NULL AND :name <> '' AND lower(n.npc_name) = lower(:name))
              ORDER BY (a.id IS NOT NULL) DESC, n.id LIMIT 1",
            ['playthrough' => $playthroughId, 'hex' => $hex, 'name' => trim($npcName)]
        );
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    /**
     * Enrolled NPCs currently loaded near the player (seen within $windowGamets) whose scheduled slot has not yet run.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return list<array<string, mixed>>
     */
    public function nearbyDue(
        string $playthroughId,
        array $load,
        int $slot,
        int $limit,
        string $schedule = 'standard',
        int $windowGamets = 2_500_000,
    ): array {
        return $this->connection()->fetchAllAssociative(
            self::lineage() . "
             SELECT e.npc_form_id, e.npc_plugin, e.npc_name, e.reason, p.interior, p.x, p.y,
                    p.cell_name, p.worldspace_name, p.location_name, p.gamets AS seen_gamets
               FROM public.core_bgl_enrollment e
               JOIN LATERAL (SELECT * FROM public.core_bgl_position q
                    WHERE q.playthrough_id = e.playthrough_id AND q.npc_form_id = e.npc_form_id ORDER BY q.id DESC LIMIT 1) p ON true
              WHERE e.playthrough_id = :playthrough AND e.state = 'enrolled'
                AND COALESCE(p.loaded, false) AND NOT COALESCE(p.dead, false)
                AND p.gamets > 0 AND p.gamets <= CAST(:now_gamets AS bigint)
                AND (CAST(:now_gamets AS bigint) - p.gamets) <= CAST(:window_gamets AS bigint)
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_run r WHERE r.playthrough_id = e.playthrough_id
                     AND r.npc_form_id = e.npc_form_id AND r.slot = CAST(:slot AS bigint) AND r.schedule = :schedule AND r.status = 'done' AND " . self::visible('r') . ")
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_run f WHERE f.playthrough_id = e.playthrough_id
                     AND f.npc_form_id = e.npc_form_id AND f.status <> 'done'
                     AND f.created_at > now() - make_interval(mins => " . self::FAILURE_WAIT_MINUTES . "))
              ORDER BY (SELECT max(r.id) FROM public.core_bgl_run r WHERE r.playthrough_id = e.playthrough_id
                     AND r.npc_form_id = e.npc_form_id) NULLS FIRST, e.id
              LIMIT :limit",
            self::loadParameters($playthroughId, $load) + [
                'slot' => (string) $slot,
                'schedule' => $schedule,
                'now_gamets' => (string) $load['gamets'],
                'window_gamets' => (string) $windowGamets,
                'limit' => max(1, $limit),
            ],
            ['limit' => ParameterType::INTEGER]
        );
    }
}

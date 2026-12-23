<?php

// Reads and writes core_bgl_enrollment, the Background Life roster (managers/BglManager), and finds the NPCs automatic
// enrolment may add.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;

/** One playthrough's roster: one row per NPC ever put on it, enrolled or removed. */
final class BglEnrollmentDao
{
    use UsesEntityManager;

    // core_actor_identity holds the form id as 0x and eight hex digits in either case; the roster keeps it uppercase.
    private const IDENTITY_FORM = "('0x' || upper(substr(a.full_form_id, 3)))";

    // A placed NPC the server can name across loads: not the player and not a runtime-created (0xFF) actor.
    private const PLACED = "~ '^0x[0-9A-F]{8}$' AND %1\$s NOT LIKE '0xFF%%' AND %1\$s <> '0x00000014'";

    /**
     * The roster with each NPC's newest position, enrolled NPCs first, then by name; removed NPCs only when asked for.
     *
     * @return list<array<string, mixed>>
     */
    public function roster(string $playthroughId, bool $withRemoved, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT e.npc_form_id, e.npc_plugin, e.npc_name, e.state, e.reason, e.track_misses, e.updated_at,
                    p.created_at AS seen_at, p.gamets AS seen_gamets, p.loaded, p.interior, p.dead, p.x, p.y, p.z,
                    p.cell_form_id, p.cell_plugin, p.cell_name, p.worldspace_form_id, p.worldspace_plugin, p.worldspace_name,
                    p.location_form_id, p.location_plugin, p.location_name
               FROM public.core_bgl_enrollment e
               LEFT JOIN LATERAL (SELECT * FROM public.core_bgl_position q
                    WHERE q.playthrough_id = e.playthrough_id AND q.npc_form_id = e.npc_form_id ORDER BY q.id DESC LIMIT 1) p ON true
              WHERE e.playthrough_id = :playthrough AND (CAST(:removed AS boolean) OR e.state = 'enrolled')
              ORDER BY e.state, lower(e.npc_name), e.id LIMIT :limit",
            ['playthrough' => $playthroughId, 'removed' => $withRemoved, 'limit' => max(1, $limit)],
            ['removed' => ParameterType::BOOLEAN, 'limit' => ParameterType::INTEGER]
        );
    }

    /** How many NPCs are enrolled. */
    public function enrolledCount(string $playthroughId): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT count(*) FROM public.core_bgl_enrollment WHERE playthrough_id = ? AND state = 'enrolled'",
            [$playthroughId]
        );
    }

    /**
     * Puts an NPC on the roster while fewer than $max are enrolled; returns whether it is enrolled now. An automatic
     * enrolment ($manual false) only adds an NPC that has no row at all, so a removed NPC stays removed; the player's own
     * enrolment also brings a removed NPC back. The count and the write share one transaction under a lock per playthrough,
     * so two writers never pass the cap together.
     */
    public function enroll(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $reason,
        int $gamets, int $max, bool $manual, ?int $expectedIdentityId = null): bool
    {
        return (bool) $this->inTransaction(function () use ($playthroughId, $npcFormId, $npcPlugin, $npcName, $reason,
            $gamets, $max, $manual, $expectedIdentityId): bool {
            $this->lockRoster($playthroughId);
            $member = $this->membership($playthroughId, $npcFormId, $npcPlugin);

            return $member !== null && $this->enrollInTransaction($playthroughId, $npcFormId, $npcPlugin, $npcName,
                $reason, $gamets, $max, $manual, $member, $expectedIdentityId);
        });
    }

    /** Serialize all membership writers, including the absence check for a first enrolment. */
    public function lockRoster(string $playthroughId): void
    {
        $this->connection()->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-bgl-roster:' || ?, 0))",
            [$playthroughId]);
    }

    /** A conflicting plugin owns the unique slot (null), or we have an absent, enrolled or removed membership.
     * @return array{state: string, version: ?string}|null
     */
    public function membership(string $playthroughId, string $npcFormId, string $npcPlugin): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT CASE WHEN lower(npc_plugin) = lower(?) THEN state END AS state, updated_at::text AS version
               FROM public.core_bgl_enrollment WHERE playthrough_id = ? AND npc_form_id = ?',
            [$npcPlugin, $playthroughId, $npcFormId]
        );
        if ($row === false) {
            return ['state' => 'absent', 'version' => null];
        }

        return $row['state'] === null ? null : $row;
    }

    /** Caller holds the roster lock and supplies the membership read under it. The trigger verifies the supplied ID on a grant. */
    public function enrollInTransaction(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName,
        string $reason, int $gamets, int $max, bool $manual, array $member, ?int $expectedIdentityId = null): bool
    {
        if ($member['state'] === 'enrolled') {
            return true;
        }
        if (($member['state'] !== 'absent' && !$manual) || $this->enrolledCount($playthroughId) >= $max) {
            return false;
        }
        if ($member['state'] === 'removed') {
            return $this->connection()->executeStatement(
                "UPDATE public.core_bgl_enrollment SET state = 'enrolled', reason = ?, npc_name = ?, gamets = ?,
                    npc_plugin = ?, snapshot_actor_identity_id = ?, track_misses = 0, next_track_at = NULL,
                    updated_at = greatest(clock_timestamp(), updated_at + interval '1 microsecond')
                  WHERE playthrough_id = ? AND npc_form_id = ? AND lower(npc_plugin) = lower(?)
                    AND state = 'removed' AND updated_at = CAST(? AS timestamptz)",
                [$reason, $npcName, $gamets, $npcPlugin, $expectedIdentityId, $playthroughId, $npcFormId,
                    $npcPlugin, $member['version']]
            ) === 1;
        }

        return $this->connection()->executeStatement(
            "INSERT INTO public.core_bgl_enrollment
                (playthrough_id, npc_form_id, npc_plugin, npc_name, state, reason, gamets, snapshot_actor_identity_id)
             VALUES (?, ?, ?, ?, 'enrolled', ?, ?, ?)
             ON CONFLICT (playthrough_id, npc_form_id) DO NOTHING",
            [$playthroughId, $npcFormId, $npcPlugin, $npcName, $reason, $gamets, $expectedIdentityId]
        ) === 1;
    }

    public function remove(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets): bool
    {
        return (bool) $this->inTransaction(function () use ($playthroughId, $npcFormId, $npcPlugin, $gamets): bool {
            $this->lockRoster($playthroughId);
            $member = $this->membership($playthroughId, $npcFormId, $npcPlugin);

            return $member !== null && $this->removeInTransaction($playthroughId, $npcFormId, $npcPlugin, $gamets, $member);
        });
    }

    /** Compare against the same locked membership used for the Profile revision or dashboard removal. */
    public function removeInTransaction(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets,
        array $member): bool
    {
        return $member['state'] === 'enrolled' && $this->connection()->executeStatement(
            "UPDATE public.core_bgl_enrollment SET state = 'removed', gamets = ?,
                updated_at = greatest(clock_timestamp(), updated_at + interval '1 microsecond')
              WHERE playthrough_id = ? AND npc_form_id = ? AND lower(npc_plugin) = lower(?)
                AND state = 'enrolled' AND updated_at = CAST(? AS timestamptz)",
            [$gamets, $playthroughId, $npcFormId, $npcPlugin, $member['version']]
        ) === 1;
    }

    /**
     * Enrolled NPCs whose position is due: never read, or read more than $intervalSeconds ago, and not held back after the
     * game said it does not have them. The oldest reads come first.
     *
     * @return list<array{npc_form_id: string, npc_plugin: string}>
     */
    public function due(string $playthroughId, int $intervalSeconds, int $limit): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT e.npc_form_id, e.npc_plugin FROM public.core_bgl_enrollment e
               LEFT JOIN LATERAL (SELECT q.created_at FROM public.core_bgl_position q
                    WHERE q.playthrough_id = e.playthrough_id AND q.npc_form_id = e.npc_form_id ORDER BY q.id DESC LIMIT 1) p ON true
              WHERE e.playthrough_id = :playthrough AND e.state = 'enrolled'
                AND (e.next_track_at IS NULL OR e.next_track_at <= now())
                AND (p.created_at IS NULL OR p.created_at <= now() - make_interval(secs => :interval))
              ORDER BY p.created_at NULLS FIRST, e.id LIMIT :limit",
            ['playthrough' => $playthroughId, 'interval' => $intervalSeconds, 'limit' => max(1, $limit)],
            ['interval' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
    }

    /**
     * Holds back NPCs the game said it does not have: $baseSeconds after the first miss, doubling, at most a day. A later
     * read that finds them clears the count (clearMisses).
     *
     * @param list<string> $npcFormIds
     */
    public function recordMisses(string $playthroughId, array $npcFormIds, int $baseSeconds): void
    {
        foreach ($npcFormIds as $npcFormId) {
            $this->connection()->executeStatement(
                'UPDATE public.core_bgl_enrollment SET track_misses = track_misses + 1,
                    next_track_at = now() + make_interval(secs => LEAST(86400, ? * power(2, LEAST(track_misses, 16))))
                  WHERE playthrough_id = ? AND npc_form_id = ?',
                [$baseSeconds, $playthroughId, $npcFormId],
                [ParameterType::INTEGER]
            );
        }
    }

    /** @param list<string> $npcFormIds */
    public function clearMisses(string $playthroughId, array $npcFormIds): void
    {
        foreach ($npcFormIds as $npcFormId) {
            $this->connection()->executeStatement(
                'UPDATE public.core_bgl_enrollment SET track_misses = 0, next_track_at = NULL
                  WHERE playthrough_id = ? AND npc_form_id = ? AND track_misses > 0',
                [$playthroughId, $npcFormId]
            );
        }
    }

    /**
     * Companions automatic enrolment may add: placed NPCs the game marked as the player's teammates in the session's newest
     * $contexts accepted contexts, alive, with a name and no roster row yet.
     *
     * @return list<array{form_id: string, plugin: string, name: string}>
     */
    public function companionCandidates(string $sessionId, string $playthroughId, int $contexts, int $limit): array
    {
        $formId = "(s->'actor'->>'form_id')";

        return $this->candidates(
            "SELECT DISTINCT ON ({$formId}) {$formId} AS form_id, s->'actor'->>'origin_plugin' AS plugin,
                    btrim(s->'actor'->>'display_name') AS name
               FROM (SELECT context_payload FROM public.core_runtime_context
                      WHERE session_id = :session AND playthrough_id = :playthrough
                      ORDER BY generation DESC, snapshot_sequence DESC LIMIT :contexts) c
              CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(c.context_payload->'actor_states') = 'array'
                    THEN c.context_payload->'actor_states' ELSE '[]'::jsonb END) s
              WHERE s->>'teammate' = 'true' AND COALESCE(s->>'alive', 'true') = 'true'
                AND {$formId} " . sprintf(self::PLACED, $formId) . "
                AND s->'actor'->>'origin_plugin' ~* '^[^/\\\\]+\\.(esm|esp|esl)$'
                AND length(btrim(s->'actor'->>'display_name')) BETWEEN 1 AND 128
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_enrollment e
                                 WHERE e.playthrough_id = :playthrough AND e.npc_form_id = {$formId})
              ORDER BY {$formId} LIMIT :limit",
            ['session' => $sessionId, 'playthrough' => $playthroughId, 'contexts' => max(1, $contexts), 'limit' => max(1, $limit)],
            ['contexts' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
    }

    /**
     * NPCs the player met that automatic enrolment may add: placed, named NPCs that were the addressed NPC of at least
     * $minLines delivered replies (history 'chat' rows) in the playthrough, with no roster row yet. Most lines first. The
     * history is read through the playthrough's sessions, so only its own rows are scanned.
     *
     * @return list<array{id: int, form_id: string, plugin: string, name: string}>
     */
    public function metCandidates(string $playthroughId, int $minLines, int $limit): array
    {
        $formId = self::IDENTITY_FORM;

        return $this->candidates(
            "SELECT a.id, {$formId} AS form_id, a.origin_plugin AS plugin, btrim(a.display_name) AS name
               FROM public.core_history_event h
               JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                AND c.snapshot_sequence = h.context_sequence AND c.playthrough_id = h.playthrough_id
               JOIN public.core_actor_identity a ON a.id = c.target_identity_id AND a.playthrough_id = h.playthrough_id
              WHERE h.session_id IN (SELECT r.session_id FROM public.core_runtime_session r WHERE r.playthrough_id = :playthrough)
                AND h.playthrough_id = :playthrough AND h.event_payload->>'type' = 'chat'
                AND COALESCE(h.event_payload->>'delivery_state', '') IN ('emitted', 'spoken', 'presented')
                AND " . self::identityPlaced() . "
                AND NOT EXISTS (SELECT 1 FROM public.core_bgl_enrollment e
                                 WHERE e.playthrough_id = :playthrough AND e.npc_form_id = {$formId})
              GROUP BY a.id, a.full_form_id, a.origin_plugin, a.display_name
             HAVING count(*) >= :lines
              ORDER BY count(*) DESC, a.id LIMIT :limit",
            ['playthrough' => $playthroughId, 'lines' => max(1, $minLines), 'limit' => max(1, $limit)],
            ['lines' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );
    }

    /**
     * The form ids of enrolled NPCs that automatic enrolment added and that were the addressed NPC of at least $minLines
     * delivered replies (counted as in metCandidates()).
     *
     * @return list<string>
     */
    public function movable(string $playthroughId, int $minLines): array
    {
        $formId = self::IDENTITY_FORM;

        return array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT e.npc_form_id
               FROM public.core_history_event h
               JOIN public.core_runtime_context c ON c.session_id = h.session_id AND c.generation = h.generation
                AND c.snapshot_sequence = h.context_sequence AND c.playthrough_id = h.playthrough_id
               JOIN public.core_actor_identity a ON a.id = c.target_identity_id AND a.playthrough_id = h.playthrough_id
               JOIN public.core_bgl_enrollment e ON e.playthrough_id = h.playthrough_id AND e.npc_form_id = {$formId}
                AND lower(e.npc_plugin) = lower(a.origin_plugin) AND e.state = 'enrolled' AND e.reason IN ('companion', 'met')
              WHERE h.session_id IN (SELECT r.session_id FROM public.core_runtime_session r WHERE r.playthrough_id = :playthrough)
                AND h.playthrough_id = :playthrough AND h.event_payload->>'type' = 'chat'
                AND COALESCE(h.event_payload->>'delivery_state', '') IN ('emitted', 'spoken', 'presented')
              GROUP BY e.npc_form_id
             HAVING count(*) >= :lines",
            ['playthrough' => $playthroughId, 'lines' => max(1, $minLines)],
            ['lines' => ParameterType::INTEGER]
        ));
    }

    /**
     * Placed, named NPCs of the playthrough that are not enrolled, by name, for the player's own enrolment. `id` is the
     * actor identity the enrol request names.
     *
     * @return list<array{id: int, form_id: string, plugin: string, name: string}>
     */
    public function pickable(string $playthroughId, int $limit): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'form_id' => (string) $row['form_id'],
            'plugin' => (string) $row['plugin'], 'name' => (string) $row['name']],
            $this->connection()->fetchAllAssociative(
                'SELECT a.id, ' . self::IDENTITY_FORM . ' AS form_id, a.origin_plugin AS plugin, btrim(a.display_name) AS name
                   FROM public.core_actor_identity a
                  WHERE a.playthrough_id = :playthrough AND ' . self::identityPlaced() . "
                    AND NOT EXISTS (SELECT 1 FROM public.core_bgl_enrollment e WHERE e.playthrough_id = :playthrough
                                     AND e.npc_form_id = " . self::IDENTITY_FORM . " AND (e.state = 'enrolled'
                                         OR lower(e.npc_plugin) <> lower(a.origin_plugin)))
                  ORDER BY lower(btrim(a.display_name)), a.id LIMIT :limit",
                ['playthrough' => $playthroughId, 'limit' => max(1, $limit)],
                ['limit' => ParameterType::INTEGER]
            ));
    }

    /**
     * The one placed, named NPC of the playthrough with this form id and origin plugin, or null when none or several match.
     *
     * @return array{id: int, form_id: string, plugin: string, name: string}|null
     */
    public function identityByForm(string $playthroughId, string $formId, string $plugin): ?array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT a.id, ' . self::IDENTITY_FORM . ' AS form_id, a.origin_plugin AS plugin, btrim(a.display_name) AS name
               FROM public.core_actor_identity a
              WHERE a.playthrough_id = :playthrough AND ' . self::IDENTITY_FORM . ' = :form
                AND lower(a.origin_plugin) = lower(:plugin) AND ' . self::identityPlaced() . ' LIMIT 2',
            ['playthrough' => $playthroughId, 'form' => $formId, 'plugin' => $plugin]
        );

        return count($rows) === 1 ? ['id' => (int) $rows[0]['id'], 'form_id' => (string) $rows[0]['form_id'],
            'plugin' => (string) $rows[0]['plugin'], 'name' => (string) $rows[0]['name']] : null;
    }

    /**
     * One placed, named NPC of the playthrough by its actor identity id, or null.
     *
     * @return array{id: int, form_id: string, plugin: string, name: string}|null
     */
    public function identity(string $playthroughId, int $identityId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . self::IDENTITY_FORM . ' AS form_id, a.origin_plugin AS plugin, btrim(a.display_name) AS name
               FROM public.core_actor_identity a WHERE a.id = :id AND a.playthrough_id = :playthrough AND ' . self::identityPlaced(),
            ['id' => $identityId, 'playthrough' => $playthroughId],
            ['id' => ParameterType::INTEGER]
        );

        return is_array($row) ? ['id' => $identityId, 'form_id' => (string) $row['form_id'], 'plugin' => (string) $row['plugin'],
            'name' => (string) $row['name']] : null;
    }

    /**
     * Game time of the newest accepted context in the playthrough (of that session when one is given), or null.
     */
    public function newestGamets(?string $sessionId, string $playthroughId): ?int
    {
        $value = $sessionId === null
            ? $this->connection()->fetchOne(
                "SELECT context_payload#>>'{world,game_time_ticks}' FROM public.core_runtime_context
                  WHERE playthrough_id = ? ORDER BY received_at DESC LIMIT 1",
                [$playthroughId])
            : $this->connection()->fetchOne(
                "SELECT context_payload#>>'{world,game_time_ticks}' FROM public.core_runtime_context
                  WHERE session_id = ? AND playthrough_id = ? ORDER BY generation DESC, snapshot_sequence DESC LIMIT 1",
                [$sessionId, $playthroughId]);

        return is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * The `world` object of the playthrough's newest accepted context (where the player was then), or null.
     *
     * @return array<string, mixed>|null
     */
    public function newestWorld(string $playthroughId): ?array
    {
        $value = $this->connection()->fetchOne(
            "SELECT context_payload->'world' FROM public.core_runtime_context WHERE playthrough_id = ? ORDER BY received_at DESC LIMIT 1",
            [$playthroughId]);
        $world = is_string($value) ? json_decode($value, true) : null;

        return is_array($world) ? $world : null;
    }

    /** The identity is a placed, named Fallout 4 NPC. */
    private static function identityPlaced(): string
    {
        return "a.game = 'fo4' AND " . self::IDENTITY_FORM . ' ' . sprintf(self::PLACED, self::IDENTITY_FORM)
            . ' AND length(a.origin_plugin) BETWEEN 5 AND 255'
            . ' AND length(btrim(COALESCE(a.display_name, \'\'))) BETWEEN 1 AND 128';
    }

    /** @return list<array{id?: int, form_id: string, plugin: string, name: string}> */
    private function candidates(string $sql, array $params, array $types): array
    {
        return array_map(static fn (array $row): array => [
            ...isset($row['id']) ? ['id' => (int) $row['id']] : [],
            'form_id' => (string) $row['form_id'],
            'plugin' => (string) $row['plugin'], 'name' => (string) $row['name']],
            $this->connection()->fetchAllAssociative($sql, $params, $types));
    }
}

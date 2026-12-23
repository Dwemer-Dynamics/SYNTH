<?php

// AutomationFeedDao: what the automations engine reads about one playthrough (its NPCs, places and new events), and the
// happenings, recorded events and short facts its runs leave behind.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;

final class AutomationFeedDao
{
    use UsesEntityManager;

    /** The playthrough's movable NPCs whose name contains $name, exact names first. @return list<array{id: int, name: string, form_id: string, origin_plugin: string}> */
    public function npcsNamed(string $playthrough, string $name, int $limit): array
    {
        return array_map(self::npcRow(...), $this->connection()->fetchAllAssociative(
            self::npcs().' AND lower(n.npc_name) LIKE lower(?) ORDER BY (lower(n.npc_name) = lower(?)) DESC, lower(n.npc_name), n.id LIMIT '.max(1, $limit),
            [$playthrough, '%'.addcslashes($name, '\\%_').'%', $name]
        ));
    }

    /** @return array{id: int, name: string, form_id: string, origin_plugin: string}|null */
    public function npc(string $playthrough, int $id): ?array
    {
        $row = $this->connection()->fetchAssociative(self::npcs().' AND n.id = ?', [$playthrough, $id]);

        return $row === false ? null : self::npcRow($row);
    }

    /** The NPC behind an actor identity of this playthrough. @return array{id: int, name: string, form_id: string, origin_plugin: string}|null */
    public function npcOfIdentity(string $playthrough, int $identity): ?array
    {
        $row = $this->connection()->fetchAssociative(self::npcs().' AND a.id = ?', [$playthrough, $identity]);

        return $row === false ? null : self::npcRow($row);
    }

    /** The NPC's own binding for a private note: its actor identity and its one live runtime actor. @return array{npc_id: int, actor_identity_id: int, runtime_actor_id: ?string}|null */
    public function noteBinding(string $playthrough, int $id): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.id, n.actor_identity_id, (SELECT r.runtime_actor_id FROM public.core_npc_runtime_actor r
                     WHERE r.character_id = n.id AND r.playthrough_id = a.playthrough_id AND r.status = 'active' AND r.replaced_by_runtime_actor_id IS NULL LIMIT 1) AS runtime
               FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
              WHERE n.id = ? AND a.playthrough_id = ? AND a.game = 'fo4'",
            [$id, $playthrough]
        );

        return $row === false ? null : ['npc_id' => (int) $row['id'], 'actor_identity_id' => (int) $row['actor_identity_id'],
            'runtime_actor_id' => $row['runtime'] === null ? null : (string) $row['runtime']];
    }

    /** Living, non-hostile people of the newest contexts of this session, companions marked. @return list<array{id: int, name: string, form_id: string, origin_plugin: string, teammate: bool}> */
    public function peopleSeen(string $playthrough, string $session, int $limit): array
    {
        return array_map(
            static fn (array $row): array => self::npcRow($row) + ['teammate' => $row['teammate'] === 'true'],
            $this->connection()->fetchAllAssociative(
                "WITH newest AS (
                    SELECT context_payload FROM public.core_runtime_context WHERE session_id = :session AND playthrough_id = :playthrough
                     ORDER BY generation DESC, snapshot_sequence DESC LIMIT 1)
                 SELECT n.id, n.npc_name AS name, upper(a.full_form_id) AS form_id, a.origin_plugin, coalesce(s->>'teammate', 'false') AS teammate
                   FROM newest c
                  CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(c.context_payload->'actor_states') = 'array'
                        THEN c.context_payload->'actor_states' ELSE '[]'::jsonb END) s
                   JOIN public.core_actor_identity a ON a.playthrough_id = :playthrough AND a.game = 'fo4'
                        AND upper(a.full_form_id) = upper(s->'actor'->>'form_id') AND lower(a.origin_plugin) = lower(s->'actor'->>'origin_plugin')
                   JOIN public.core_npc n ON n.actor_identity_id = a.id AND n.npc_name <> 'The Narrator'
                        AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
                  WHERE coalesce(s->>'alive', 'true') = 'true' AND coalesce(s->>'hostile_to_player', 'false') = 'false'
                  ORDER BY (s->>'teammate' = 'true') DESC NULLS LAST, n.id LIMIT ".max(1, $limit),
                ['session' => $session, 'playthrough' => $playthrough]
            )
        );
    }

    /**
     * Discovered map places whose name contains $name, exact names first: where Go To Place can send an NPC.
     *
     * @param list<string> $plugins the loaded plugins
     * @return list<array{location_id: int, name: string, plugin: string, baseid: int}>
     */
    public function placesNamed(string $playthrough, string $name, array $plugins, int $limit): array
    {
        return $this->places($playthrough, $plugins, "AND lower(l.name) LIKE lower(:like)", ['like' => '%'.addcslashes($name, '\\%_').'%', 'name' => $name],
            '(lower(l.name) = lower(:name)) DESC, ', $limit);
    }

    /** @param list<string> $plugins @return array{location_id: int, name: string, plugin: string, baseid: int}|null null when it cannot be travelled to now */
    public function place(string $playthrough, int $id, array $plugins): ?array
    {
        return $this->places($playthrough, $plugins, 'AND l.location_id = :id', ['id' => $id], '', 1)[0] ?? null;
    }

    /** @param list<string> $plugins @param array<string, mixed> $values @return list<array{location_id: int, name: string, plugin: string, baseid: int}> */
    private function places(string $playthrough, array $plugins, string $where, array $values, string $order, int $limit): array
    {
        if ($plugins === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT l.location_id, l.name, l.plugin, l.baseid FROM public.core_location l
               JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough AND s.discovered
              WHERE l.kind = 'game' AND l.map_x IS NOT NULL AND l.position_source <> 'parent' AND btrim(l.name) <> ''
                AND lower(l.plugin) IN (:plugins) {$where} ORDER BY {$order}lower(l.name), l.location_id LIMIT ".max(1, $limit),
            ['playthrough' => $playthrough, 'plugins' => array_map(strtolower(...), $plugins)] + $values,
            ['plugins' => ArrayParameterType::STRING]
        );

        return array_map(static fn (array $row): array => ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'],
            'plugin' => (string) $row['plugin'], 'baseid' => (int) $row['baseid']], $rows);
    }

    /** Any catalog place by name, for a trigger that waits for the player there. @return list<array{location_id: int, name: string}> */
    public function catalogPlaces(string $name, int $limit): array
    {
        return array_map(static fn (array $row): array => ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name']],
            $this->connection()->fetchAllAssociative(
                "SELECT location_id, name FROM public.core_location WHERE kind = 'game' AND btrim(name) <> '' AND lower(name) LIKE lower(?)
                  ORDER BY (lower(name) = lower(?)) DESC, lower(name), location_id LIMIT ".max(1, $limit),
                ['%'.addcslashes($name, '\\%_').'%', $name]
            ));
    }

    /** The newest id of a feed, where a trigger that starts watching begins. */
    public function newest(string $playthrough, string $feed): int
    {
        $table = $feed === 'history' ? 'core_history_event' : 'core_automation_happening';

        return (int) $this->connection()->fetchOne("SELECT coalesce(max(id), 0) FROM public.{$table} WHERE playthrough_id = ?", [$playthrough]);
    }

    /**
     * New history events of these types after $after, oldest first.
     *
     * @param list<string> $types
     * @return list<array{id: int, type: string, text: string, event: array<string, mixed>}>
     */
    public function historySince(string $playthrough, array $types, int $after, int $limit): array
    {
        return array_map(static function (array $row): array {
            $party = json_decode((string) $row['party'], true);
            $event = is_array($party) && is_array($party['input_event'] ?? null) ? $party['input_event'] : [];

            return ['id' => (int) $row['id'], 'type' => (string) $row['type'], 'text' => (string) $row['text'], 'event' => $event];
        }, $this->connection()->fetchAllAssociative(
            "SELECT id, event_payload->>'type' AS type, event_payload->>'data' AS text, event_payload->>'party' AS party
               FROM public.core_history_event WHERE playthrough_id = :playthrough AND id > :after AND event_payload->>'type' IN (:types)
              ORDER BY id LIMIT ".max(1, $limit),
            ['playthrough' => $playthrough, 'after' => $after, 'types' => $types],
            ['types' => ArrayParameterType::STRING]
        ));
    }

    /** New happenings of one kind after $after, oldest first. @return list<array{id: int, depth: int, payload: array<string, mixed>}> */
    public function happeningsSince(string $playthrough, string $event, int $after, int $limit): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'depth' => (int) $row['depth'],
            'payload' => json_decode((string) $row['payload'], true, 32, JSON_THROW_ON_ERROR)],
            $this->connection()->fetchAllAssociative(
                'SELECT id, depth, payload FROM public.core_automation_happening WHERE playthrough_id = ? AND event = ? AND id > ? ORDER BY id LIMIT '.max(1, $limit),
                [$playthrough, $event, $after]
            ));
    }

    /** @param array<string, mixed> $payload */
    public function addHappening(string $playthrough, string $event, array $payload, int $depth): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_automation_happening (playthrough_id, event, depth, payload) VALUES (?, ?, ?, CAST(? AS jsonb))',
            [$playthrough, $event, $depth, json_encode($payload === [] ? new \stdClass() : $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
    }

    public function pruneHappenings(): void
    {
        $this->connection()->executeStatement("DELETE FROM public.core_automation_happening WHERE created_at < now() - interval '1 hour'");
        $this->connection()->executeStatement('DELETE FROM public.core_automation_fact WHERE expires_at < now()');
    }

    /** What a committed memory, diary entry or relationship change says. @return array<string, mixed>|null */
    public function committed(string $playthrough, string $kind, int $id): ?array
    {
        $row = $this->connection()->fetchAssociative(match ($kind) {
            'summary' => 'SELECT b.actor_identity_id AS actor, s.summary AS text FROM public.core_memory_summary s
                JOIN public.core_memory_batch b ON b.id = s.batch_id WHERE s.id = ? AND b.playthrough_id = ?',
            'narrative' => 'SELECT i.actor_identity_id AS actor, r.narrative AS text FROM public.core_middleterm_result r
                JOIN public.core_middleterm_input i ON i.id = r.input_id WHERE r.history_event_id = ? AND i.playthrough_id = ?',
            'diary' => "SELECT i.actor_identity_id AS actor, i.diary_role AS role, r.result_payload->>'topic' AS topic, r.result_payload->>'content' AS text
                FROM public.core_diary_result r JOIN public.core_diary_input i ON i.id = r.input_id
                JOIN public.core_actor_identity a ON a.id = i.actor_identity_id WHERE r.history_event_id = ? AND a.playthrough_id = ?",
            'relationship' => 'SELECT r.actor_identity_id AS actor, r.subject_identity_id AS subject, r.affinity AS after, p.affinity AS before,
                    r.relationship_type AS type, s.display_name AS target
                FROM public.core_relationship_revision r JOIN public.core_actor_identity a ON a.id = r.actor_identity_id
                LEFT JOIN public.core_actor_identity s ON s.id = r.subject_identity_id
                LEFT JOIN public.core_relationship_revision p ON p.history_event_id = r.prior_history_event_id
                WHERE r.history_event_id = ? AND a.playthrough_id = ?',
        }, [$id, $playthrough]);

        return $row === false ? null : $row;
    }

    /**
     * Writes one event a script recorded into the loaded save's history, where NPCs read it. Null when the save changed.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     */
    public function recordEvent(string $playthrough, array $load, string $text, string $people, string $location): ?int
    {
        return $this->inTransaction(function () use ($playthrough, $load, $text, $people, $location): ?int {
            $db = $this->connection();
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$load['session_id']]);
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthrough]);
            $now = time();
            $id = $db->fetchOne(
                "WITH marker AS (
                    INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                        synth_session_id, synth_generation, synth_context_sequence, synth_request_id)
                    SELECT 'script_event', ?, r.playthrough_id, ?, ?, ?, ?, ?, '', 'derived', r.session_id, r.active_generation, ?, NULL
                      FROM public.core_runtime_session r WHERE r.session_id = ? AND r.playthrough_id = ? AND r.state = 'active' AND r.active_generation = ?
                    RETURNING *)
                 INSERT INTO public.core_history_event (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
                 SELECT synth_session_id, synth_generation, synth_context_sequence, NULL, sess, rowid, to_jsonb(marker) FROM marker RETURNING id",
                [$text, $load['gamets'], $now, $now, $people, $location, $load['sequence'], $load['session_id'], $playthrough, $load['generation']]
            );

            return $id === false ? null : (int) $id;
        });
    }

    /** Keeps a short public fact about an NPC (0 = the player) for $seconds, or until cleared; '' clears it. */
    public function setFact(string $playthrough, int $npc, string $key, string $value, string $session, ?int $seconds): void
    {
        if ($value === '') {
            $this->connection()->executeStatement(
                'DELETE FROM public.core_automation_fact WHERE playthrough_id = ? AND npc_id = ? AND fact_key = ?',
                [$playthrough, $npc, $key]
            );

            return;
        }
        $this->connection()->executeStatement(
            'INSERT INTO public.core_automation_fact (playthrough_id, npc_id, fact_key, value, session_id, expires_at)
             VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => CAST(? AS double precision)))
             ON CONFLICT (playthrough_id, npc_id, fact_key) DO UPDATE SET value = EXCLUDED.value, session_id = EXCLUDED.session_id,
                expires_at = EXCLUDED.expires_at, updated_at = now()',
            [$playthrough, $npc, $key, $value, $session, $seconds]
        );
    }

    /** Live facts of this session about the named people and the player. @param list<string> $names @return list<array{name: string, value: string}> name '' is the player */
    public function facts(string $playthrough, string $session, array $names, int $limit): array
    {
        return array_map(static fn (array $row): array => ['name' => (string) $row['name'], 'value' => (string) $row['value']],
            $this->connection()->fetchAllAssociative(
                "SELECT coalesce(n.npc_name, '') AS name, f.value FROM public.core_automation_fact f LEFT JOIN public.core_npc n ON n.id = f.npc_id
                  WHERE f.playthrough_id = :playthrough AND f.session_id = :session AND (f.expires_at IS NULL OR f.expires_at > now())
                    AND (f.npc_id = 0 OR lower(n.npc_name) IN (:names)) ORDER BY f.npc_id, f.fact_key LIMIT ".max(1, $limit),
                ['playthrough' => $playthrough, 'session' => $session, 'names' => $names === [] ? [''] : array_map(mb_strtolower(...), $names)],
                ['names' => ArrayParameterType::STRING]
            ));
    }

    /** Runs triggers and plugins started in the last hour, so no loop between automations can run on. @return array{all: int, own: int} */
    public function startsLastHour(string $playthrough, string $origin): array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT count(*) AS n, count(*) FILTER (WHERE origin = ?) AS own FROM public.core_automation_run
              WHERE playthrough_id = ? AND (starts_with(origin, 'trigger:') OR starts_with(origin, 'plugin:')) AND created_at > now() - interval '1 hour'",
            [$origin, $playthrough]
        );

        return ['all' => (int) $row['n'], 'own' => (int) $row['own']];
    }

    private static function npcs(): string
    {
        return "SELECT n.id, n.npc_name AS name, upper(a.full_form_id) AS form_id, a.origin_plugin
                  FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                 WHERE a.game = 'fo4' AND a.playthrough_id = ? AND n.npc_name <> 'The Narrator'
                   AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
                   AND NOT EXISTS (SELECT 1 FROM public.core_npc other WHERE other.actor_identity_id = a.id AND other.id <> n.id)";
    }

    /** @param array<string, mixed> $row @return array{id: int, name: string, form_id: string, origin_plugin: string} */
    private static function npcRow(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'form_id' => '0x'.substr((string) $row['form_id'], 2),
            'origin_plugin' => (string) $row['origin_plugin']];
    }
}

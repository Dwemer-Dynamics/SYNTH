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

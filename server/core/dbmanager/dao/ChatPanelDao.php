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

    /** The core_director_note type of the player's scene note; the prompt's live scene notes include it. */
    public const PLAYER_NOTE_TYPE = 'player_scenenote';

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
    public function deleteEvents(string $sessionId, int $generation, string $playthroughId, array $ids): array
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement("SET LOCAL lock_timeout = '5s'");
            $sorted = $this->classify($sessionId, $generation, $playthroughId, $ids, true);
            if ($sorted['deletable'] !== []) {
                $parameters = ['ids' => self::idArray($sorted['deletable'])];
                $eventLog = $connection->fetchOne("SELECT to_regclass('public.core_context_event')") !== null;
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
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) $connection->rollBack();
            throw $error;
        }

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

    /** @return array{text: string, expires_at: int}|null the player's live scene note */
    public function playerNote(int $now): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT data, localts + ttl AS expires_at FROM public.core_director_note
              WHERE type = ? AND localts + ttl > ? ORDER BY rowid DESC LIMIT 1',
            [self::PLAYER_NOTE_TYPE, $now]
        );

        return is_array($row) && is_string($row['data'] ?? null) ? ['text' => $row['data'], 'expires_at' => (int) $row['expires_at']] : null;
    }

    /** Replaces the player's scene note with $text for $ttl seconds, or removes it when $text is null. */
    public function replacePlayerNote(?string $text, int $now, int $ttl): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement('DELETE FROM public.core_director_note WHERE type = ?', [self::PLAYER_NOTE_TYPE]);
            if ($text !== null) {
                $connection->executeStatement(
                    'INSERT INTO public.core_director_note (localts, ttl, type, data) VALUES (?, ?, ?, ?)',
                    [$now, $ttl, self::PLAYER_NOTE_TYPE, $text]
                );
            }
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) $connection->rollBack();
            throw $error;
        }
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

<?php

// The save rollback statements (managers/SaveState/SaveRollback): the loaded save's history frontier, the history recorded
// after it in other generations, the Keep watermark, and the Delete of that history with every row that references it.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Finds, keeps or deletes the history recorded after a loaded save. */
final class HistoryRollbackDao
{
    use UsesEntityManager;

    /** The core_config_setting scope of the Keep watermarks, one row per playthrough. */
    private const KEPT_SCOPE = 'save_rollback';

    /** A Delete that would remove more rows than this is refused and changes nothing. */
    private const MAX_DELETED_ROWS = 200_000;

    /** Rounds of the reference closure; the schema's longest reference chain is far shorter. */
    private const MAX_ROUNDS = 32;

    /**
     * The history frontier of the save this generation was loaded from: the newest history event its co-saved anchor had
     * seen, raised to the newest one an earlier Keep already covered. Null when the session is not the active generation of
     * this playthrough, or the generation has no saved anchor (a new game, or a save without SYNTH data).
     */
    public function frontier(string $sessionId, int $generation, string $playthroughId): ?int
    {
        $anchorInt = static fn (string $field): string => "CASE WHEN first.anchor->>'{$field}' ~ '^[1-9][0-9]{0,15}$'
            THEN (first.anchor->>'{$field}')::bigint END";
        $value = $this->connection()->fetchOne(
            "SELECT GREATEST(a.history_event_id, COALESCE((SELECT CASE WHEN k.config_value ~ '^[0-9]{1,16}$' THEN k.config_value::bigint END
                    FROM public.core_config_setting k WHERE k.scope = :scope AND k.config_key = r.playthrough_id), 0))
               FROM public.core_runtime_session r
               JOIN LATERAL (SELECT c.context_payload->'loaded_context' AS anchor FROM public.core_runtime_context c
                     WHERE c.session_id = r.session_id AND c.generation = r.active_generation AND c.playthrough_id = r.playthrough_id
                     ORDER BY c.snapshot_sequence LIMIT 1) first ON jsonb_typeof(first.anchor) = 'object'
               JOIN public.core_runtime_context a ON a.session_id = first.anchor->>'session_id'
                    AND a.generation = ({$anchorInt('generation')}) AND a.snapshot_sequence = ({$anchorInt('context_sequence')})
                    AND a.playthrough_id = r.playthrough_id AND a.history_event_id IS NOT NULL
               JOIN public.core_runtime_session ar ON ar.session_id = a.session_id AND ar.runtime_variant = r.runtime_variant
              WHERE r.session_id = :session AND r.active_generation = :generation AND r.playthrough_id = :playthrough AND r.state = 'active'",
            ['scope' => self::KEPT_SCOPE, 'session' => $sessionId, 'generation' => $generation, 'playthrough' => $playthroughId]
        );

        return $value === false || $value === null ? null : (int) $value;
    }

    /**
     * The history of this playthrough and runtime lane recorded after $frontier outside the current generation, up to
     * $through when given. @return array{events: int, through: int}
     */
    public function after(string $sessionId, int $generation, string $playthroughId, int $frontier, ?int $through = null): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT count(*) AS events, COALESCE(max(h.id), 0) AS through FROM public.core_history_event h
              WHERE '.$this->afterWhere($through !== null),
            $this->afterParameters($sessionId, $generation, $playthroughId, $frontier, $through)
        );

        return ['events' => (int) ($row['events'] ?? 0), 'through' => (int) ($row['through'] ?? 0)];
    }

    /** Raises the playthrough's Keep watermark to $through; a lower value never replaces a higher one. */
    public function keep(string $playthroughId, int $through): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO public.core_config_setting (scope, config_key, config_value) VALUES (?, ?, ?)
             ON CONFLICT (scope, config_key) DO UPDATE SET config_value = CASE
                 WHEN public.core_config_setting.config_value ~ '^[0-9]{1,16}$'
                     AND public.core_config_setting.config_value::bigint >= EXCLUDED.config_value::bigint
                 THEN public.core_config_setting.config_value ELSE EXCLUDED.config_value END, updated_at = CURRENT_TIMESTAMP",
            [self::KEPT_SCOPE, $playthroughId, (string) $through]
        );
    }

    /**
     * Deletes the history after $frontier up to $through (as after() counts it), its legacy event log rows, and every row
     * that references a deleted row, directly or through other deleted rows, in one transaction. All foreign keys are
     * checked at the end of the one DELETE statement, so reference cycles need no order.
     *
     * @return array<string, int>|null rows deleted per table; null when the delete would exceed MAX_DELETED_ROWS
     * @throws \Throwable When a statement fails; the transaction is rolled back and nothing changes.
     */
    public function delete(string $sessionId, int $generation, string $playthroughId, int $frontier, int $through): ?array
    {
        $connection = $this->connection();
        $tables = $row = null;
        // Too large returns before any DELETE: committing then only drops the temp sets, so nothing changes.
        $fits = $this->inTransaction(function () use ($connection, $sessionId, $generation, $playthroughId, $frontier, $through,
            &$tables, &$row): bool {
            $connection->executeStatement("SET LOCAL lock_timeout = '10s'");
            $connection->executeStatement("SET LOCAL statement_timeout = '60s'");
            $sets = [];
            // CREATE TABLE AS takes no bound parameters, so each set is created empty and filled.
            $seed = function (string $table, string $select, array $parameters = []) use ($connection, &$sets): void {
                $connection->executeStatement('CREATE TEMP TABLE '.self::setName($table).' (row_id tid NOT NULL) ON COMMIT DROP');
                $connection->executeStatement('INSERT INTO '.self::setName($table).' (row_id) '.$select, $parameters);
                $sets[$table] = true;
            };
            $seed('core_history_event', 'SELECT h.ctid AS row_id FROM public.core_history_event h WHERE '.$this->afterWhere(true),
                $this->afterParameters($sessionId, $generation, $playthroughId, $frontier, $through));
            if ($connection->fetchOne("SELECT to_regclass('public.core_context_event')") !== null) {
                $seed('core_context_event', 'SELECT e.ctid AS row_id FROM public.core_context_event e WHERE e.rowid IN
                    (SELECT h.eventlog_rowid FROM public.core_history_event h WHERE h.ctid = ANY(ARRAY(SELECT row_id FROM '
                    .self::setName('core_history_event').')))');
            }
            $references = $this->references();
            for ($round = 0, $added = 1; $added > 0; $round++) {
                if ($round >= self::MAX_ROUNDS) throw new \RuntimeException('save rollback reference closure did not settle');
                $added = 0;
                foreach ($references as [$child, $childColumns, $parent, $parentColumns]) {
                    if (!isset($sets[$parent])) continue;
                    if (!isset($sets[$child])) {
                        $connection->executeStatement('CREATE TEMP TABLE '.self::setName($child).' (row_id tid NOT NULL) ON COMMIT DROP');
                        $sets[$child] = true;
                    }
                    $added += (int) $connection->executeStatement('INSERT INTO '.self::setName($child).' (row_id)
                        SELECT c.ctid FROM public.'.$child.' c WHERE ('.self::columns('c', $childColumns).') IN
                            (SELECT '.self::columns('p', $parentColumns).' FROM public.'.$parent.' p
                              WHERE p.ctid = ANY(ARRAY(SELECT row_id FROM '.self::setName($parent).')))
                        EXCEPT SELECT row_id FROM '.self::setName($child));
                }
            }
            $tables = array_keys($sets);
            $total = 0;
            foreach ($tables as $table) $total += (int) $connection->fetchOne('SELECT count(*) FROM '.self::setName($table));
            if ($total > self::MAX_DELETED_ROWS) return false;
            $deletes = $counts = [];
            foreach ($tables as $index => $table) {
                $deletes[] = "d{$index} AS (DELETE FROM public.{$table} WHERE ctid = ANY(ARRAY(SELECT row_id FROM ".self::setName($table).')) RETURNING 1)';
                $counts[] = "(SELECT count(*) FROM d{$index}) AS d{$index}";
            }
            $row = $connection->fetchAssociative('WITH '.implode(', ', $deletes).' SELECT '.implode(', ', $counts));

            return true;
        });
        if (!$fits) return null;
        $deleted = [];
        foreach ($tables as $index => $table) {
            if ((int) ($row["d{$index}"] ?? 0) > 0) $deleted[$table] = (int) $row["d{$index}"];
        }

        return $deleted;
    }

    // The history rows after() and delete() select: this playthrough and runtime lane, after the frontier, not this generation.
    private function afterWhere(bool $bounded): string
    {
        return 'h.playthrough_id = :playthrough AND h.id > :frontier'.($bounded ? ' AND h.id <= :through' : '').'
            AND NOT (h.session_id = :session AND h.generation = :generation)
            AND EXISTS (SELECT 1 FROM public.core_runtime_session s JOIN public.core_runtime_session current ON current.session_id = :session
                         WHERE s.session_id = h.session_id AND s.runtime_variant = current.runtime_variant)';
    }

    /** @return array<string, int|string> */
    private function afterParameters(string $sessionId, int $generation, string $playthroughId, int $frontier, ?int $through): array
    {
        $parameters = ['playthrough' => $playthroughId, 'frontier' => $frontier, 'session' => $sessionId, 'generation' => $generation];
        if ($through !== null) $parameters['through'] = $through;

        return $parameters;
    }

    /**
     * Every foreign key between public tables, as [child, child columns, parent, parent columns] in key order. Names are
     * checked before use in SQL.
     *
     * @return list<array{0: string, 1: list<string>, 2: string, 3: list<string>}>
     */
    private function references(): array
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
               JOIN pg_namespace pn ON pn.oid = parent.relnamespace AND pn.nspname = 'public'
              WHERE f.contype = 'f'
              ORDER BY child.relname, f.conname"
        );
        $references = [];
        foreach ($rows as $row) {
            $childColumns = explode(',', (string) $row['child_columns']);
            $parentColumns = explode(',', (string) $row['parent_columns']);
            $names = [(string) $row['child'], (string) $row['parent'], ...$childColumns, ...$parentColumns];
            if (count($childColumns) !== count($parentColumns)
                || array_filter($names, static fn (string $name): bool => preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $name) !== 1) !== []) {
                throw new \RuntimeException('save rollback found an unexpected foreign key name');
            }
            $references[] = [(string) $row['child'], $childColumns, (string) $row['parent'], $parentColumns];
        }

        return $references;
    }

    // The temporary table that holds the row ids of $table to delete.
    private static function setName(string $table): string
    {
        return 'pg_temp.rb_'.$table;
    }

    /** @param list<string> $columns */
    private static function columns(string $alias, array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => $alias.'.'.$column, $columns));
    }
}

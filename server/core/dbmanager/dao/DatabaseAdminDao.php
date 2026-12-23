<?php

// The Database page's reads and maintenance on the install's own database (managers/DatabaseBackups): facts for a backup
// manifest, the live game sessions a destructive action waits for, size and dead-row statistics, VACUUM (ANALYZE), and the
// game-data reset. It never names another database: every statement runs on this connection's current_database().

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Statistics, maintenance and the game-data reset of the current database. */
final class DatabaseAdminDao
{
    use UsesEntityManager;

    /** Arbitrary constant key for pg_try_advisory_lock, so two maintenance actions or resets never overlap. */
    private const LOCK_KEY = 7_302_118_442;

    /** Diagnostic and queue tables a reset clears only when asked. */
    public const LOG_TABLES = ['core_llm_request_log', 'core_media_request_log', 'core_message_queue'];

    /** The database this connection is on. */
    public function currentDatabase(): string
    {
        return (string) $this->connection()->fetchOne('SELECT current_database()');
    }

    /** The schemas of this database that are not PostgreSQL's own. @return list<string> */
    public function schemaNames(): array
    {
        return array_values(array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\_%' AND nspname <> 'information_schema' ORDER BY nspname"
        )));
    }

    /**
     * The newest applied migration, how many ran, and the server version.
     *
     * @return array{schema_version: string, migration_count: int, server_version: int}
     */
    public function schemaFacts(): array
    {
        $versions = $this->connection()->fetchAssociative(
            'SELECT max(version) AS latest, count(*) AS total FROM synth_meta.doctrine_migration_versions'
        );

        return [
            'schema_version' => (string) preg_replace('/\A.*\\\\/', '', (string) ($versions['latest'] ?? '')),
            'migration_count' => (int) ($versions['total'] ?? 0),
            'server_version' => (int) $this->connection()->fetchOne('SHOW server_version_num'),
        ];
    }

    /**
     * Exact row counts of the named public tables that exist.
     *
     * @param list<string> $tables
     * @return array<string, int>
     */
    public function rowCounts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            if (preg_match('/\Acore_[a-z0-9_]+\z/', $table) === 1
                && $this->connection()->fetchOne('SELECT to_regclass(?)', ['public.' . $table]) !== null) {
                $counts[$table] = (int) $this->connection()->fetchOne('SELECT count(*) FROM public.' . $table);
            }
        }

        return $counts;
    }

    /**
     * Game sessions that are active and were heard from within $minutes: a halted or long-silent session does not count.
     *
     * @return list<array{session_id: string, playthrough_id: string, runtime_variant: string, last_seen: string}>
     */
    public function liveSessions(int $minutes): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT r.session_id, r.playthrough_id, r.runtime_variant,
                    to_char(greatest(r.updated_at, e.last_event) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_seen
               FROM public.core_runtime_session r
               LEFT JOIN LATERAL (SELECT max(p.received_at) AS last_event FROM public.core_protocol_event p
                                   WHERE p.session_id = r.session_id) e ON true
              WHERE r.state = 'active'
                AND greatest(r.updated_at, e.last_event) > now() - make_interval(mins => ?)
              ORDER BY last_seen DESC LIMIT 10",
            [max(1, $minutes)]
        );

        return array_map(static fn (array $row): array => [
            'session_id' => (string) $row['session_id'], 'playthrough_id' => (string) $row['playthrough_id'],
            'runtime_variant' => (string) $row['runtime_variant'], 'last_seen' => (string) $row['last_seen'],
        ], $rows);
    }

    /**
     * Sizes of the database and its largest tables, and the tables with the most dead rows. Statistics only.
     *
     * @return array<string, mixed>
     */
    public function sizeReport(): array
    {
        $tables = static fn (array $rows): array => array_map(static fn (array $row): array => [
            'schema' => (string) $row['schema'], 'table' => (string) $row['table'],
            'live_rows' => (int) $row['live_rows'], 'dead_rows' => (int) $row['dead_rows'], 'bytes' => (int) $row['bytes'],
            'last_vacuum' => $row['last_vacuum'] === null ? null : (string) $row['last_vacuum'],
            'last_analyze' => $row['last_analyze'] === null ? null : (string) $row['last_analyze'],
        ], $rows);
        $select = "SELECT s.schemaname AS schema, s.relname AS table, s.n_live_tup AS live_rows, s.n_dead_tup AS dead_rows,
                          pg_total_relation_size(s.relid) AS bytes,
                          to_char(greatest(s.last_vacuum, s.last_autovacuum) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_vacuum,
                          to_char(greatest(s.last_analyze, s.last_autoanalyze) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_analyze
                     FROM pg_stat_user_tables s";

        return [
            'database' => $this->currentDatabase(),
            'database_bytes' => (int) $this->connection()->fetchOne('SELECT pg_database_size(current_database())'),
            'largest' => $tables($this->connection()->fetchAllAssociative($select . ' ORDER BY bytes DESC, s.relname LIMIT 15')),
            'dead' => $tables($this->connection()->fetchAllAssociative(
                $select . ' WHERE s.n_dead_tup > 0 ORDER BY s.n_dead_tup DESC, s.relname LIMIT 10'
            )),
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Runs VACUUM (ANALYZE) on the whole database under the maintenance lock; null while another action holds it.
     *
     * @return array{database_bytes_before: int, database_bytes_after: int}|null
     */
    public function vacuumAnalyze(): ?array
    {
        return $this->underLock(function (): array {
            $before = (int) $this->connection()->fetchOne('SELECT pg_database_size(current_database())');
            // VACUUM cannot run inside a transaction; this request opened none. Tables this role does not own are
            // skipped by PostgreSQL with a warning.
            $this->connection()->executeStatement('VACUUM (ANALYZE)');

            return ['database_bytes_before' => $before,
                'database_bytes_after' => (int) $this->connection()->fetchOne('SELECT pg_database_size(current_database())')];
        });
    }

    /**
     * Counts the rows a reset would delete, per table.
     *
     * @return array{tables: array<string, int>, total: int}
     */
    public function resetPreview(bool $includeLogs): array
    {
        $counts = [];
        foreach ($this->resetTables($includeLogs) as $table) {
            $count = (int) $this->connection()->fetchOne('SELECT count(*) FROM public.' . $table);
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }
        arsort($counts);

        return ['tables' => $counts, 'total' => array_sum($counts)];
    }

    /**
     * Deletes every row of every playthrough table (and the log tables when asked) in one transaction, referencing
     * tables first, with a lock timeout so a busy table fails the reset instead of waiting. Null while another
     * maintenance action or reset runs.
     *
     * @return array{tables: array<string, int>, total: int}|null
     * @throws \Throwable When any delete fails; the transaction is rolled back and nothing changes.
     */
    public function reset(bool $includeLogs): ?array
    {
        return $this->underLock(function () use ($includeLogs): array {
            $tables = $this->deleteOrder($this->resetTables($includeLogs));
            $connection = $this->connection();
            $connection->executeStatement('BEGIN');
            try {
                $connection->executeStatement("SET LOCAL lock_timeout = '10s'");
                $deleted = [];
                foreach ($tables as $table) {
                    $count = $connection->executeStatement('DELETE FROM public.' . $table);
                    if ($count > 0) {
                        $deleted[$table] = (int) $count;
                    }
                }
                $connection->executeStatement('COMMIT');
            } catch (\Throwable $error) {
                $connection->executeStatement('ROLLBACK');
                throw $error;
            }
            arsort($deleted);

            return ['tables' => $deleted, 'total' => array_sum($deleted)];
        });
    }

    /**
     * The public tables with a playthrough_id column (game data), plus the log tables when asked. Names are checked
     * before use in SQL.
     *
     * @return list<string>
     */
    private function resetTables(bool $includeLogs): array
    {
        $names = $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT c.table_name FROM information_schema.columns c
               JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
              WHERE c.table_schema = 'public' AND c.column_name = 'playthrough_id' AND t.table_type = 'BASE TABLE'
              ORDER BY c.table_name"
        );
        if ($includeLogs) {
            foreach (self::LOG_TABLES as $table) {
                if ($this->connection()->fetchOne('SELECT to_regclass(?)', ['public.' . $table]) !== null) {
                    $names[] = $table;
                }
            }
        }

        return array_values(array_unique(array_filter(
            $names,
            static fn ($name): bool => is_string($name) && preg_match('/\Acore_[a-z0-9_]+\z/', $name) === 1
        )));
    }

    /**
     * Orders the tables so a table is emptied before any table it references (foreign keys among them), so no delete
     * trips a foreign key the next delete would have cleared. A cycle keeps its tables in name order.
     *
     * @param list<string> $tables
     * @return list<string>
     */
    private function deleteOrder(array $tables): array
    {
        $edges = $this->connection()->fetchAllAssociative(
            "SELECT DISTINCT child.relname AS child, parent.relname AS parent
               FROM pg_constraint k
               JOIN pg_class child ON child.oid = k.conrelid
               JOIN pg_class parent ON parent.oid = k.confrelid
               JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
              WHERE k.contype = 'f' AND child.oid <> parent.oid"
        );
        // $referencedBy[t]: the listed tables that reference t; they are emptied before t.
        $referencedBy = array_fill_keys($tables, []);
        foreach ($edges as $edge) {
            if (isset($referencedBy[$edge['parent']], $referencedBy[$edge['child']])) {
                $referencedBy[$edge['parent']][] = (string) $edge['child'];
            }
        }
        $ordered = [];
        $left = $tables;
        while ($left !== []) {
            $ready = array_values(array_filter($left, static fn (string $table): bool
                => array_diff($referencedBy[$table], $ordered) === []));
            if ($ready === []) {
                $ready = $left;
            }
            foreach ($ready as $table) {
                $ordered[] = $table;
            }
            $left = array_values(array_diff($left, $ready));
        }

        return $ordered;
    }

    /**
     * Runs $work under the session advisory lock shared by maintenance and reset; null when another holder has it.
     *
     * @template T
     * @param callable(): T $work
     * @return T|null
     */
    private function underLock(callable $work): mixed
    {
        if ((int) $this->connection()->fetchOne('SELECT CASE WHEN pg_try_advisory_lock(?) THEN 1 ELSE 0 END', [self::LOCK_KEY]) !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            $this->connection()->fetchOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }
}

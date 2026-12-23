<?php

/**
 * Restores one backup into the install's own database, in place and in one transaction.
 *
 * No other database is created, renamed or touched, and nothing needs root: the restore runs as the install's database
 * account through psql --single-transaction. Steps, under the backup folder's lock:
 * 1. the dump's SHA-256 must match its manifest;
 * 2. a verified pre-restore backup of the current database is made (nothing is changed if it fails);
 * 3. pg_restore writes the archive as SQL, without the schema and extension entries the database already has, and
 *    without owners or grants;
 * 4. psql runs, in one transaction, a prelude that drops this database's own tables, views, sequences, routines and
 *    types (never an extension's), then that SQL. Any error rolls the whole transaction back and the database is
 *    unchanged. A lock timeout stops it rather than waiting behind a worker;
 * 5. tools/bootstrap-database.php brings an older schema up to date and synchronizes the shipped catalog packs.
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

use RuntimeException;
use Synth\Core\Entities\System\DatabaseAdmin;

final class BackupRestore
{
    private const LOCK_TIMEOUT = '30s';

    /** Drops every object of the listed schemas that no extension owns. :schemas becomes the quoted schema array. */
    private const PRELUDE = <<<'SQL'
        DO $restore$
        DECLARE item record;
        BEGIN
          -- Each loop re-checks the oid: a CASCADE drop earlier in the loop may already have removed the object.
          FOR item IN SELECT c.oid, c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = ANY (:schemas) AND c.relkind IN ('v', 'm', 'r', 'p', 'f', 'S')
                AND NOT (c.relkind IN ('r', 'p') AND c.relispartition)
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
              ORDER BY CASE c.relkind WHEN 'v' THEN 0 WHEN 'm' THEN 0 WHEN 'S' THEN 2 ELSE 1 END
          LOOP
            IF EXISTS (SELECT 1 FROM pg_class WHERE oid = item.oid) THEN
              EXECUTE format('DROP %s %s CASCADE', CASE item.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW'
                WHEN 'f' THEN 'FOREIGN TABLE' WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END, item.oid::regclass);
            END IF;
          END LOOP;
          FOR item IN SELECT p.oid, p.prokind FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = ANY (:schemas) AND p.prokind IN ('f', 'p', 'a')
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
          LOOP
            IF EXISTS (SELECT 1 FROM pg_proc WHERE oid = item.oid) THEN
              EXECUTE format('DROP %s %s CASCADE', CASE item.prokind WHEN 'a' THEN 'AGGREGATE' ELSE 'ROUTINE' END, item.oid::regprocedure);
            END IF;
          END LOOP;
          FOR item IN SELECT t.oid FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace
              LEFT JOIN pg_class c ON c.oid = t.typrelid
              WHERE n.nspname = ANY (:schemas) AND (t.typtype IN ('e', 'd', 'r') OR (t.typtype = 'c' AND c.relkind = 'c'))
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_type'::regclass AND d.objid = t.oid AND d.deptype = 'e')
          LOOP
            IF EXISTS (SELECT 1 FROM pg_type WHERE oid = item.oid) THEN
              EXECUTE format('DROP TYPE %s CASCADE', item.oid::regtype);
            END IF;
          END LOOP;
        END
        $restore$;

        SQL;

    /**
     * @param array{host: string, port: string, dbname: string, username: string, password: string} $settings
     */
    public function __construct(private readonly array $settings, private readonly BackupStore $store, private readonly string $engine)
    {
    }

    /**
     * Restores one backup and returns the safety backup's id and whether migrations ran.
     *
     * @return array{safety_backup_id: string, migrated: bool, migration_message: string}
     * @throws BackupBusy When another backup or restore is running.
     * @throws RuntimeException When any step fails; the database is then unchanged, unless only the migration failed.
     */
    public function restore(string $id, bool $migrate): array
    {
        $lock = $this->store->lockHandle();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup or restore is running.');
            }
            $manifest = $this->store->manifest($id);
            $dump = $this->store->dump($id);
            if ($manifest === null || $dump === null) {
                throw new RuntimeException('The backup is missing or damaged.');
            }
            if (!hash_equals($manifest['sha256'], (string) hash_file('sha256', $dump))) {
                throw new RuntimeException('The backup file does not match its checksum; it was not restored.');
            }
            $safety = (new BackupRunner($this->settings, $this->store))->runLocked('pre-restore', 'Before restoring ' . $id, true);
            $this->store->prune('pre-restore', BackupStore::KEEP_SAFETY, $id);
            $this->apply($dump, $safety['id']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $message = '';
        if ($migrate) {
            $message = $this->migrate();
        }

        return ['safety_backup_id' => $safety['id'], 'migrated' => $migrate && $message === '', 'migration_message' => $message];
    }

    /** Writes the restore SQL beside the backups and runs it with the prelude in one psql transaction. */
    private function apply(string $dump, string $safetyId): void
    {
        $work = $this->store->createTemporary('restore-' . bin2hex(random_bytes(6)));
        try {
            $schemas = DatabaseAdmin::schemaNames();
            $listing = PgTools::execute([PgTools::program('pg_restore'), '--list', $dump], 'pg_restore --list', [], true);
            $kept = [];
            foreach (preg_split('/\R/', $listing) ?: [] as $line) {
                // The database already has its schemas and extensions; restoring them, or their
                // comments (listed as "COMMENT - EXTENSION name"), needs rights the install lacks.
                if (preg_match('/\A\d+;\s+\d+\s+\d+\s+(?:COMMENT\s+-\s+)?(SCHEMA|EXTENSION)\s+(?:-\s+)?(\S+)/', $line, $entry) === 1
                    && ($entry[1] === 'EXTENSION' || in_array($entry[2], $schemas, true))) {
                    continue;
                }
                $kept[] = $line;
            }
            PgTools::writeFile($work . '/restore.list', implode("\n", $kept) . "\n");
            PgTools::execute([PgTools::program('pg_restore'), '--no-owner', '--no-privileges', '--use-list=' . $work . '/restore.list',
                '--file=' . $work . '/restore.sql', $dump], 'pg_restore');
            $quoted = "ARRAY['" . implode("', '", array_map(static fn (string $name): string => str_replace("'", "''", $name), $schemas)) . "']::text[]";
            PgTools::writeFile($work . '/prelude.sql', str_replace(':schemas', $quoted, self::PRELUDE));
            // Without the warning level, the prelude's DROP notices fill the captured message and hide the real error.
            PgTools::execute(array_merge([PgTools::program('psql'), '--no-psqlrc', '--quiet', '--set=ON_ERROR_STOP=1', '--single-transaction',
                '--file=' . $work . '/prelude.sql', '--file=' . $work . '/restore.sql'], PgTools::connection($this->settings)),
                'psql restore', ['PGPASSWORD' => $this->settings['password'], 'PGOPTIONS' => '-c client_min_messages=warning -c lock_timeout=' . self::LOCK_TIMEOUT]);
        } catch (\Throwable $error) {
            throw new RuntimeException('The restore was rolled back and the database is unchanged. The safety backup '
                . $safetyId . ' was kept. ' . $error->getMessage(), 0, $error);
        } finally {
            $this->store->discard($work);
        }
    }

    /** Runs the schema bootstrap and catalog sync after a restore; returns '' on success or what went wrong. */
    private function migrate(): string
    {
        try {
            // The web server's own SYNTH_* settings (Apache SetEnv) go along; conf.php is read by the script itself.
            $environment = array_filter(getenv(), static fn ($value, $key): bool => is_string($key) && str_starts_with($key, 'SYNTH_'),
                ARRAY_FILTER_USE_BOTH);
            PgTools::execute([PgTools::program('php'), $this->engine . 'tools/bootstrap-database.php'], 'Schema update', $environment);
        } catch (\Throwable $error) {
            return 'The backup was restored, but bringing its schema and catalog content up to date failed: ' . $error->getMessage();
        }

        return '';
    }
}

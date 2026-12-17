<?php

namespace Synth\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use Synth\Migrations\Version20261117000000 as LegacyBaseline;
use Synth\Migrations\Version20261208130000 as DiaryConsent;
use Synth\Migrations\Version20261221110000 as EditorMemory;
use Synth\Migrations\Version20261228110000 as HistoryWriters;
use Synth\Migrations\Version20261228120000 as GameRemoval;

// The one owner of versioned schema changes. tools/bootstrap-database.php comes here. It uses its own
// transaction-capable PostgreSQL connection, never the shared-session read adapter (which refuses transactions
// and must not end a legacy-owned one). Every invocation holds one session advisory lock for its whole run, so
// concurrent runs go one at a time; a killed run releases the lock with its session and its open migration
// transaction rolls back.
final class SchemaMigrations
{
    public const METADATA_TABLE = 'synth_meta.doctrine_migration_versions';
    private const LOCK_NAME = 'synth-schema-migrations';
    // Snapshot compatibility metadata. The only supported source is the synth application schema; a new metadata
    // layout needs a new format value, never a reinterpretation of this one.
    public const SNAPSHOT_FORMAT = 'synth-schema-snapshot.v1';
    public const SNAPSHOT_SCHEMA = 'synth';

    private bool $locked = false;

    /** @param list<class-string> $additionalMigrations */
    private function __construct(private readonly Connection $connection, private readonly int $lockWaitSeconds,
        private readonly array $additionalMigrations) {}

    /**
     * $additionalMigrations is for tests only: already-declared migration classes registered beside this tree's, so a
     * later migration can be proven against the owner without shipping one.
     *
     * @param array{host:string,port:string,dbname:string,username:string,password:string} $settings
     * @param list<class-string> $additionalMigrations
     */
    public static function connect(#[\SensitiveParameter] array $settings, int $lockWaitSeconds = 1800,
        array $additionalMigrations = []): self
    {
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new \RuntimeException('SYNTH server production dependencies are missing; run composer install --no-dev in the server root');
        }
        require_once $autoload;
        require_once __DIR__.'/migrations/Version20261117000000.php';

        try {
            $connection = DriverManager::getConnection([
                'driver' => 'pgsql',
                'host' => $settings['host'],
                'port' => (int) $settings['port'],
                'dbname' => $settings['dbname'],
                'user' => $settings['username'],
                'password' => $settings['password'],
                'application_name' => 'synth-schema-migrations',
            ]);
            $connection->executeStatement('SET search_path TO synth, synth_meta, public');
        } catch (\Throwable) {
            // Driver messages can carry connection details; the caller gets a fixed message.
            throw new \RuntimeException('SYNTH schema migrations could not open their database connection');
        }
        return new self($connection, max(0, $lockWaitSeconds), array_values($additionalMigrations));
    }

    /**
     * $settings with host, port and database taken from the runtime sql session's own connection. The session class can
     * leave the port to libpq and the test adapter ignores every setting, so this is the database the runtime
     * and gate act on.
     */
    public static function settingsForLegacySession(object $legacy, #[\SensitiveParameter] array $settings): array
    {
        $link = $legacy->getCatalogueSqlConnection();
        $host = strval(pg_host($link));
        return array_merge($settings, [
            'host' => $host !== '' ? $host : $settings['host'],
            'port' => strval(pg_port($link)) !== '' ? strval(pg_port($link)) : $settings['port'],
            'dbname' => strval(pg_dbname($link)),
        ]);
    }

    /**
     * Brings the database to the latest migration and returns the recorded versions. Records this tree does not
     * contain are refused before anything changes. An empty database (LegacyBaseline::isEmptyDatabase) gets the
     * baseline migration, which installs its frozen schema and seeds in the same transaction as every later migration
     * and the version records. Any other database with no records is only accepted if it already is the complete
     * baseline or the verified editor schema after ledger rollback. The baseline migration refuses partial or
     * drifted legacy installs. The retained editor schema has its own stricter recognition path below. Otherwise
     * the recorded baseline alone is checked against the frozen contract before pending migrations run.
     *
     * @return list<string>
     */
    public function migrate(): array
    {
        return $this->underLock(function (): array {
            $factory = $this->factory();
            $recorded = $this->refuseUnknownRecords($factory);
            if ($recorded === [] && LegacyBaseline::isEmptyDatabase($this->connection)) {
                return $this->migrateTo($factory, 'latest', true);
            }
            // A rollback removes a suffix. A hole could otherwise replay a one-time upgrade
            // against a later installation whose consent records have been lost.
            $known = $this->knownVersions($factory);
            sort($known, SORT_STRING);
            if ($recorded !== array_slice($known, 0, count($recorded))) {
                throw new \RuntimeException('Cannot recover an inconsistent migration ledger.');
            }
            if (!in_array(EditorMemory::class, $recorded, true)
                && $this->connection->fetchOne("SELECT to_regclass('public.core_npc_editor_memory') IS NOT NULL")) {
                return $this->migrateTo($factory, 'latest', recoverEditorSchema: true);
            }
            if ($recorded === [LegacyBaseline::class]) {
                $problems = LegacyBaseline::problems($this->connection);
                if ($problems !== []) {
                    throw new \RuntimeException('The database no longer matches its recorded baseline and is not repaired automatically: '
                        .implode('; ', $problems));
                }
            }
            return $this->migrateTo($factory, 'latest');
        });
    }

    /**
     * Reverts recorded migrations down to $version ('first' removes every record). Only Doctrine migrations run;
     * reverting the baseline removes its record and leaves the schema and rows untouched.
     *
     * @return list<string>
     */
    public function revertTo(string $version): array
    {
        return $this->underLock(function () use ($version): array {
            $factory = $this->factory();
            $this->refuseUnknownRecords($factory);
            return $this->migrateTo($factory, $version);
        });
    }

    /**
     * Snapshot compatibility guard for a future capture of $source, which must be the synth schema. Under the owner's
     * lock and in one owner transaction it reads the live ledger once (refused when missing, empty or holding a
     * version this tree does not contain) and calls $capture with the metadata the snapshot must store beside it and
     * this owner's connection. Nothing is written here: storing the metadata and copying the schema belong to the
     * future capture, which has no dedicated column yet.
     *
     * Trusted callback contract (here and in restoreSnapshot): callbacks run on this owner's connection inside the
     * owner's DBAL transaction, while its session advisory lock is held. The owner commits when the last callback
     * returns and before it unlocks, and rolls back when one throws. Callbacks must not begin, commit or roll back
     * transactions, close or reconfigure the connection, release the lock, change the migration ledger, or call
     * another owner entry (nesting is refused).
     *
     * @template T
     * @param callable(array{format:string,schema:string,migration_versions:list<string>}, Connection):T $capture
     * @return T
     */
    public function captureSnapshot(string $source, callable $capture): mixed
    {
        if ($source !== self::SNAPSHOT_SCHEMA) {
            throw new \RuntimeException('Snapshots are captured only from the synth schema');
        }
        return $this->underSnapshotTransaction(fn (): mixed => $capture($this->snapshotMetadata(), $this->connection));
    }

    /**
     * Snapshot compatibility guard for a future restore. Under the owner's lock and in one owner transaction it reads
     * the live ledger once (refused like captureSnapshot), then calls $readTarget, which must only read the target
     * snapshot's rows, lock them (SELECT ... FOR UPDATE) and return them as an array whose 'metadata' is what capture
     * stored. Unless that metadata equals capture's metadata for the live ledger, the restore is refused and $restore
     * never runs; otherwise $restore receives that same checked target. The metadata is compared as an object: the
     * order of its top-level keys is ignored (a JSONB round trip may reorder them), but the field set, the scalar
     * types and values and the ordered version list must match exactly. Both follow captureSnapshot's callback
     * contract.
     *
     * @template T
     * @param callable(Connection):array{metadata:mixed} $readTarget
     * @param callable(array{metadata:mixed}, Connection):T $restore
     * @return T
     */
    public function restoreSnapshot(callable $readTarget, callable $restore): mixed
    {
        return $this->underSnapshotTransaction(function () use ($readTarget, $restore): mixed {
            $expected = $this->snapshotMetadata();
            $target = $readTarget($this->connection);
            if (!is_array($target) || self::canonicalObject($target['metadata'] ?? null) !== self::canonicalObject($expected)) {
                throw new \RuntimeException('The snapshot does not match the schema migrations of this database and is not restored');
            }
            return $restore($target, $this->connection);
        });
    }

    /**
     * Read-only readiness of the migration ledger against this tree, for health checks. It takes no lock, creates
     * nothing (no ensureInitialized()) and runs no migration. 'missing': no version table or no record; 'unknown': a
     * record this tree does not contain (checked first); 'pending': a known migration is not recorded yet.
     *
     * @return array{state:'current'|'missing'|'pending'|'unknown',known:int,recorded:int,pending:int,unknown:int}
     */
    public function status(): array
    {
        $known = $this->knownVersions($this->factory());
        $recorded = $this->recordedVersions();
        $unknown = array_diff($recorded, $known);
        $pending = array_diff($known, $recorded);
        $state = 'current';
        if ($unknown !== []) $state = 'unknown';
        elseif ($recorded === []) $state = 'missing';
        elseif ($pending !== []) $state = 'pending';
        return ['state' => $state, 'known' => count($known), 'recorded' => count($recorded),
            'pending' => count($pending), 'unknown' => count($unknown)];
    }

    /** @return list<string> */
    public function recordedVersions(): array
    {
        if (!$this->metadataTableExists()) return [];
        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT version FROM '.self::METADATA_TABLE.' ORDER BY version'));
    }

    // Call first in the runtime transaction. Check the ledger in a fresh statement after excluding
    // migration runs, so a downgrade that just committed cannot leave us on its previous snapshot.
    public static function pinRecordedVersion(Connection $db, string $version): bool
    {
        if (!$db->fetchOne("SELECT (current_setting('transaction_isolation') = 'read committed'
                AND pg_try_advisory_xact_lock_shared(hashtextextended(?, 0)))::int", [self::LOCK_NAME])) {
            return false;
        }
        if (!$db->fetchOne("SELECT 1 FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname='synth_meta' AND c.relname='doctrine_migration_versions' AND c.relkind IN ('r','p')
                  AND has_schema_privilege(n.oid,'USAGE') AND has_table_privilege(c.oid,'SELECT')")) {
            return false;
        }
        return (bool) $db->fetchOne('SELECT 1 FROM '.self::METADATA_TABLE.' WHERE version=?', [$version]);
    }

    public function close(): void
    {
        $this->releaseLock();
        $this->connection->close();
    }

    private function factory(): DependencyFactory
    {
        $configuration = require __DIR__.'/migrations.php';
        if ($this->additionalMigrations !== []) $configuration['migrations'] = $this->additionalMigrations;
        return DependencyFactory::fromConnection(
            new ConfigurationArray($configuration),
            new ExistingConnection($this->connection)
        );
    }

    // A record this source tree does not know means the code is older than the database. Refuse before any
    // migration can touch it. Returns the recorded versions it checked.
    /** @return list<string> */
    private function refuseUnknownRecords(DependencyFactory $factory): array
    {
        $known = $this->knownVersions($factory);
        $recorded = $this->recordedVersions();
        $unknown = array_values(array_diff($recorded, $known));
        if ($unknown !== []) {
            throw new \RuntimeException('The database records schema migrations this SYNTH server version does not contain: '
                .implode(', ', $unknown));
        }
        return $recorded;
    }

    /** @return list<string> */
    private function knownVersions(DependencyFactory $factory): array
    {
        return array_map(static fn ($m): string => (string) $m->getVersion(),
            $factory->getMigrationRepository()->getMigrations()->getItems());
    }

    // A ledger rollback leaves the editor constraint in place even with occupied notes. The frozen baseline
    // cannot recognize that definition. Prove the complete replacement contract before recognizing either endpoint.
    private function recoverEditorSchema(DependencyFactory $factory): void
    {
        $db = $this->connection;
        $db->executeStatement('LOCK TABLE public.core_history_event, public.core_npc_editor_memory IN SHARE MODE');
        require_once __DIR__.'/SchemaCheck.php';
        $check = SchemaCheck::forTree();
        $manifest = $check->loadManifest();
        // Never infer a later migration (including a data-only migration) from the editor schema.
        $entries = array_filter($manifest['migrations'], static fn (string $name): bool =>
            $name <= 'Version20261221110000', ARRAY_FILTER_USE_KEY);
        ksort($entries, SORT_STRING);
        if (array_key_last($entries) !== 'Version20261221110000' || count(array_column($entries, 'structure')) !== count($entries)) {
            throw new \RuntimeException('Missing structure evidence for editor schema recovery.');
        }
        // A ledger rollback can retain the newer removal constraint. Verify the whole replacement
        // before accepting it here. Doctrine must still replay the writer guards and archive migration.
        $db->executeStatement('LOCK TABLE public.core_event_removal IN SHARE MODE');
        if ($db->fetchOne("SELECT 1 FROM pg_attribute WHERE attrelid = 'public.core_event_removal'::regclass
                AND attname IN ('game_archive', 'invalidated_at') AND NOT attisdropped")) {
            $archive = $manifest['migrations']['Version20261228120000'] ?? [];
            if (($archive['structure']['entries'] ?? null) !== 3) {
                throw new \RuntimeException('Missing game archive recovery evidence.');
            }
            $entries['Version20261228120000'] = $archive;
        }
        $recorded = $this->recordedVersions();
        $missing = array_diff($check->expectedStructure(['migrations' => $entries]), $check->liveStructure($db));
        $problems = [];
        if ($missing !== []) {
            $problems[] = count($missing).' baseline structure entries are missing or changed: '.implode('; ', array_slice($missing, 0, 5));
        } else {
            if ($db->fetchOne('SHOW server_encoding') !== 'UTF8') $problems[] = 'database encoding is not UTF8';
            if ((int) $db->fetchOne("SELECT count(*) FROM pg_extension WHERE extname IN ('vector', 'pg_trgm')") !== 2) {
                $problems[] = 'required database extensions are missing';
            }
            // The inventory records the tsvector type but omits the stored expression.
            $expression = $db->fetchOne(<<<'SQL'
                SELECT pg_get_expr(d.adbin, d.adrelid)
                FROM pg_attribute a JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                WHERE a.attrelid = 'public.core_npc_editor_memory'::regclass AND a.attname = 'native_vec'
                  AND a.attgenerated = 's'
                SQL);
            if ($expression !== "to_tsvector('english'::regconfig, body)") $problems[] = 'unexpected editor search expression';
            // The immutable baseline exposes these checks only through problems(), which skips them on
            // any structure difference. Reuse the frozen methods and their exact seed lists without copying them.
            foreach (['versionShortfalls', 'seedProblems'] as $method) {
                $problems = [...$problems, ...(new \ReflectionMethod(LegacyBaseline::class, $method))->invoke(null, $db)];
            }
        }
        if ($problems !== []) {
            $prefix = $recorded === [LegacyBaseline::class] ? 'The database no longer matches its recorded baseline' : 'Baseline verification failed';
            throw new \RuntimeException($prefix.': '.implode('; ', $problems));
        }
        // Only the frozen baseline and the occupied editor schema cannot run again. Doctrine must
        // execute missing predecessors, including data cleanup, views and triggers outside the inventory.
        foreach (array_diff([LegacyBaseline::class, EditorMemory::class], $recorded) as $version) {
            $factory->getMetadataStorage()->complete(new ExecutionResult(new Version($version), executedAt: new \DateTimeImmutable()));
        }
    }

    // An existing consent table means the one-time upgrade grants have already been considered.
    // Replay the frozen DDL only. An absent grant can be a revocation, even with diaries still enabled.
    private function recoverDiaryConsent(DependencyFactory $factory): void
    {
        $db = $this->connection;
        if (in_array(DiaryConsent::class, $this->recordedVersions(), true)) return;
        if (!$db->fetchOne("SELECT to_regclass('public.core_wait_diary_consent') IS NOT NULL")) {
            // A spend function or the following migration rules out a first-time consent upgrade.
            if ($db->fetchOne("SELECT to_regprocedure('public.core_wait_diary_consent_spend()') IS NOT NULL
                OR to_regclass('public.core_npc_private_thought') IS NOT NULL")) {
                throw new \RuntimeException('Cannot recover missing diary consent records.');
            }
            return;
        }

        $db->executeStatement('LOCK TABLE public.core_wait_diary_consent IN SHARE MODE');
        require_once __DIR__.'/SchemaCheck.php';
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261208130000'] ?? null;
        if (!isset($entry['structure']) || array_diff($check->expectedStructure(['migrations' => [$entry]]), $check->liveStructure($db))) {
            throw new \RuntimeException('Cannot recover an inconsistent diary consent schema.');
        }
        $statements = DiaryConsent::statements();
        if (!str_starts_with(array_pop($statements), 'INSERT INTO public.core_wait_diary_consent ')) {
            throw new \RuntimeException('Unexpected diary consent upgrade.');
        }
        foreach ($statements as $statement) $db->executeStatement($statement);
        $factory->getMetadataStorage()->complete(new ExecutionResult(new Version(DiaryConsent::class), executedAt: new \DateTimeImmutable()));
    }

    // One owner transaction around the version table and the plan: with $createMetadataSchema (an empty database) the
    // synth_meta schema the version table lives in, then the table, every migration and its record commit together or
    // not at all. Doctrine's all-or-nothing and per-migration transactions nest inside it as savepoints, and a failure
    // anywhere rolls the database back to where it started, so a rerun finds the same state.
    /** @return list<string> */
    private function migrateTo(DependencyFactory $factory, string $target, bool $createMetadataSchema = false,
        bool $recoverEditorSchema = false): array
    {
        $this->connection->transactional(function () use ($factory, $target, $createMetadataSchema, $recoverEditorSchema): void {
            if ($createMetadataSchema) $this->connection->executeStatement('CREATE SCHEMA IF NOT EXISTS synth_meta');
            $factory->getMetadataStorage()->ensureInitialized();
            if ($recoverEditorSchema) $this->recoverEditorSchema($factory);
            if ($target === 'latest' && !$createMetadataSchema) $this->recoverDiaryConsent($factory);
            $version = in_array($target, ['latest', 'first'], true)
                ? $factory->getVersionAliasResolver()->resolveVersionAlias($target)
                : new Version($target);
            $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($version);
            // All-or-nothing: the plan and its version records commit together or not at all.
            $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
            if ($target === 'latest') {
                $this->verifyHistoryStorage();
                require_once __DIR__.'/SchemaCheck.php';
                SchemaCheck::verifyFactionStorage($this->connection, includeExport: true);
                // Reject incomplete ownership storage even when its version was already recorded.
                $this->connection->executeStatement(
                    'LOCK TABLE public.core_native_globals_edit, public.core_native_profiles_edit IN SHARE MODE'
                );
                $this->connection->executeStatement('LOCK TABLE public.core_dialogue_utterance IN SHARE UPDATE EXCLUSIVE MODE');
                $this->connection->executeStatement(
                    'LOCK TABLE public.core_actor_identity, public.core_bgl_enrollment, public.core_bgl_position_snapshot IN SHARE MODE'
                );
                $check = SchemaCheck::forTree();
                $migrations = $check->loadManifest()['migrations'];
                $live = $check->liveStructure($this->connection);
                // Validate both grants and writer exclusion even when Doctrine skipped the recorded version.
                $snapshot = $check->expectedStructure(['migrations' => [$migrations['Version20261229180000']]]);
                if (!$snapshot || array_diff($snapshot, $live)) {
                    throw new \RuntimeException('Background Life snapshot storage or ownership guards do not match the migration.');
                }
                foreach (['Globals' => 'Version20261229150000', 'Profiles' => 'Version20261229170000'] as $name => $version) {
                    $expected = $check->expectedStructure(['migrations' => [$migrations[$version]]]);
                    $prefix = 'public|core_native_'.strtolower($name).'_edit|';
                    $actual = array_filter($live, static fn (string $line): bool =>
                        str_starts_with(explode('|', $line, 2)[1], $prefix));
                    if (!$expected || count($actual) !== count($expected) || array_diff($expected, $actual)) {
                        throw new \RuntimeException("Native $name storage does not match its migration.");
                    }
                }
                // A recorded migration skips up(). Refuse missing or altered evidence columns on every bootstrap.
                $entry = $migrations['Version20261229160000'];
                $expected = $check->expectedStructure(['migrations' => [$entry]]);
                // Keep pruning independent of speech history, including on a lost-ledger replay.
                $foreignKey = $this->connection->fetchOne(<<<'SQL'
                    SELECT 1 FROM pg_catalog.pg_constraint c
                    JOIN pg_catalog.pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
                    WHERE c.conrelid = 'public.core_dialogue_utterance'::regclass AND c.contype = 'f'
                      AND a.attname IN ('prompt_call_id', 'prompt_plan_sha256')
                    LIMIT 1
                    SQL);
                if ($foreignKey || count($expected) !== 2 || array_diff($expected, $live)) {
                    throw new \RuntimeException('Dialogue call evidence does not match its migration.');
                }
                $this->connection->executeStatement('LOCK TABLE public.core_context_checkpoint IN SHARE MODE');
                if (!SchemaCheck::checkpointGuardValid($this->connection)) {
                    throw new \RuntimeException('Server checkpoint storage guard does not match its migration.');
                }
            }
        });
        return $this->recordedVersions();
    }

    // Retained ledger entries can skip trigger installation. Verify all guards before committing the ledger.
    private function verifyHistoryStorage(): void
    {
        $this->connection->executeStatement('LOCK TABLE public.core_history_event, public.core_runtime_context,
            public.core_runtime_session, public.core_event_removal IN ROW EXCLUSIVE MODE');
        $body = explode('$guard$', HistoryWriters::statements()[0])[1];
        $restore = explode('$guard$', GameRemoval::RESTORE_GUARD)[1];
        if ((int) $this->connection->fetchOne(<<<'SQL'
            SELECT count(*) FROM pg_class c
             WHERE c.oid IN ('public.core_history_event'::regclass, 'public.core_runtime_context'::regclass,
                             'public.core_runtime_session'::regclass, 'public.core_event_removal'::regclass)
               AND c.relkind = 'r' AND c.relpersistence = 'p'
               AND EXISTS (
                   SELECT FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
                    WHERE t.tgrelid = c.oid AND t.tgqual IS NULL AND t.tgattr = ''::int2vector
                      AND t.tgenabled IN ('O', 'A') AND t.tgnargs = 0
                      AND p.prolang = (SELECT oid FROM pg_language WHERE lanname = 'plpgsql')
                      AND CASE WHEN c.oid = 'public.core_event_removal'::regclass THEN
                          t.tgname = 'synth_game_restore_guard' AND t.tgtype = 19
                          AND p.oid = to_regprocedure('public.synth_game_restore_guard()') AND p.prosrc = ?
                      ELSE
                          t.tgname = 'synth_recent_history_writer' AND t.tgtype = 31
                          AND p.oid = to_regprocedure('public.synth_recent_history_writer()') AND p.prosrc = ?
                      END
               )
            SQL, [$restore, $body]) !== 4) {
            throw new \RuntimeException('Recent history requires durable tables and writer and restore guards.');
        }
    }

    private function metadataTableExists(): bool
    {
        return (int) $this->connection->fetchOne(
            "SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE n.nspname = 'synth_meta' AND c.relname = 'doctrine_migration_versions' AND c.relkind IN ('r', 'p')"
        ) === 1;
    }

    // The canonical metadata for the live ledger: present, nonempty and fully known to this tree, its versions in byte
    // order (the database's ORDER BY follows its collation, which can differ between installs).
    /** @return array{format:string,schema:string,migration_versions:list<string>} */
    private function snapshotMetadata(): array
    {
        $versions = $this->refuseUnknownRecords($this->factory());
        if ($versions === []) {
            throw new \RuntimeException('This database records no schema migrations; snapshots need the migration ledger');
        }
        sort($versions, SORT_STRING);
        return ['format' => self::SNAPSHOT_FORMAT, 'schema' => self::SNAPSHOT_SCHEMA, 'migration_versions' => $versions];
    }

    // Snapshot metadata as an object: only its top-level keys are put in byte order. Values, including the ordered
    // version list, are left untouched, so the strict comparison still checks every type, value and list position.
    private static function canonicalObject(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value, SORT_STRING);
        }
        return $value;
    }

    // The owner lock around one DBAL transaction: committed before the lock is released, rolled back on a throw.
    /** @template T @param \Closure():T $work @return T */
    private function underSnapshotTransaction(\Closure $work): mixed
    {
        return $this->underLock(fn (): mixed => $this->connection->transactional($work));
    }

    /** @template T @param callable():T $work @return T */
    private function underLock(callable $work): mixed
    {
        // Nesting would re-enter the session lock and release it with the inner entry, before the outer one ends.
        if ($this->locked) {
            throw new \RuntimeException('SYNTH schema migration entries cannot be nested');
        }
        $this->acquireLock();
        try {
            return $work();
        } finally {
            $this->releaseLock();
        }
    }

    // Session-level, not transaction-level: the lock must span the whole run, including the migration transaction's
    // commit. Polling keeps the wait bounded without a server-side lock_timeout.
    private function acquireLock(): void
    {
        $deadline = microtime(true) + $this->lockWaitSeconds;
        while (true) {
            if ((int) $this->connection->fetchOne(
                'SELECT CASE WHEN pg_try_advisory_lock(hashtextextended(?, 0)) THEN 1 ELSE 0 END', [self::LOCK_NAME]) === 1) {
                $this->locked = true;
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException('Another SYNTH schema migration is still running; retry after it finishes');
            }
            usleep(250000);
        }
    }

    private function releaseLock(): void
    {
        if (!$this->locked) return;
        $this->locked = false;
        try {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [self::LOCK_NAME]);
        } catch (\Throwable) {
            // Closing the session releases a session lock; close() always follows.
        }
    }
}

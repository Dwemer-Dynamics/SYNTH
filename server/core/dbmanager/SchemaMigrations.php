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
use Synth\Migrations\Version00000000000001 as ReleaseBaseline;

// The one owner of versioned schema changes. tools/bootstrap-database.php comes here. It uses its own
// transaction-capable PostgreSQL connection, never the shared-session read adapter (which refuses transactions
// and must not end a legacy-owned one). Every invocation holds one session advisory lock for its whole run, so
// concurrent runs go one at a time; a killed run releases the lock with its session and its open migration
// transaction rolls back.
final class SchemaMigrations
{
    public const METADATA_TABLE = 'synth_meta.doctrine_migration_versions';
    public const BASELINE_VERSION = ReleaseBaseline::class;
    public const LEGACY_PRE_1_0_FINAL_VERSION = 'Synth\\Migrations\\Version20270309100000';
    private const LOCK_NAME = 'synth-schema-migrations';
    public const SNAPSHOT_FORMAT = 'synth-schema-snapshot.v1';
    public const SNAPSHOT_SCHEMA = 'synth';

    /** @var list<string> Exact 117 pre-1.0 migrations eligible for in-place 1.0.0 baseline ledger re-stamping. */
    public const LEGACY_PRE_1_0_VERSIONS = [
        'Synth\\Migrations\\Version20261117000000',
        'Synth\\Migrations\\Version20261117100000',
        'Synth\\Migrations\\Version20261120100000',
        'Synth\\Migrations\\Version20261120110000',
        'Synth\\Migrations\\Version20261120120000',
        'Synth\\Migrations\\Version20261208120000',
        'Synth\\Migrations\\Version20261208130000',
        'Synth\\Migrations\\Version20261208140000',
        'Synth\\Migrations\\Version20261208150000',
        'Synth\\Migrations\\Version20261208160000',
        'Synth\\Migrations\\Version20261208170000',
        'Synth\\Migrations\\Version20261208180000',
        'Synth\\Migrations\\Version20261209100000',
        'Synth\\Migrations\\Version20261209190000',
        'Synth\\Migrations\\Version20261209200000',
        'Synth\\Migrations\\Version20261209210000',
        'Synth\\Migrations\\Version20261210093700',
        'Synth\\Migrations\\Version20261210094500',
        'Synth\\Migrations\\Version20261210130000',
        'Synth\\Migrations\\Version20261210140000',
        'Synth\\Migrations\\Version20261210150000',
        'Synth\\Migrations\\Version20261211100000',
        'Synth\\Migrations\\Version20261212100000',
        'Synth\\Migrations\\Version20261213024000',
        'Synth\\Migrations\\Version20261213120000',
        'Synth\\Migrations\\Version20261213170000',
        'Synth\\Migrations\\Version20261214100000',
        'Synth\\Migrations\\Version20261215024000',
        'Synth\\Migrations\\Version20261215100000',
        'Synth\\Migrations\\Version20261216100000',
        'Synth\\Migrations\\Version20261217100000',
        'Synth\\Migrations\\Version20261218100000',
        'Synth\\Migrations\\Version20261219100000',
        'Synth\\Migrations\\Version20261219110000',
        'Synth\\Migrations\\Version20261220120720',
        'Synth\\Migrations\\Version20261221110000',
        'Synth\\Migrations\\Version20261222110000',
        'Synth\\Migrations\\Version20261222120000',
        'Synth\\Migrations\\Version20261222130000',
        'Synth\\Migrations\\Version20261224120000',
        'Synth\\Migrations\\Version20261225100000',
        'Synth\\Migrations\\Version20261226100000',
        'Synth\\Migrations\\Version20261227120000',
        'Synth\\Migrations\\Version20261228110000',
        'Synth\\Migrations\\Version20261228120000',
        'Synth\\Migrations\\Version20261228130000',
        'Synth\\Migrations\\Version20261228140000',
        'Synth\\Migrations\\Version20261228150000',
        'Synth\\Migrations\\Version20261229104000',
        'Synth\\Migrations\\Version20261229114700',
        'Synth\\Migrations\\Version20261229123000',
        'Synth\\Migrations\\Version20261229130000',
        'Synth\\Migrations\\Version20261229140000',
        'Synth\\Migrations\\Version20261229150000',
        'Synth\\Migrations\\Version20261229160000',
        'Synth\\Migrations\\Version20261229170000',
        'Synth\\Migrations\\Version20261229180000',
        'Synth\\Migrations\\Version20261229190000',
        'Synth\\Migrations\\Version20261229200000',
        'Synth\\Migrations\\Version20261229210000',
        'Synth\\Migrations\\Version20261230100000',
        'Synth\\Migrations\\Version20261230110000',
        'Synth\\Migrations\\Version20261230120000',
        'Synth\\Migrations\\Version20261231100000',
        'Synth\\Migrations\\Version20270101100000',
        'Synth\\Migrations\\Version20270101110000',
        'Synth\\Migrations\\Version20270102100000',
        'Synth\\Migrations\\Version20270103100000',
        'Synth\\Migrations\\Version20270103110000',
        'Synth\\Migrations\\Version20270104100000',
        'Synth\\Migrations\\Version20270104110000',
        'Synth\\Migrations\\Version20270105100000',
        'Synth\\Migrations\\Version20270106100000',
        'Synth\\Migrations\\Version20270107100000',
        'Synth\\Migrations\\Version20270108140800',
        'Synth\\Migrations\\Version20270108150000',
        'Synth\\Migrations\\Version20270108150001',
        'Synth\\Migrations\\Version20270109120000',
        'Synth\\Migrations\\Version20270109130000',
        'Synth\\Migrations\\Version20270109140000',
        'Synth\\Migrations\\Version20270109150000',
        'Synth\\Migrations\\Version20270110120000',
        'Synth\\Migrations\\Version20270111120700',
        'Synth\\Migrations\\Version20270111121700',
        'Synth\\Migrations\\Version20270111122700',
        'Synth\\Migrations\\Version20270112120700',
        'Synth\\Migrations\\Version20270113110000',
        'Synth\\Migrations\\Version20270113120900',
        'Synth\\Migrations\\Version20270114100000',
        'Synth\\Migrations\\Version20270115100000',
        'Synth\\Migrations\\Version20270116100000',
        'Synth\\Migrations\\Version20270121100000',
        'Synth\\Migrations\\Version20270122100000',
        'Synth\\Migrations\\Version20270125100000',
        'Synth\\Migrations\\Version20270125100100',
        'Synth\\Migrations\\Version20270125110000',
        'Synth\\Migrations\\Version20270125120000',
        'Synth\\Migrations\\Version20270125120100',
        'Synth\\Migrations\\Version20270125120200',
        'Synth\\Migrations\\Version20270126100000',
        'Synth\\Migrations\\Version20270126100100',
        'Synth\\Migrations\\Version20270127100000',
        'Synth\\Migrations\\Version20270127100100',
        'Synth\\Migrations\\Version20270127100200',
        'Synth\\Migrations\\Version20270225100000',
        'Synth\\Migrations\\Version20270225110000',
        'Synth\\Migrations\\Version20270230100000',
        'Synth\\Migrations\\Version20270301100000',
        'Synth\\Migrations\\Version20270301100100',
        'Synth\\Migrations\\Version20270302100000',
        'Synth\\Migrations\\Version20270305100000',
        'Synth\\Migrations\\Version20270305110000',
        'Synth\\Migrations\\Version20270306100000',
        'Synth\\Migrations\\Version20270306110000',
        'Synth\\Migrations\\Version20270307100000',
        'Synth\\Migrations\\Version20270308100000',
        'Synth\\Migrations\\Version20270309100000',
    ];

    private bool $locked = false;

    /** @param list<class-string> $additionalMigrations */
    private function __construct(private readonly Connection $connection, private readonly int $lockWaitSeconds,
        private readonly array $additionalMigrations) {}

    /**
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
        require_once __DIR__.'/migrations/Version00000000000001.php';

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
            throw new \RuntimeException('SYNTH schema migrations could not open their database connection');
        }
        return new self($connection, max(0, $lockWaitSeconds), array_values($additionalMigrations));
    }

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

    /** @return list<string> */
    public function migrate(): array
    {
        return $this->underLock(function (): array {
            $factory = $this->factory();
            $recorded = $this->recordedVersions();
            $legacyState = self::classifyPre10LegacyLedger($recorded);
            if ($legacyState === 'complete') {
                return $this->upgradePre10LedgerToBaseline($factory);
            }
            if ($legacyState === 'incomplete') {
                $latest = end($recorded);
                throw new \RuntimeException(
                    'This database is on an incomplete pre-1.0 schema (recorded ' . count($recorded) . ' of '
                    . count(self::LEGACY_PRE_1_0_VERSIONS) . ' legacy migrations; latest ' . $latest
                    . '). Upgrade it to the final pre-1.0 schema (' . self::LEGACY_PRE_1_0_FINAL_VERSION
                    . ') before upgrading to SYNTH 1.0.0, or recreate an empty database. No data was changed.'
                );
            }

            $recorded = $this->refuseUnknownRecords($factory);
            if ($recorded === [] && ReleaseBaseline::isEmptyDatabase($this->connection)) {
                return $this->migrateTo($factory, 'latest', true);
            }
            $known = $this->knownVersions($factory);
            sort($known, SORT_STRING);
            if ($recorded !== array_slice($known, 0, count($recorded))) {
                throw new \RuntimeException('Cannot recover an inconsistent migration ledger.');
            }
            if ($recorded === [ReleaseBaseline::class]) {
                $problems = ReleaseBaseline::problems($this->connection);
                if ($problems !== []) {
                    throw new \RuntimeException('The database no longer matches its recorded baseline and is not repaired automatically: '
                        .implode('; ', $problems));
                }
            }
            return $this->migrateTo($factory, 'latest');
        });
    }

    /** @return list<string> */
    public function revertTo(string $version): array
    {
        return $this->underLock(function () use ($version): array {
            $factory = $this->factory();
            $this->refuseUnknownRecords($factory);
            return $this->migrateTo($factory, $version);
        });
    }

    /**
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

    /** @return array{state:'current'|'missing'|'pending'|'unknown',known:int,recorded:int,pending:int,unknown:int} */
    public function status(): array
    {
        $known = $this->knownVersions($this->factory());
        $recorded = $this->recordedVersions();
        if (self::classifyPre10LegacyLedger($recorded) === 'complete') {
            return ['state' => 'pending', 'known' => count($known), 'recorded' => 0,
                'pending' => count($known), 'unknown' => 0];
        }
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
        $versions = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT version FROM '.self::METADATA_TABLE.' ORDER BY version'));
        sort($versions, SORT_STRING);
        return $versions;
    }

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

    /** @param list<string> $recorded */
    private static function classifyPre10LegacyLedger(array $recorded): ?string
    {
        if ($recorded === []) {
            return null;
        }
        $sorted = $recorded;
        sort($sorted, SORT_STRING);
        if ($sorted === self::LEGACY_PRE_1_0_VERSIONS) {
            return 'complete';
        }
        if (array_diff($sorted, self::LEGACY_PRE_1_0_VERSIONS) === []) {
            return 'incomplete';
        }
        return null;
    }

    /** @return list<string> */
    private function upgradePre10LedgerToBaseline(DependencyFactory $factory): array
    {
        $this->connection->transactional(function () use ($factory): void {
            require_once __DIR__.'/SchemaCheck.php';
            $this->connection->executeStatement('SET LOCAL search_path TO synth, synth_meta, public');
            $this->connection->executeStatement('SET LOCAL quote_all_identifiers = off');

            $check = SchemaCheck::forTree();
            $manifest = $check->loadManifest();
            $baselineName = 'Version00000000000001';
            $baselineEntry = $manifest['migrations'][$baselineName] ?? null;
            if (!is_array($baselineEntry)) {
                throw new \RuntimeException(
                    'Cannot upgrade pre-1.0 database to SYNTH 1.0.0 baseline: schema manifest is missing ' . $baselineName . '. No data was changed.'
                );
            }
            $expected = $check->expectedStructure(['migrations' => [$baselineName => $baselineEntry]]);
            $live = $check->liveStructure($this->connection);
            $comparison = SchemaCheck::compare($expected, $live);

            // Also reject unexpected extra columns, indexes, constraints, or tables on any tracked schema/core_* object.
            $expectedSet = array_fill_keys($expected, true);
            $extraEntries = [];
            foreach ($live as $line) {
                if (isset($expectedSet[$line])) {
                    continue;
                }
                if (str_contains($line, '|synth_meta|doctrine_migration_versions|')
                    || str_ends_with($line, '|synth_meta|doctrine_migration_versions')) {
                    continue;
                }
                $extraEntries[] = $line;
            }

            if ($comparison['total'] > 0 || $comparison['unmanifested_tables'] > 0 || $extraEntries !== []) {
                $sample = array_map(
                    static fn (array $change): string => "{$change['kind']}:{$change['name']}({$change['status']})",
                    array_slice($comparison['changes'], 0, 5)
                );
                if (count($sample) < 5) {
                    foreach (array_slice($extraEntries, 0, 5 - count($sample)) as $extra) {
                        $sample[] = 'unexpected:' . $extra;
                    }
                }
                throw new \RuntimeException(
                    'Cannot upgrade pre-1.0 database to SYNTH 1.0.0 baseline: live schema does not match the 1.0.0 manifest ('
                    . $comparison['total'] . ' differences, ' . $comparison['unmanifested_tables'] . ' unmanifested tables, '
                    . count($extraEntries) . ' unexpected objects'
                    . ($sample !== [] ? ': ' . implode('; ', $sample) : '') . '). No data was changed.'
                );
            }

            $problems = ReleaseBaseline::problems($this->connection);
            if ($problems !== []) {
                throw new \RuntimeException(
                    'Cannot upgrade pre-1.0 database to SYNTH 1.0.0 baseline: ' . implode('; ', $problems) . '. No data was changed.'
                );
            }

            // Verified 100% identical to the 1.0.0 baseline: replace the 117 legacy ledger rows atomically.
            $this->connection->executeStatement('DELETE FROM '.self::METADATA_TABLE);
            $factory->getMetadataStorage()->complete(
                new ExecutionResult(new Version(ReleaseBaseline::class), executedAt: new \DateTimeImmutable())
            );

            $latest = $factory->getVersionAliasResolver()->resolveVersionAlias('latest');
            $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
            if (count($plan) > 0) {
                $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
            }
            $this->verifyPostMigrateGuards();
        });

        return $this->recordedVersions();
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

    /** @return list<string> */
    private function migrateTo(DependencyFactory $factory, string $target, bool $createMetadataSchema = false): array
    {
        $this->connection->transactional(function () use ($factory, $target, $createMetadataSchema): void {
            if ($createMetadataSchema) $this->connection->executeStatement('CREATE SCHEMA IF NOT EXISTS synth_meta');
            $factory->getMetadataStorage()->ensureInitialized();
            $version = in_array($target, ['latest', 'first'], true)
                ? $factory->getVersionAliasResolver()->resolveVersionAlias($target)
                : new Version($target);
            $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($version);
            if (count($plan) > 0) {
                $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
            }
            if ($target === 'latest') {
                $this->verifyPostMigrateGuards();
            }
        });
        return $this->recordedVersions();
    }

    private function verifyPostMigrateGuards(): void
    {
        $this->verifyHistoryStorage();
        require_once __DIR__.'/SchemaCheck.php';
        SchemaCheck::verifyFactionStorage($this->connection, includeExport: true);
        $this->connection->executeStatement(
            'LOCK TABLE ONLY public.core_native_globals_edit, public.core_native_profiles_edit IN SHARE MODE'
        );
        $this->connection->executeStatement('LOCK TABLE public.core_dialogue_utterance IN SHARE UPDATE EXCLUSIVE MODE');
        $this->connection->executeStatement(
            'LOCK TABLE public.core_actor_identity, public.core_bgl_enrollment, public.core_bgl_position_snapshot IN SHARE MODE'
        );
        $check = SchemaCheck::forTree();
        $manifest = $check->loadManifest();
        $expectedAll = $check->expectedStructure($manifest);
        $live = $check->liveStructure($this->connection);

        $snapshot = array_values(array_filter($expectedAll, static fn (string $line): bool =>
            str_contains($line, '|public|core_bgl_position_snapshot|')
            || str_starts_with($line, 'column|public|core_bgl_enrollment|snapshot_actor_identity_id|')
            || str_starts_with($line, 'guard|public|core_actor_identity|snapshot|')
            || str_starts_with($line, 'guard|public|core_bgl_enrollment|snapshot|')
            || str_starts_with($line, 'trigger|public|core_actor_identity|guard_bgl_identity_write|')
            || str_starts_with($line, 'trigger|public|core_bgl_enrollment|bind_bgl_snapshot_owner|')
            || preg_match('/^function\|public\|(?:bgl_form_key|bgl_snapshot_owner|bind_bgl_snapshot_owner|guard_bgl_identity_write)\|/', $line) === 1));
        if (!$snapshot || array_diff($snapshot, $live)) {
            throw new \RuntimeException('Background Life snapshot storage or ownership guards do not match the migration.');
        }

        foreach (['Globals', 'Profiles'] as $name) {
            $check->verifyNativeGrant($name, $manifest['migrations'], $live);
        }

        $evidence = array_values(array_filter($expectedAll, static fn (string $line): bool =>
            str_starts_with($line, 'column|public|core_dialogue_utterance|prompt_call_id|')
            || str_starts_with($line, 'column|public|core_dialogue_utterance|prompt_plan_sha256|')));
        $foreignKey = $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_catalog.pg_constraint c
            JOIN pg_catalog.pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
            WHERE c.conrelid = 'public.core_dialogue_utterance'::regclass AND c.contype = 'f'
              AND a.attname IN ('prompt_call_id', 'prompt_plan_sha256')
            LIMIT 1
            SQL);
        if ($foreignKey || count($evidence) !== 2 || array_diff($evidence, $live)) {
            throw new \RuntimeException('Dialogue call evidence does not match its migration.');
        }

        $this->connection->executeStatement('LOCK TABLE public.core_context_checkpoint IN SHARE MODE');
        if (!SchemaCheck::checkpointGuardValid($this->connection)) {
            throw new \RuntimeException('Server checkpoint storage guard does not match its migration.');
        }
    }

    private function verifyHistoryStorage(): void
    {
        $this->connection->executeStatement('LOCK TABLE public.core_history_event, public.core_runtime_context,
            public.core_runtime_session, public.core_event_removal IN ROW EXCLUSIVE MODE');
        $body = explode('$guard$', ReleaseBaseline::RECENT_HISTORY_WRITER_GUARD)[1];
        $restore = explode('$guard$', ReleaseBaseline::GAME_RESTORE_GUARD)[1];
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

    private static function canonicalObject(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value, SORT_STRING);
        }
        return $value;
    }

    /** @template T @param \Closure():T $work @return T */
    private function underSnapshotTransaction(\Closure $work): mixed
    {
        return $this->underLock(fn (): mixed => $this->connection->transactional($work));
    }

    /** @template T @param callable():T $work @return T */
    private function underLock(callable $work): mixed
    {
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
        }
    }
}

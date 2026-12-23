<?php

/**
 * Makes one verified backup of the install's own database.
 *
 * pg_dump runs as the install's database account with the connection settings the server itself uses, so it can only
 * reach that database. The custom format is compressed and lets a restore read the archive before it touches anything.
 * pg_dump reads one consistent snapshot, so the game and the workers keep running.
 *
 * A backup counts only when every step passed: pg_dump exited 0, pg_restore --list read the whole archive, the SHA-256
 * was taken and the manifest was written. Until then it sits in a hidden temporary folder, removed on failure. One
 * backup or restore runs at a time (the folder's lock file).
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

use RuntimeException;
use Synth\Core\Entities\System\DatabaseAdmin;

final class BackupRunner
{
    /** The request logs are large and only diagnostic, so their rows may be left out. */
    public const REQUEST_LOG_TABLES = ['public.core_llm_request_log', 'public.core_media_request_log'];

    /** Tables counted into the manifest so the page can say what a backup holds. */
    public const COUNTED_TABLES = [
        'core_runtime_session', 'core_npc', 'core_context_event', 'core_memory', 'core_history_event', 'core_llm_request_log',
    ];

    /**
     * @param array{host: string, port: string, dbname: string, username: string, password: string} $settings
     */
    public function __construct(private readonly array $settings, private readonly BackupStore $store)
    {
    }

    /**
     * Makes, verifies and publishes one backup, and returns its manifest.
     *
     * @throws BackupBusy When another backup or restore is running.
     * @throws RuntimeException When the folder is not ready or any step fails; nothing is left behind.
     */
    public function run(string $kind, string $label, bool $includeRequestLogs): array
    {
        $lock = $this->store->lockHandle();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup or restore is running.');
            }
            return $this->runLocked($kind, BackupManifest::label($label), $includeRequestLogs);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Imports an uploaded pg_dump custom archive (a Download from this page) as an "uploaded" backup. The archive must
     * pass pg_restore --list; its schema version and migration count are read from its synth_meta.doctrine_migration_versions
     * data. The source file is copied, never moved. Nothing is left behind when a step fails.
     *
     * @return array<string, mixed> the manifest
     * @throws BackupBusy When another backup or restore is running.
     */
    public function import(string $source, string $label): array
    {
        $lock = $this->store->lockHandle();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup or restore is running.');
            }
            $id = BackupStore::newId('uploaded');
            $temporary = $this->store->createTemporary($id);
            try {
                $dump = $temporary . '/' . BackupStore::DUMP_FILE;
                if (!@copy($source, $dump)) {
                    throw new RuntimeException('The uploaded file could not be stored.');
                }
                $list = PgTools::execute([PgTools::program('pg_restore'), '--list', $dump], 'pg_restore --list', [], true);
                if (!str_contains($list, 'doctrine_migration_versions')) {
                    throw new \InvalidArgumentException('This file is not a SYNTH database backup.');
                }
                $data = PgTools::execute([PgTools::program('pg_restore'), '--data-only', '--schema=synth_meta',
                    '--table=doctrine_migration_versions', '--file=-', $dump], 'pg_restore', [], true);
                preg_match_all('/Version\d{14}/', $data, $versions);
                $versions = array_values(array_unique($versions[0]));
                rsort($versions);
                @chmod($dump, 0640);
                $digest = hash_file('sha256', $dump);
                $bytes = filesize($dump);
                if ($digest === false || $bytes === false) {
                    throw new RuntimeException('The uploaded file could not be read back.');
                }
                $manifest = [
                    'format' => BackupManifest::FORMAT,
                    'id' => $id,
                    'kind' => 'uploaded',
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'label' => BackupManifest::label($label),
                    'database' => $this->settings['dbname'],
                    'server_version' => 0,
                    'schema_version' => $versions[0] ?? '',
                    'migration_count' => count($versions),
                    'bytes' => $bytes,
                    'sha256' => $digest,
                    'verified' => true,
                    'request_logs_included' => true,
                    'row_counts' => [],
                ];
                PgTools::writeFile($temporary . '/' . BackupStore::MANIFEST_FILE,
                    json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                $this->store->publish($temporary, $id);

                return $manifest;
            } catch (\Throwable $exception) {
                $this->store->discard($temporary);
                throw $exception;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Makes the backup while the caller already holds the folder lock (a restore's safety backup).
     */
    public function runLocked(string $kind, string $label, bool $includeRequestLogs): array
    {
        $id = BackupStore::newId($kind);
        $temporary = $this->store->createTemporary($id);
        try {
            $facts = DatabaseAdmin::schemaFacts();
            $counts = DatabaseAdmin::rowCounts(self::COUNTED_TABLES);
            $dump = $temporary . '/' . BackupStore::DUMP_FILE;
            $command = array_merge([PgTools::program('pg_dump'), '--format=custom', '--file=' . $dump], PgTools::connection($this->settings));
            foreach ($includeRequestLogs ? [] : self::REQUEST_LOG_TABLES as $table) {
                $command[] = '--exclude-table-data=' . $table;
            }
            PgTools::execute($command, 'pg_dump', ['PGPASSWORD' => $this->settings['password']]);
            // Reads the whole archive's table of contents; a truncated or damaged dump fails here.
            PgTools::execute([PgTools::program('pg_restore'), '--list', $dump], 'pg_restore --list');
            @chmod($dump, 0640);
            $digest = hash_file('sha256', $dump);
            $bytes = filesize($dump);
            if ($digest === false || $bytes === false) {
                throw new RuntimeException('The finished dump could not be read back.');
            }
            $manifest = [
                'format' => BackupManifest::FORMAT,
                'id' => $id,
                'kind' => $kind,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'label' => $label,
                'database' => $this->settings['dbname'],
                'server_version' => $facts['server_version'],
                'schema_version' => $facts['schema_version'],
                'migration_count' => $facts['migration_count'],
                'bytes' => $bytes,
                'sha256' => $digest,
                'verified' => true,
                'request_logs_included' => $includeRequestLogs,
                'row_counts' => $counts,
            ];
            PgTools::writeFile($temporary . '/' . BackupStore::MANIFEST_FILE,
                json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->store->publish($temporary, $id);

            return $manifest;
        } catch (\Throwable $exception) {
            $this->store->discard($temporary);
            throw $exception;
        }
    }
}

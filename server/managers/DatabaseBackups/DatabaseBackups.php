<?php

/**
 * The Database page's actions on the install's own database: backups (make, list, download, protect, delete), restore,
 * maintenance (size report, VACUUM ANALYZE) and the game-data reset.
 *
 * Safety rules, enforced here so every caller gets them:
 * - Only the configured database is used. When the connection's current_database() is not the configured name, every
 *   action that runs a program or changes data is refused (database_mismatch).
 * - Restore, reset and delete need a typed confirmation, checked by the API handler before they reach this class.
 * - Restore and reset are refused while a game session is live (active and heard from within LIVE_SESSION_MINUTES),
 *   and each first makes a verified safety backup; nothing is changed when that backup fails.
 * - A protected backup is never pruned and never deleted. Delete and protect take the backup folder's lock, so neither
 *   can touch a backup while a restore is reading it.
 * - Backups made for another database (two installs sharing a folder) are never restored here.
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

use Synth\Core\Entities\System\DatabaseAdmin;

final class DatabaseBackups
{
    /** A session heard from within this many minutes counts as a game in progress. */
    public const LIVE_SESSION_MINUTES = 15;

    private const PROGRAMS = ['pg_dump', 'pg_restore', 'psql'];

    /**
     * @param array{host: string, port: string, dbname: string, username: string, password: string} $settings The install's
     *        own connection settings (lib/db_connection_settings.php).
     * @param string $engine The install root, with a trailing separator.
     */
    public function __construct(private readonly array $settings, private readonly BackupStore $store, private readonly string $engine)
    {
    }

    /**
     * Everything the page shows on open: readiness, the database and schema, live sessions and the backups. Reads only.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $readiness = $this->store->readiness();
        $missing = array_values(array_filter(self::PROGRAMS, static fn (string $name): bool => PgTools::find($name) === null));
        $facts = DatabaseAdmin::schemaFacts();

        return [
            'ready' => $readiness['ready'] && $missing === [] && !$this->mismatch(),
            'reason' => $this->mismatch() ? 'database_mismatch' : ($readiness['reason'] ?? ($missing === [] ? null : 'tools_missing')),
            'missing_tools' => $missing,
            'directory' => $this->store->directory(),
            'database' => $this->settings['dbname'],
            'schema_version' => $facts['schema_version'],
            'newest_migration' => $this->newestMigration(),
            'live_sessions' => DatabaseAdmin::liveSessions(self::LIVE_SESSION_MINUTES),
            'live_session_minutes' => self::LIVE_SESSION_MINUTES,
            'keep_safety' => BackupStore::KEEP_SAFETY,
            'keep_scheduled' => BackupStore::KEEP_SCHEDULED,
            'backups' => $readiness['ready'] ? $this->store->list() : [],
        ];
    }

    /** Makes one manual backup. @return array<string, mixed> its public fields */
    public function create(string $label, bool $includeRequestLogs): array
    {
        $this->requireReady();

        return BackupManifest::publicFields((new BackupRunner($this->settings, $this->store))->run('manual', $label, $includeRequestLogs));
    }

    /** Stores an uploaded backup archive (a file Download made). @return array<string, mixed> its public fields */
    public function upload(string $file, string $label): array
    {
        $this->requireReady();

        return BackupManifest::publicFields((new BackupRunner($this->settings, $this->store))->import($file, $label));
    }

    /** Makes one scheduled backup and keeps the newest KEEP_SCHEDULED of them (bin/db-backup.php --scheduled). @return array<string, mixed> */
    public function scheduled(): array
    {
        $this->requireReady();
        $manifest = (new BackupRunner($this->settings, $this->store))->run('scheduled', 'Scheduled', true);
        $this->store->prune('scheduled', BackupStore::KEEP_SCHEDULED);

        return BackupManifest::publicFields($manifest);
    }

    /** Deletes one backup; a protected one is refused. */
    public function delete(string $id): void
    {
        $this->requireReady();
        $this->locked(function () use ($id): void {
            if ($this->store->isProtected($id)) {
                throw new DatabaseRefused(409, 'protected', 'This backup is protected. Unprotect it before deleting it.');
            }
            if (!$this->store->delete($id)) {
                throw new DatabaseRefused(404, 'not_found', 'That backup no longer exists.');
            }
        });
    }

    /** Protects one backup from pruning and deletion, or lifts that. */
    public function protect(string $id, bool $protected): void
    {
        $this->requireReady();
        $this->locked(function () use ($id, $protected): void {
            if (!$this->store->protect($id, $protected)) {
                throw new DatabaseRefused(404, 'not_found', 'That backup no longer exists.');
            }
        });
    }

    /** The dump file a download streams, or a refusal. */
    public function dumpFile(string $id): string
    {
        return $this->store->dump($id) ?? throw new DatabaseRefused(404, 'not_found', 'That backup no longer exists.');
    }

    /**
     * What restoring one backup would do. Reads only.
     *
     * @return array{backup: array<string, mixed>, schema: string, restorable: bool, why_not: ?string, live_sessions: list<array<string, string>>}
     */
    public function restorePreview(string $id): array
    {
        $manifest = $this->store->manifest($id) ?? throw new DatabaseRefused(404, 'not_found', 'That backup no longer exists.');
        $schema = $this->schemaRelation($manifest['schema_version']);
        $whyNot = null;
        if ($manifest['database'] !== $this->settings['dbname']) {
            $whyNot = 'This backup was made from the database ' . $manifest['database'] . ', not ' . $this->settings['dbname'] . '.';
        } elseif ($schema === 'legacy_incomplete') {
            $whyNot = 'This backup is from an incomplete pre-1.0 schema (' . $manifest['schema_version'] . '). Upgrade it to the final pre-1.0 schema (Version20270309100000) before restoring on SYNTH 1.0.0.';
        } elseif ($schema === 'newer') {
            $whyNot = 'This backup comes from a newer SYNTH server. Update the server first.';
        }

        return ['backup' => BackupManifest::publicFields($manifest), 'schema' => $schema, 'restorable' => $whyNot === null,
            'why_not' => $whyNot, 'live_sessions' => DatabaseAdmin::liveSessions(self::LIVE_SESSION_MINUTES)];
    }

    /**
     * Restores one backup after a safety backup.
     *
     * @return array{safety_backup_id: string, migrated: bool, migration_message: string}
     */
    public function restore(string $id): array
    {
        $this->requireReady();
        $preview = $this->restorePreview($id);
        if (!$preview['restorable']) {
            throw new DatabaseRefused(409, 'not_restorable', (string) $preview['why_not']);
        }
        $this->requireNoLiveSession();

        // Always bootstrap: besides migrating an older schema it synchronizes the shipped catalog packs, which a backup of
        // the same schema can still hold in an older version.
        return (new BackupRestore($this->settings, $this->store, $this->engine))->restore($id, true);
    }

    /** @return array<string, mixed> */
    public function sizeReport(): array
    {
        return DatabaseAdmin::sizeReport();
    }

    /** @return array<string, int> */
    public function vacuumAnalyze(): array
    {
        if ($this->mismatch()) {
            throw new DatabaseRefused(409, 'database_mismatch', $this->mismatchMessage());
        }

        return DatabaseAdmin::vacuumAnalyze() ?? throw new DatabaseRefused(409, 'maintenance_running', 'Another maintenance action is running. Try again shortly.');
    }

    /** @return array{tables: array<string, int>, total: int, live_sessions: list<array<string, string>>} */
    public function resetPreview(bool $includeLogs): array
    {
        return DatabaseAdmin::resetPreview($includeLogs) + ['live_sessions' => DatabaseAdmin::liveSessions(self::LIVE_SESSION_MINUTES)];
    }

    /**
     * Makes the safety backup, then clears the game data. Nothing is deleted when the backup fails.
     *
     * @return array{tables: array<string, int>, total: int, safety_backup_id: string}
     */
    public function reset(bool $includeLogs): array
    {
        $this->requireReady();
        $this->requireNoLiveSession();
        $safety = (new BackupRunner($this->settings, $this->store))->run('pre-reset', 'Before reset', true);
        $this->store->prune('pre-reset', BackupStore::KEEP_SAFETY);
        $deleted = DatabaseAdmin::reset($includeLogs)
            ?? throw new DatabaseRefused(409, 'maintenance_running', 'Another maintenance action is running. The safety backup '
                . $safety['id'] . ' was made; nothing was deleted.');

        return $deleted + ['safety_backup_id' => $safety['id']];
    }

    /**
     * Makes the verified safety backup another page's destructive action needs first (the Playthrough Manager's delete),
     * under the same readiness rules, and prunes that kind to the newest KEEP_SAFETY. Throws when it cannot be made.
     *
     * @return array<string, mixed> the manifest
     */
    public function safetyBackup(string $kind, string $label): array
    {
        $this->requireReady();
        $safety = (new BackupRunner($this->settings, $this->store))->run($kind, $label, true);
        $this->store->prune($kind, BackupStore::KEEP_SAFETY);

        return $safety;
    }

    /** Runs a change to one stored backup under the folder's lock, or refuses while a backup or restore holds it. */
    private function locked(\Closure $work): void
    {
        $lock = $this->store->lockHandle();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup or restore is running.');
            }
            $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function mismatch(): bool
    {
        return DatabaseAdmin::currentDatabase() !== $this->settings['dbname'];
    }

    private function mismatchMessage(): string
    {
        return 'The server is connected to a different database than its settings name, so the Database page will not act on it.';
    }

    private function requireReady(): void
    {
        if ($this->mismatch()) {
            throw new DatabaseRefused(409, 'database_mismatch', $this->mismatchMessage());
        }
        $readiness = $this->store->readiness();
        if (!$readiness['ready']) {
            throw new DatabaseRefused(503, 'not_ready', 'The backup folder ' . $this->store->directory() . ' is ' . match ($readiness['reason']) {
                'missing' => 'missing. Create it and let the web server write to it.',
                'not_writable' => 'not writable by the web server.',
                default => 'not an absolute path.',
            });
        }
        foreach (self::PROGRAMS as $name) {
            if (PgTools::find($name) === null) {
                throw new DatabaseRefused(503, 'tools_missing', "{$name} is not installed on this server.");
            }
        }
    }

    private function requireNoLiveSession(): void
    {
        $live = DatabaseAdmin::liveSessions(self::LIVE_SESSION_MINUTES);
        if ($live !== []) {
            throw new DatabaseRefused(409, 'game_session_active', 'A game session is in progress. Quit to the main menu or close the game, '
                . 'or wait ' . self::LIVE_SESSION_MINUTES . ' minutes after the last activity, then try again.', ['live_sessions' => $live]);
        }
    }

    /**
     * 'newer' when the backup is ahead of this server's migrations,
     * 'older' when migrations (including the lossless pre-1.0 117->1 baseline upgrade) must run after it,
     * 'legacy_incomplete' when the backup is from an incomplete pre-1.0 schema earlier than Version20270309100000,
     * else 'same'.
     */
    private function schemaRelation(string $backupVersion): string
    {
        require_once $this->engine . 'core/dbmanager/SchemaMigrations.php';
        $shortBackup = str_contains($backupVersion, '\\')
            ? substr($backupVersion, (int) strrpos($backupVersion, '\\') + 1)
            : $backupVersion;
        $fqcnBackup = 'Synth\\Migrations\\' . $shortBackup;

        if ($fqcnBackup === \Synth\Core\Doctrine\SchemaMigrations::LEGACY_PRE_1_0_FINAL_VERSION) {
            return 'older';
        }
        if (in_array($fqcnBackup, \Synth\Core\Doctrine\SchemaMigrations::LEGACY_PRE_1_0_VERSIONS, true)) {
            return 'legacy_incomplete';
        }

        $newest = $this->newestMigration();
        if ($newest !== '' && strcmp($shortBackup, $newest) > 0) {
            return 'newer';
        }

        return $newest !== '' && strcmp($shortBackup, $newest) < 0 ? 'older' : 'same';
    }

    /** The newest migration this server ships, such as Version20261210094500. */
    private function newestMigration(): string
    {
        $versions = array_map(static fn (string $file): string => basename($file, '.php'),
            glob($this->engine . 'core/dbmanager/migrations/Version*.php') ?: []);
        rsort($versions);

        return $versions[0] ?? '';
    }
}

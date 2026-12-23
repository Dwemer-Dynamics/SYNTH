<?php

/**
 * The backup folder: one subfolder per backup holding database.dump (pg_dump custom format) and manifest.json.
 *
 * The folder is SYNTH_DB_BACKUP_DIR (environment, then conf.php), by default /var/lib/synth/db-backups. It sits outside
 * the checkout and is never created here: until it exists and is writable, the page lists nothing and every write
 * answers not_ready. A backup is made in a hidden .partial- folder and renamed into place only when complete, so a
 * failed backup never appears in the list. Two installs that share one folder see each other's backups; a restore
 * refuses a backup whose manifest names another database. A backup is protected while an empty file named `protected`
 * sits in its folder: a protected backup is never pruned and never deleted.
 */
declare(strict_types=1);

namespace Synth\Managers\DatabaseBackups;

use RuntimeException;

final class BackupStore
{
    public const DEFAULT_DIRECTORY = '/var/lib/synth/db-backups';

    public const DUMP_FILE = 'database.dump';

    public const MANIFEST_FILE = 'manifest.json';

    public const PROTECTED_FILE = 'protected';

    public const KINDS = ['manual', 'pre-restore', 'pre-reset', 'pre-delete', 'uploaded', 'scheduled'];

    /** Scheduled backups keep the newest KEEP_SCHEDULED; manual, uploaded and protected backups are never pruned. */
    public const KEEP_SCHEDULED = 7;

    /** Safety backups kept per kind; older ones are pruned after a new one, except protected ones. */
    public const KEEP_SAFETY = 5;

    public const LIST_LIMIT = 200;

    private const MANIFEST_MAX_BYTES = 65536;

    private const ID = '/\A\d{8}T\d{6}Z-(manual|pre-restore|pre-reset|pre-delete|uploaded|scheduled)-[0-9a-f]{8}\z/';

    private const TEMPORARY_PREFIX = '.partial-';

    public function __construct(private readonly string $directory)
    {
    }

    /** The store at SYNTH_DB_BACKUP_DIR (environment, then conf.php), or the default folder. */
    public static function fromSettings(): self
    {
        $directory = getenv('SYNTH_DB_BACKUP_DIR');
        if (!is_string($directory) || trim($directory) === '') {
            $directory = \Synth\Bootstrap::has('SYNTH_DB_BACKUP_DIR') ? (string) \Synth\Bootstrap::config('SYNTH_DB_BACKUP_DIR') : '';
        }
        if (trim($directory) === '') {
            $directory = self::DEFAULT_DIRECTORY;
        }

        return new self(rtrim(trim($directory), '/'));
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Whether backups can be written: the folder is absolute, exists and is writable.
     *
     * @return array{ready: bool, reason: ?string}
     */
    public function readiness(): array
    {
        if (!str_starts_with($this->directory, '/')) {
            return ['ready' => false, 'reason' => 'not_absolute'];
        }
        if (!is_dir($this->directory)) {
            return ['ready' => false, 'reason' => 'missing'];
        }
        if (!is_writable($this->directory) || !is_executable($this->directory)) {
            return ['ready' => false, 'reason' => 'not_writable'];
        }

        return ['ready' => true, 'reason' => null];
    }

    public static function isId(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
    }

    public static function newId(string $kind): string
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown backup kind.');
        }

        return gmdate('Ymd\THis\Z') . '-' . $kind . '-' . bin2hex(random_bytes(4));
    }

    /** Opens the folder's lock file; one backup or restore holds it at a time. @return resource */
    public function lockHandle()
    {
        $lock = @fopen($this->directory . '/.backup.lock', 'c');

        return $lock !== false ? $lock : throw new RuntimeException('The backup lock could not be opened.');
    }

    /** Makes the hidden folder a backup is written into. */
    public function createTemporary(string $id): string
    {
        $path = $this->directory . '/' . self::TEMPORARY_PREFIX . $id;
        if (!@mkdir($path, 0750)) {
            throw new RuntimeException('The backup folder could not be created.');
        }

        return $path;
    }

    /** Moves a finished backup into place. */
    public function publish(string $temporary, string $id): void
    {
        if (!@rename($temporary, $this->directory . '/' . $id)) {
            throw new RuntimeException('The finished backup could not be moved into place.');
        }
    }

    /** Removes a temporary or published backup folder and the files in it (one level, no links followed). */
    public function discard(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && (is_file($path . '/' . $name) || is_link($path . '/' . $name))) {
                @unlink($path . '/' . $name);
            }
        }
        @rmdir($path);
    }

    /**
     * The backups, newest first, from their manifests. A folder whose manifest cannot be read is listed unreadable.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $ids = array_values(array_filter(scandir($this->directory) ?: [], static fn (string $name): bool => self::isId($name)));
        rsort($ids);
        $rows = [];
        foreach (array_slice($ids, 0, self::LIST_LIMIT) as $id) {
            $manifest = $this->manifest($id);
            $rows[] = $manifest === null ? ['id' => $id, 'readable' => false, 'protected' => $this->isProtected($id)]
                : BackupManifest::publicFields($manifest) + ['readable' => true, 'protected' => $this->isProtected($id)];
        }

        return $rows;
    }

    /**
     * Deletes all but the newest $keep backups of one kind. Protected backups stay and do not count towards $keep, and
     * neither does $except, the backup a running restore is reading.
     */
    public function prune(string $kind, int $keep, string $except = ''): void
    {
        $ids = array_values(array_filter(scandir($this->directory) ?: [], fn (string $name): bool
            => self::isId($name) && str_contains($name, '-' . $kind . '-') && $name !== $except && !$this->isProtected($name)));
        rsort($ids);
        foreach (array_slice($ids, max(1, $keep)) as $id) {
            $this->discard($this->directory . '/' . $id);
        }
    }

    /** One backup's checked manifest, or null when the backup or its manifest is missing or damaged. @return array<string, mixed>|null */
    public function manifest(string $id): ?array
    {
        $folder = $this->folder($id);
        if ($folder === null) {
            return null;
        }
        $file = $folder . '/' . self::MANIFEST_FILE;
        if (!is_file($file) || is_link($file) || (int) @filesize($file) > self::MANIFEST_MAX_BYTES) {
            return null;
        }
        try {
            $manifest = json_decode((string) @file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($manifest) && BackupManifest::valid($manifest, $id) ? $manifest : null;
    }

    /** The folder of one backup, or null when the id is not a backup's. */
    public function folder(string $id): ?string
    {
        $folder = $this->directory . '/' . $id;

        return self::isId($id) && is_dir($folder) && !is_link($folder) ? $folder : null;
    }

    /** The dump file of a backup with a readable manifest, or null. */
    public function dump(string $id): ?string
    {
        $folder = $this->folder($id);
        $file = $folder === null ? null : $folder . '/' . self::DUMP_FILE;

        return $file !== null && $this->manifest($id) !== null && is_file($file) && !is_link($file) && is_readable($file) ? $file : null;
    }

    public function isProtected(string $id): bool
    {
        $folder = $this->folder($id);

        return $folder !== null && file_exists($folder . '/' . self::PROTECTED_FILE);
    }

    /** Protects one backup or lifts its protection; false when it does not exist. */
    public function protect(string $id, bool $protected): bool
    {
        $folder = $this->folder($id);
        if ($folder === null) {
            return false;
        }
        $file = $folder . '/' . self::PROTECTED_FILE;
        $protected ? @touch($file) : @unlink($file);
        clearstatcache(true, $file);
        if (file_exists($file) !== $protected) {
            throw new RuntimeException('The protection of the backup could not be changed.');
        }

        return true;
    }

    /** Deletes one backup; false when it does not exist or is protected. */
    public function delete(string $id): bool
    {
        $folder = $this->folder($id);
        if ($folder === null || $this->isProtected($id)) {
            return false;
        }
        $this->discard($folder);

        return !is_dir($folder);
    }
}

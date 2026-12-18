<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

use Synth\Core\DbManager\Dao\ExtensionDataDao;
use Synth\Core\Entities\System\ExtensionMigrations;

// Per-extension migrations: extensions/<id>/migrations/NNNN_name.sql, applied once each in name order and recorded in
// core_extension_migration with their SHA-256. Every file is checked by MigrationChecker before anything runs (an extension
// with a refused file cannot be enabled), each file runs in one transaction with its ledger row, and a file that changed
// after it was applied is refused instead of re-run. Files only touch the extension's own ext_<id>_* relations.
final class ExtensionMigrator
{
    public const FILE_PATTERN = '/^(\d{4}_[a-z0-9_]{1,60})\.sql$/D';
    public const MAX_FILES = 50;

    public function __construct(private string $root, private ?ExtensionDataDao $dao = null) {}

    /** @return array<string, string> migration name => path, in order */
    public function files(string $id): array
    {
        $found = [];
        foreach (glob($this->root.'/extensions/'.$id.'/migrations/*.sql') ?: [] as $path) {
            if (preg_match(self::FILE_PATTERN, basename($path), $m) === 1) $found[$m[1]] = $path;
        }
        ksort($found);
        return $found;
    }

    public function hasMigrations(string $id): bool
    {
        return is_dir($this->root.'/extensions/'.$id.'/migrations') && glob($this->root.'/extensions/'.$id.'/migrations/*.sql', GLOB_ERR) !== [];
    }

    /** @return list<string> problems with the files (names, size, content); empty when all pass the check */
    public function fileProblems(string $id): array
    {
        return $this->inspect($id)['problems'];
    }

    // Capture all files before the first commit. The digest and the checked statements use the same read.
    private function inspect(string $id): array
    {
        $problems = [];
        $plan = [];
        $dir = $this->root.'/extensions/'.$id.'/migrations';
        $paths = glob($dir.'/*.sql', GLOB_ERR);
        if ($paths === false) {
            return ['problems' => ['cannot list migrations'], 'plan' => []];
        }
        foreach ($paths as $path) {
            $base = basename($path);
            if (str_ends_with($base, '.down.sql')) continue;
            if (preg_match(self::FILE_PATTERN, $base, $match) !== 1) {
                $problems[] = "migration file name not allowed: {$base}";
                continue;
            }
            if (count($plan) >= self::MAX_FILES) {
                $problems[] = 'too many migration files';
                break;
            }
            $name = $match[1];
            $sql = @file_get_contents($path, false, null, 0, 262145);
            if ($sql === false || strlen($sql) > 262144) {
                $problems[] = $name.($sql === false ? ': unreadable file' : ': file too large');
                continue;
            }
            $checked = MigrationChecker::checkFile($sql, $id);
            foreach ($checked['problems'] as $problem) {
                $problems[] = "{$name}: {$problem}";
            }
            $plan[$name] = ['sha' => hash('sha256', $sql), 'statements' => $checked['statements']];
        }
        ksort($plan);
        return ['problems' => $problems, 'plan' => $plan];
    }

    /** @return list<string> names not applied yet */
    public function pending(string $id): array
    {
        $applied = (new ExtensionMigrations($this->dao))->applied($id);
        return array_values(array_filter(array_keys($this->files($id)), static fn(string $name): bool => !isset($applied[$name])));
    }

    /**
     * Applies the pending files.
     *
     * @return list<string> the names applied now
     * @throws \RuntimeException when a file is refused, an applied file changed, or a statement fails (that file is rolled back)
     */
    public function migrate(string $id, ?callable $bootDatabase = null): array
    {
        return $this->withOperation($id, static fn(callable $apply): array => $apply(), $bootDatabase);
    }

    // Order: local operation, shared database (only for SQL), then the short state write.
    // Supply the locked migration step to enable so publication cannot race disable or CLI migrate.
    public function withOperation(string $id, callable $operation, ?callable $bootDatabase = null): mixed
    {
        $state = new ExtensionState($this->root.'/conf/extensions.json');
        return $state->withOperationLock($id, function () use ($id, $operation, $bootDatabase): mixed {
            clearstatcache();
            if (!$this->hasMigrations($id)) {
                return $operation(function () use ($id): array {
                    // Fail closed if discovery saw new SQL after we chose the file-only path.
                    clearstatcache();
                    if ($this->hasMigrations($id)) throw new \RuntimeException('migration_files_changed');
                    return [];
                });
            }
            if ($bootDatabase !== null) $bootDatabase();
            $ledger = new ExtensionMigrations($this->dao);
            return $ledger->withLock($id, fn(): mixed => $operation(fn(): array => $this->apply($id, $ledger)));
        });
    }

    // Re-read the files and ledger after acquiring ownership, including after a blocked predecessor.
    private function apply(string $id, ExtensionMigrations $ledger): array
    {
        ['problems' => $problems, 'plan' => $plan] = $this->inspect($id);
        if ($problems !== []) throw new \RuntimeException('migration_refused: '.implode('; ', $problems));
        // Direct CLI migrations must meet the same permission requirement as enablement.
        $manifest = json_decode((string) @file_get_contents($this->root.'/extensions/'.$id.'/extension.json'), true);
        if (ManifestValidator::validate($manifest, $id) !== [] || !in_array('storage.tables', $manifest['permissions'] ?? [], true)) {
            throw new \RuntimeException('migration_refused: valid manifest with storage.tables required');
        }
        $applied = $ledger->applied($id);
        foreach ($applied as $name => $sha) {
            if (isset($plan[$name]) && $plan[$name]['sha'] !== $sha) {
                throw new \RuntimeException('migration_changed: '.$name);
            }
        }
        $done = [];
        foreach ($plan as $name => $file) {
            if (isset($applied[$name])) continue;
            try {
                $ledger->apply($id, $name, $file['sha'], $file['statements']);
            } catch (\Throwable $error) {
                throw new \RuntimeException('migration_failed: '.$name);
            }
            $done[] = $name;
        }
        return $done;
    }
}

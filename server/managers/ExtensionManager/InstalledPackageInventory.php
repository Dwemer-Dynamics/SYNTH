<?php

declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

use DwemerPluginPackageException;
use DwemerPluginPackageManager as Packages;
use RuntimeException;

final class InstalledPackageInventory {
    private const MAX_ITEMS = 500;
    private const MAX_ENTRIES = 1024;
    private const MAX_RECORD_BYTES = 1048576;
    private const MAX_TOTAL_BYTES = 8388608;

    public static function stateRoot(string $serverRoot): string {
        return $serverRoot . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'plugin_packages';
    }

    public static function directory(string $stateRoot): string {
        return $stateRoot . DIRECTORY_SEPARATOR . 'packages';
    }

    public static function validatedName(array $record): ?string {
        if (($record['manifest']['schema_version'] ?? null) !== Packages::SCHEMA_VERSION
            || !is_string($record['name'] ?? null) || !is_string($record['version'] ?? null)) {
            return null;
        }
        $name = $record['name'];
        try {
            Packages::validatePluginName($name);
            Packages::validateVersion($record['version']);
            return $name;
        } catch (DwemerPluginPackageException) {
            return null;
        }
    }

    /** @return array{items: list<array{name: string}>, truncated: bool} */
    public static function catalog(): array {
        [$items, $truncated] = self::scan(false);
        return ['items' => $items, 'truncated' => $truncated];
    }

    /** Report recorded metadata only. An installation record cannot establish runtime state. */
    public static function inventory(): array {
        [$packages, $truncated, $skipped] = self::scan(true);
        return ['packages' => $packages, 'incomplete' => $truncated || $skipped];
    }

    // Validate optional display fields independently of extension discovery.
    private static function inventoryCard(array $record): ?array {
        $version = $record['version'] ?? null;
        $date = $record['installed_at'] ?? null;
        if (($record['manifest']['schema_version'] ?? null) !== Packages::SCHEMA_VERSION
            || ($version !== null && (self::validatedName($record) === null || trim($version) !== $version))) {
            return null;
        }
        // Only expose the timestamp format written by the package manager.
        if ($date !== null && (!is_string($date) || strlen($date) !== 25
            || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/D', $date)
            || !($parsed = \DateTimeImmutable::createFromFormat(DATE_ATOM, $date))
            || $parsed->format(DATE_ATOM) !== $date)) {
            return null;
        }
        return ['name' => $record['name'], 'version' => $version, 'installed_at' => $date];
    }

    /** Share scan limits without changing which records qualify for names-only search. */
    private static function scan(bool $inventory): array {
        $root = dirname(__DIR__, 2);
        $state = self::stateRoot($root);
        $directory = self::directory($state);
        // A failed stat below an inaccessible parent is not evidence of an empty inventory.
        foreach ([$root, dirname($state), $state, $directory] as $path) {
            if (is_link($path)) {
                throw new RuntimeException();
            }
            if (!file_exists($path)) {
                return [[], false, false];
            }
            if (!is_dir($path) || !is_readable($path) || (DIRECTORY_SEPARATOR === '/' && !is_executable($path))) {
                throw new RuntimeException();
            }
        }

        $handle = @opendir($directory);
        if ($handle === false) {
            throw new RuntimeException();
        }
        $names = [];
        $remaining = self::MAX_TOTAL_BYTES;
        $entries = 0;
        // An unseen record could invalidate any name already collected.
        $incomplete = [[], true, false];
        $skipped = false;
        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (++$entries > self::MAX_ENTRIES) {
                    return $incomplete;
                }
                if (!str_ends_with($entry, '.json')) {
                    continue;
                }
                if ($entry[0] === '.') {
                    $skipped = true;
                    continue;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_link($path) || !is_file($path)) {
                    throw new RuntimeException();
                }
                $limit = min(self::MAX_RECORD_BYTES, $remaining);
                $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
                if ($bytes === false) {
                    throw new RuntimeException();
                }
                if (strlen($bytes) > $limit) {
                    return $incomplete;
                }
                $remaining -= strlen($bytes);
                // The installed record adds one level around a manifest accepted at depth 64.
                $record = json_decode($bytes, true, 65);
                if (!$inventory) {
                    $name = is_array($record) ? self::validatedName($record) : null;
                    unset($record);
                    if ($name !== null) {
                        $key = Packages::canonicalName($name);
                        $names[$key] = array_key_exists($key, $names) ? null : ['name' => $name];
                    }
                    continue;
                }

                $name = $record['name'] ?? null;
                if (!is_string($name)) {
                    $skipped = true;
                    continue;
                }
                try {
                    Packages::validatePluginName($name);
                } catch (DwemerPluginPackageException) {
                    $skipped = true;
                    continue;
                }
                // Reserve corrupt records too. No member of a duplicate group should win.
                $key = Packages::canonicalName($name);
                $item = array_key_exists($key, $names) ? null : self::inventoryCard($record);
                unset($record);
                $names[$key] = $item;
                if (!isset($item['version'], $item['installed_at'])) {
                    $skipped = true;
                }
            }
        } finally {
            closedir($handle);
        }

        $names = array_filter($names);
        ksort($names, SORT_STRING);
        return [array_values(array_slice($names, 0, self::MAX_ITEMS)), count($names) > self::MAX_ITEMS, $skipped];
    }
}

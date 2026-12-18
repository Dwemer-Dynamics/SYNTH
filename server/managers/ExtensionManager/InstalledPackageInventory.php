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
            || !is_scalar($record['name'] ?? null) || !is_scalar($record['version'] ?? null)) {
            return null;
        }
        $name = (string)$record['name'];
        try {
            Packages::validatePluginName($name);
            Packages::validateVersion((string)$record['version']);
            return $name;
        } catch (DwemerPluginPackageException) {
            return null;
        }
    }

    /** @return array{items: list<array{name: string}>, truncated: bool} */
    public static function catalog(): array {
        $root = dirname(__DIR__, 2);
        $state = self::stateRoot($root);
        $directory = self::directory($state);
        // A failed stat below an inaccessible parent is not evidence of an empty inventory.
        foreach ([$root, dirname($state), $state, $directory] as $path) {
            if (is_link($path)) {
                throw new RuntimeException();
            }
            if (!file_exists($path)) {
                return ['items' => [], 'truncated' => false];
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
        $incomplete = ['items' => [], 'truncated' => true];
        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (++$entries > self::MAX_ENTRIES) {
                    return $incomplete;
                }
                if ($entry[0] === '.' || !str_ends_with($entry, '.json')) {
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
                $record = json_decode($bytes, true, 64);
                $name = is_array($record) ? self::validatedName($record) : null;
                unset($record);
                if ($name !== null) {
                    $key = Packages::canonicalName($name);
                    $names[$key] = array_key_exists($key, $names) ? null : ['name' => $name];
                }
            }
        } finally {
            closedir($handle);
        }

        $names = array_filter($names);
        ksort($names, SORT_STRING);
        return ['items' => array_values(array_slice($names, 0, self::MAX_ITEMS)), 'truncated' => count($names) > self::MAX_ITEMS];
    }
}

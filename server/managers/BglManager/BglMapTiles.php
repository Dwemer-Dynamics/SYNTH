<?php

/**
 * Keeps the Background Life map's terrain tiles, one folder per map: pictures built from the player's own game files
 * and kept on this server only.
 *
 * SYNTH ships no map image. Terrain tiles built from the player's local game files arrive via POST /api/v1/bgl/map-tiles
 * or bin/bgl-map-import.php. They are kept under data/bgl-maps/<map-id>/terrain/ (which Git ignores).
 * A tile of level L (32, 16, 8 or 4) covers L x L cells of 4096 units and is named after its south-west cell and a
 * 16-hex content signature: <level>.<x>.<y>.<sig16>.jpg. A newer tile for the same place and level replaces the older one.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use InvalidArgumentException;

final class BglMapTiles
{
    public const NAME = '/^(4|8|16|32)\.(-?\d{1,4})\.(-?\d{1,4})\.([0-9a-f]{16})\.jpg$/D';
    public const MAX_TILES = 4000;
    public const MAX_BYTES = 262144;
    public const DEFAULT_MAP = 'commonwealth';
    public const UPLOAD_TILES = 8;
    public const UPLOAD_MAX_BYTES = 3145728;
    public const MAX_CELL = 1024;

    /**
     * Returns the folder where a map's terrain tiles are stored, or throws for an invalid map id.
     */
    public static function directory(string $mapId = self::DEFAULT_MAP, ?string $baseRoot = null): string
    {
        if (preg_match(BglMapRegistry::ID, $mapId) !== 1 || in_array($mapId, BglMapRegistry::RESERVED_IDS, true)) {
            throw new InvalidArgumentException('Unknown map.');
        }
        $root = $baseRoot !== null ? rtrim($baseRoot, '/\\') : dirname(__DIR__, 2) . '/data/bgl-maps';

        return $root . '/' . $mapId . '/terrain';
    }

    /**
     * Lists a map's stored terrain tiles as [level, x, y, name], at most MAX_TILES.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: string}>
     */
    public static function list(string $mapId = self::DEFAULT_MAP, ?string $baseRoot = null): array
    {
        $directory = self::resolvedDirectory($mapId, $baseRoot, false);
        if ($directory === null) {
            return [];
        }
        $tiles = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (count($tiles) >= self::MAX_TILES) {
                break;
            }
            if (preg_match(self::NAME, $name, $match) === 1) {
                $file = $directory . DIRECTORY_SEPARATOR . $name;
                if (is_file($file) && !is_link($file)) {
                    $tiles[] = [(int) $match[1], (int) $match[2], (int) $match[3], $name];
                }
            }
        }

        return $tiles;
    }

    /**
     * Returns the verified path of a stored tile of a map, or null when the map id or tile name is invalid or missing.
     */
    public static function path(string $mapId, string $name, ?string $baseRoot = null): ?string
    {
        if (preg_match(BglMapRegistry::ID, $mapId) !== 1
            || in_array($mapId, BglMapRegistry::RESERVED_IDS, true)
            || preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $dir = self::resolvedDirectory($mapId, $baseRoot, false);
        if ($dir === null) {
            return null;
        }
        $candidate = $dir . DIRECTORY_SEPARATOR . $name;
        if (is_link($candidate) || !is_file($candidate)) {
            return null;
        }
        $resolved = realpath($candidate);
        if ($resolved === false || dirname($resolved) !== $dir) {
            return null;
        }
        $size = @filesize($resolved);
        if ($size === false || $size < 4 || $size > self::MAX_BYTES) {
            return null;
        }

        return $resolved;
    }

    /**
     * Stores one terrain tile under its content-addressed name, replacing any older tile of the same place and level.
     * Returns 'stored', 'unchanged', or 'refused'.
     */
    public static function store(
        string $mapId,
        int $level,
        int $x,
        int $y,
        string $sig,
        string $bytes,
        ?string $baseRoot = null
    ): string {
        if (preg_match(BglMapRegistry::ID, $mapId) !== 1
            || in_array($mapId, BglMapRegistry::RESERVED_IDS, true)
            || !in_array($level, [4, 8, 16, 32], true)
            || abs($x) > self::MAX_CELL
            || abs($y) > self::MAX_CELL
            || preg_match('/^[0-9a-f]{16}$/D', $sig) !== 1
            || strlen($bytes) < 4
            || strlen($bytes) > self::MAX_BYTES
            || !str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'refused';
        }
        $target = self::resolvedDirectory($mapId, $baseRoot, true);
        if ($target === null) {
            return 'refused';
        }
        $name = "{$level}.{$x}.{$y}.{$sig}.jpg";
        $key = "{$level}.{$x}.{$y}";
        $stored = self::storedByPlace($target);
        if (($stored[$key] ?? null) === $name) {
            return 'unchanged';
        }
        if (!isset($stored[$key]) && count($stored) >= self::MAX_TILES) {
            return 'refused';
        }
        $partial = $target . DIRECTORY_SEPARATOR . $name . '.part.' . bin2hex(random_bytes(4));
        if (@file_put_contents($partial, $bytes) !== strlen($bytes) || !@rename($partial, $target . DIRECTORY_SEPARATOR . $name)) {
            @unlink($partial);
            return 'refused';
        }
        if (isset($stored[$key])) {
            @unlink($target . DIRECTORY_SEPARATOR . $stored[$key]);
        }

        return 'stored';
    }

    /**
     * Copies terrain tiles from a local folder into a map, replacing older tiles of the same place and level.
     *
     * @return array{copied: int, unchanged: int, replaced: int, skipped: int}
     */
    public static function import(string $source, string $mapId = self::DEFAULT_MAP, ?string $baseRoot = null): array
    {
        if (!is_dir($source)) {
            throw new InvalidArgumentException('The source folder does not exist.');
        }
        $target = self::resolvedDirectory($mapId, $baseRoot, true);
        if ($target === null) {
            throw new InvalidArgumentException('The tile folder could not be created.');
        }
        $stored = self::storedByPlace($target);
        $counts = ['copied' => 0, 'unchanged' => 0, 'replaced' => 0, 'skipped' => 0];
        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $source . '/' . $name;
            $size = is_file($file) && !is_link($file) ? @filesize($file) : false;
            if (preg_match(self::NAME, $name, $match) !== 1 || $size === false || $size < 4
                || $size > self::MAX_BYTES || !self::isJpeg($file)) {
                $counts['skipped']++;
                continue;
            }
            $key = "{$match[1]}.{$match[2]}.{$match[3]}";
            if (($stored[$key] ?? null) === $name) {
                $counts['unchanged']++;
                continue;
            }
            if (count($stored) >= self::MAX_TILES && !isset($stored[$key])) {
                $counts['skipped']++;
                continue;
            }
            if (!copy($file, $target . '/' . $name)) {
                $counts['skipped']++;
                continue;
            }
            if (isset($stored[$key])) {
                @unlink($target . '/' . $stored[$key]);
                $counts['replaced']++;
            } else {
                $counts['copied']++;
            }
            $stored[$key] = $name;
        }

        return $counts;
    }

    /**
     * Resolves `<baseRoot>/<mapId>/terrain`, rejecting symlinks and paths escaping `<baseRoot>`.
     */
    private static function resolvedDirectory(string $mapId, ?string $baseRoot, bool $create): ?string
    {
        $root = $baseRoot !== null ? rtrim($baseRoot, '/\\') : dirname(__DIR__, 2) . '/data/bgl-maps';
        if ($create && !is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
            return null;
        }
        if (is_link($root) || !is_dir($root)) {
            return null;
        }
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return null;
        }
        $mapDir = $root . DIRECTORY_SEPARATOR . $mapId;
        if (is_link($mapDir)) {
            return null;
        }
        if ($create && !is_dir($mapDir) && !@mkdir($mapDir, 0775, true) && !is_dir($mapDir)) {
            return null;
        }
        if (!is_dir($mapDir)) {
            return null;
        }
        $realMap = realpath($mapDir);
        if ($realMap === false || dirname($realMap) !== $realRoot) {
            return null;
        }
        $terrainDir = $mapDir . DIRECTORY_SEPARATOR . 'terrain';
        if (is_link($terrainDir)) {
            return null;
        }
        if ($create && !is_dir($terrainDir) && !@mkdir($terrainDir, 0775, true) && !is_dir($terrainDir)) {
            return null;
        }
        if (!is_dir($terrainDir)) {
            return null;
        }
        $realTerrain = realpath($terrainDir);
        if ($realTerrain === false || dirname($realTerrain) !== $realMap) {
            return null;
        }

        return $realTerrain;
    }

    /**
     * @return array<string, string>
     */
    private static function storedByPlace(string $directory): array
    {
        $stored = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $stored["{$match[1]}.{$match[2]}.{$match[3]}"] = $name;
            }
        }

        return $stored;
    }

    private static function isJpeg(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = fread($handle, 3);
        fclose($handle);

        return $head === "\xFF\xD8\xFF";
    }
}

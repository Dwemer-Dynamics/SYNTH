<?php

/**
 * Lists the Background Life maps SYNTH can draw: shipped Fallout 4 manifests (Commonwealth, Far Harbor, Nuka-World),
 * user/mod manifests in data/bgl-maps/, and automatic maps (ws-<plugin>-<baseid>) for any other worldspace in the
 * location catalog that has placed locations.
 *
 * Manifests are plain JSON metadata only (never copyrighted game images). User manifests may either define a new map,
 * override a shipped map, hide a map ("enabled": false), or attach a local user-supplied image overlay ("image").
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use JsonException;
use Synth\Core\Entities\System\Location;

final class BglMapRegistry
{
    public const ID = '/^[a-z0-9][a-z0-9-]{0,63}$/D';
    public const REGIONS = ['regions', 'none'];
    public const LEVELS = [32, 16, 8, 4];
    public const RESERVED_IDS = ['maps', 'terrain'];
    public const MAX_MANIFEST_BYTES = 16384;
    public const MAX_USER_MANIFESTS = 64;
    private const AUTO_MARGIN_CELLS = 4;
    private const MAX_NAME = 80;
    private const MAX_ATTRIBUTION = 200;

    /** @var list<array<string, mixed>>|null */
    private ?array $maps = null;
    /** @var array<int, string>|null */
    private ?array $manifestIds = null;

    /**
     * @param list<array<string, mixed>>|null $worldspaces Catalog worldspaces, read from DB when null.
     * @param list<array<string, mixed>>|null $locations Placed catalog locations, read from DB when null.
     */
    public function __construct(
        private ?array $worldspaces = null,
        private ?array $locations = null,
        private readonly ?string $shippedDirectory = null,
        private readonly ?string $userDirectory = null,
    ) {
    }

    public static function shippedDirectory(): string
    {
        return dirname(__DIR__, 2) . '/resources/bgl-maps';
    }

    public static function userDirectory(): string
    {
        return dirname(__DIR__, 2) . '/data/bgl-maps';
    }

    /**
     * Returns all available maps in display order, including shipped manifests, user/mod manifests, and automatic maps
     * discovered from catalog worldspaces.
     *
     * @return list<array{id: string, name: string, order: int, source: string,
     *     worldspace: array{plugin: string, baseid: ?string, editor_id: ?string}, worldspace_id: ?int,
     *     cells: array{x0: int, y0: int, x1: int, y1: int}, levels: list<int>, regions: string, attribution: string,
     *     places: int, tiles: ?int}>
     */
    public function maps(): array
    {
        if ($this->maps !== null) {
            return $this->maps;
        }
        $this->worldspaces ??= Location::allWorldspaces();
        $this->locations ??= Location::allPlacedLocations();

        $placed = [];
        $extent = [];
        foreach ($this->locations as $row) {
            $map = $row['map_worldspace_id'] ?? null;
            if (!is_int($map) || !empty($row['hidden']) || $row['map_x'] === null || $row['map_y'] === null) {
                continue;
            }
            $placed[$map] = ($placed[$map] ?? 0) + 1;
            $cx = (int) floor((float) $row['map_x'] / 4096);
            $cy = (int) floor((float) $row['map_y'] / 4096);
            $box = $extent[$map] ?? [$cx, $cy, $cx, $cy];
            $extent[$map] = [min($box[0], $cx), min($box[1], $cy), max($box[2], $cx), max($box[3], $cy)];
        }

        $maps = [];
        $taken = [];
        foreach ($this->listedManifests() as [$manifest, $row, $worldspaceId]) {
            if ($worldspaceId !== null) {
                $taken[$worldspaceId] = true;
            }
            $lod = is_array($row['lod'] ?? null) ? $row['lod'] : null;
            $cells = $manifest['cells'] ?? self::cellsOf($extent[$worldspaceId] ?? null, $lod);
            $grid = $manifest['grid'] ?? self::gridOf($lod);
            $maps[] = $this->describe(
                $manifest,
                $worldspaceId,
                $placed[$worldspaceId] ?? 0,
                $cells,
                $grid,
                $manifest['levels'] ?? self::levelsOf($lod)
            );
        }

        $names = [];
        foreach ($maps as $map) {
            $names[mb_strtolower($map['name'], 'UTF-8')] = true;
            if ($map['worldspace']['editor_id'] !== null) {
                $names[mb_strtolower($map['worldspace']['editor_id'], 'UTF-8')] = true;
            }
        }
        $order = 1000;
        foreach ($this->worldspaces as $row) {
            $id = (int) $row['worldspace_id'];
            if (($row['map_worldspace_id'] ?? null) !== $id || isset($taken[$id]) || ($placed[$id] ?? 0) === 0) {
                continue;
            }
            $lod = is_array($row['lod'] ?? null) ? $row['lod'] : null;
            $editorId = is_string($row['editor_id'] ?? null) ? $row['editor_id'] : null;
            $baseHex = self::normalizeBaseId($row['baseid'] ?? null) ?? '00000000';
            $name = self::text($row['name'] ?? null, self::MAX_NAME)
                ?? self::text($editorId, self::MAX_NAME)
                ?? $baseHex;
            if (isset($names[mb_strtolower($name, 'UTF-8')])) {
                $name .= ' (' . pathinfo((string) $row['plugin'], PATHINFO_FILENAME) . ')';
            }
            $names[mb_strtolower($name, 'UTF-8')] = true;
            $manifest = [
                'id' => self::autoId((string) $row['plugin'], $baseHex),
                'name' => $name,
                'order' => $order++,
                'source' => 'auto',
                'worldspace' => [
                    'plugin' => strtolower((string) $row['plugin']),
                    'baseid' => $baseHex,
                    'editor_id' => $editorId,
                ],
                'regions' => 'none',
                'attribution' => '',
            ];
            $taken[$id] = true;
            $maps[] = $this->describe(
                $manifest,
                $id,
                $placed[$id],
                self::cellsOf($extent[$id] ?? null, $lod),
                self::gridOf($lod),
                self::levelsOf($lod)
            );
        }

        return $this->maps = $maps;
    }

    /**
     * Attaches the stored terrain tile count to each map entry.
     *
     * @param list<array<string, mixed>> $maps
     * @return list<array<string, mixed>>
     */
    public static function withTileCounts(array $maps, ?string $tilesRoot = null): array
    {
        return array_map(
            static fn (array $map): array => ['tiles' => count(BglMapTiles::list((string) $map['id'], $tilesRoot))] + $map,
            $maps
        );
    }

    /**
     * Returns one listed map by id, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->maps() as $map) {
            if ($map['id'] === $id) {
                return $map;
            }
        }

        return null;
    }

    /**
     * Returns the map id for a catalog map_worldspace_id without scanning locations.
     */
    public function idForWorldspace(?int $mapWorldspaceId): ?string
    {
        if ($mapWorldspaceId === null) {
            return null;
        }
        if ($this->manifestIds === null) {
            $this->manifestIds = [];
            foreach ($this->listedManifests() as [$manifest, , $worldspaceId]) {
                if ($worldspaceId !== null) {
                    $this->manifestIds[$worldspaceId] = $manifest['id'];
                }
            }
        }
        if (isset($this->manifestIds[$mapWorldspaceId])) {
            return $this->manifestIds[$mapWorldspaceId];
        }
        foreach ($this->worldspaces ?? [] as $row) {
            if ((int) $row['worldspace_id'] === $mapWorldspaceId) {
                if (($row['map_worldspace_id'] ?? null) !== $mapWorldspaceId) {
                    return null;
                }
                $baseHex = self::normalizeBaseId($row['baseid'] ?? null) ?? '00000000';

                return self::autoId((string) $row['plugin'], $baseHex);
            }
        }

        return null;
    }

    /**
     * Resolves a worldspace by plugin and either 8-hex baseid or editor_id to its listed map.
     *
     * @return array<string, mixed>|null
     */
    public function findByWorldspace(string $plugin, string|int|null $baseid = null, ?string $editorId = null): ?array
    {
        $plugin = strtolower(trim($plugin));
        $normalizedBase = self::normalizeBaseId($baseid);
        $normalizedEditor = is_string($editorId) && trim($editorId) !== '' ? strtolower(trim($editorId)) : null;
        if ($plugin === '' && $normalizedEditor === null) {
            return null;
        }

        $this->worldspaces ??= Location::allWorldspaces();
        if ($plugin !== '') {
            foreach ($this->worldspaces as $row) {
                if (strtolower((string) ($row['plugin'] ?? '')) !== $plugin) {
                    continue;
                }
                $rowBase = self::normalizeBaseId($row['baseid'] ?? null);
                $rowEditor = is_string($row['editor_id'] ?? null) ? strtolower(trim($row['editor_id'])) : null;
                $matchesBase = $normalizedBase !== null && $rowBase === $normalizedBase;
                $matchesEditor = $normalizedEditor !== null && $rowEditor === $normalizedEditor;
                if (!$matchesBase && !$matchesEditor) {
                    continue;
                }
                $mapWorldspaceId = is_int($row['map_worldspace_id'] ?? null) ? $row['map_worldspace_id'] : null;
                foreach ($this->maps() as $map) {
                    if ($mapWorldspaceId !== null && $map['worldspace_id'] === $mapWorldspaceId) {
                        return $map;
                    }
                }
            }
        }

        // Fallback to manifest matching when the catalog has not been populated yet, or unique editor_id lookup.
        $editorMatches = [];
        foreach ($this->maps() as $map) {
            $mPlugin = strtolower((string) ($map['worldspace']['plugin'] ?? ''));
            $mBase = self::normalizeBaseId($map['worldspace']['baseid'] ?? null);
            $mEditor = is_string($map['worldspace']['editor_id'] ?? null) ? strtolower(trim($map['worldspace']['editor_id'])) : null;
            if ($plugin !== '') {
                if ($mPlugin !== $plugin) {
                    continue;
                }
                if (($normalizedBase !== null && $mBase === $normalizedBase)
                    || ($normalizedEditor !== null && $mEditor === $normalizedEditor)) {
                    return $map;
                }
            } elseif ($normalizedEditor !== null && $mEditor === $normalizedEditor) {
                $editorMatches[] = $map;
            }
        }

        return count($editorMatches) === 1 ? $editorMatches[0] : null;
    }

    /**
     * Validates and normalizes one manifest JSON payload.
     *
     * @return array<string, mixed>|null
     */
    public static function check(string $json, string $source, ?string $filenameId = null): ?array
    {
        try {
            $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($value)) {
            return null;
        }
        $id = is_string($value['id'] ?? null) ? $value['id'] : $filenameId;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1 || in_array($id, self::RESERVED_IDS, true)) {
            return null;
        }
        // User overlay files may specify only {"enabled": false} or {"image": ...} to patch a shipped manifest.
        if ($source === 'user' && !isset($value['worldspace']) && !isset($value['name'])) {
            $overlay = ['id' => $id, 'overlay' => true, 'source' => 'user'];
            if (array_key_exists('enabled', $value)) {
                if (!is_bool($value['enabled'])) {
                    return null;
                }
                $overlay['enabled'] = $value['enabled'];
            }
            return $overlay;
        }
        if (!is_array($value['worldspace'] ?? null)) {
            return null;
        }
        $world = $value['worldspace'];
        $name = self::text($value['name'] ?? null, self::MAX_NAME);
        if ($name === null
            || !is_string($world['plugin'] ?? null)
            || preg_match('/^[^\/\\\\\x00-\x1f]{1,128}\.(esm|esp|esl)$/Di', $world['plugin']) !== 1) {
            return null;
        }
        $baseid = self::normalizeBaseId($world['baseid'] ?? null);
        $editorId = self::text($world['editor_id'] ?? null, 64);
        if ($baseid === null && $editorId === null) {
            return null;
        }
        $regions = $value['regions'] ?? 'none';
        if (!in_array($regions, self::REGIONS, true)) {
            return null;
        }
        $manifest = [
            'id' => $id,
            'name' => $name,
            'order' => is_int($value['order'] ?? null) ? max(-10000, min(10000, $value['order'])) : 100,
            'enabled' => ($value['enabled'] ?? true) !== false,
            'source' => $source,
            'worldspace' => [
                'plugin' => strtolower($world['plugin']),
                'baseid' => $baseid,
                'editor_id' => $editorId,
            ],
            'regions' => $regions,
            'attribution' => self::text($value['attribution'] ?? null, self::MAX_ATTRIBUTION) ?? '',
        ];
        if (array_key_exists('cells', $value)) {
            $cells = self::cells($value['cells']);
            if ($cells === null) {
                return null;
            }
            $manifest['cells'] = $cells;
        }
        if (array_key_exists('grid', $value)) {
            $grid = self::grid($value['grid']);
            if ($grid === null) {
                return null;
            }
            $manifest['grid'] = $grid;
        }
        if (array_key_exists('levels', $value)) {
            $levels = is_array($value['levels']) ? array_values(array_intersect(self::LEVELS, $value['levels'])) : [];
            if ($levels === [] || count($levels) !== count($value['levels'])) {
                return null;
            }
            $manifest['levels'] = $levels;
        }

        return $manifest;
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: ?array<string, mixed>, 2: ?int}>
     */
    private function listedManifests(): array
    {
        $this->worldspaces ??= Location::allWorldspaces();
        $byBase = [];
        $byEditor = [];
        foreach ($this->worldspaces as $row) {
            $plugin = strtolower((string) ($row['plugin'] ?? ''));
            $base = self::normalizeBaseId($row['baseid'] ?? null);
            if ($plugin !== '' && $base !== null) {
                $byBase[$plugin . ':' . $base] = $row;
            }
            $ed = is_string($row['editor_id'] ?? null) ? strtolower(trim($row['editor_id'])) : '';
            if ($plugin !== '' && $ed !== '') {
                $byEditor[$plugin . ':' . $ed][] = $row;
            }
        }

        $manifests = $this->manifests($this->shippedDirectory ?? self::shippedDirectory(), 'shipped');
        foreach ($this->manifests($this->userDirectory ?? self::userDirectory(), 'user') as $id => $manifest) {
            if (!empty($manifest['overlay'])) {
                if (isset($manifests[$id]) && array_key_exists('enabled', $manifest)) {
                    $manifests[$id]['enabled'] = $manifest['enabled'];
                }
                continue;
            }
            $manifests[$id] = $manifest;
        }

        uasort($manifests, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        $listed = [];
        $taken = [];
        foreach ($manifests as $manifest) {
            if (!$manifest['enabled']) {
                continue;
            }
            $plugin = $manifest['worldspace']['plugin'];
            $base = $manifest['worldspace']['baseid'];
            $ed = $manifest['worldspace']['editor_id'] !== null ? strtolower($manifest['worldspace']['editor_id']) : null;
            $row = $base !== null ? ($byBase[$plugin . ':' . $base] ?? null) : null;
            if ($row === null && $ed !== null) {
                $matches = $byEditor[$plugin . ':' . $ed] ?? [];
                if (count($matches) === 1) {
                    $row = $matches[0];
                }
            }
            $worldspaceId = is_int($row['map_worldspace_id'] ?? null) ? $row['map_worldspace_id'] : null;
            // Shipped Fallout 4 maps remain listed even before catalog sync so the switcher works out of the box.
            if ($worldspaceId === null && $manifest['source'] !== 'shipped') {
                continue;
            }
            if ($worldspaceId !== null && isset($taken[$worldspaceId])) {
                continue;
            }
            if ($worldspaceId !== null) {
                $taken[$worldspaceId] = true;
            }
            $listed[] = [$manifest, $row, $worldspaceId];
        }

        return $listed;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function manifests(string $directory, string $source): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $manifests = [];
        $read = 0;
        foreach (scandir($directory) ?: [] as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            if ($source === 'user' && ++$read > self::MAX_USER_MANIFESTS) {
                break;
            }
            $path = $directory . '/' . $file;
            if (!is_file($path) || is_link($path) || @filesize($path) > self::MAX_MANIFEST_BYTES) {
                continue;
            }
            $manifest = self::check((string) file_get_contents($path), $source, basename($file, '.json'));
            if ($manifest !== null) {
                $manifests[$manifest['id']] = $manifest;
            }
        }

        return $manifests;
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array{x0: int, y0: int, x1: int, y1: int} $cells
     * @param array{x0: int, y0: int} $grid
     * @param list<int> $levels
     * @return array<string, mixed>
     */
    private function describe(array $manifest, ?int $worldspaceId, int $places, array $cells, array $grid, array $levels): array
    {
        return [
            'id' => $manifest['id'],
            'name' => $manifest['name'],
            'order' => $manifest['order'],
            'source' => $manifest['source'],
            'worldspace' => $manifest['worldspace'],
            'worldspace_id' => $worldspaceId,
            'cells' => $cells,
            'grid' => $grid,
            'levels' => $levels,
            'regions' => $manifest['regions'],
            'attribution' => $manifest['attribution'],
            'places' => $places,
            'tiles' => null,
        ];
    }

    /**
     * @return array{x0: int, y0: int}|null
     */
    private static function grid(mixed $grid): ?array
    {
        if (!is_array($grid)) {
            return null;
        }
        if (!is_int($grid['x0'] ?? null) || !is_int($grid['y0'] ?? null)
            || abs($grid['x0']) > BglMapTiles::MAX_CELL || abs($grid['y0']) > BglMapTiles::MAX_CELL) {
            return null;
        }

        return ['x0' => $grid['x0'], 'y0' => $grid['y0']];
    }

    /**
     * @param array<string, int>|null $lod
     * @return array{x0: int, y0: int}
     */
    private static function gridOf(?array $lod): array
    {
        if ($lod !== null && is_int($lod['x0'] ?? null) && is_int($lod['y0'] ?? null)
            && abs($lod['x0']) <= BglMapTiles::MAX_CELL && abs($lod['y0']) <= BglMapTiles::MAX_CELL) {
            return ['x0' => $lod['x0'], 'y0' => $lod['y0']];
        }

        return ['x0' => 0, 'y0' => 0];
    }

    /**
     * @return array{x0: int, y0: int, x1: int, y1: int}|null
     */
    private static function cells(mixed $cells): ?array
    {
        if (!is_array($cells)) {
            return null;
        }
        $values = [];
        foreach (['x0', 'y0', 'x1', 'y1'] as $key) {
            if (!is_int($cells[$key] ?? null) || abs($cells[$key]) > BglMapTiles::MAX_CELL) {
                return null;
            }
            $values[$key] = $cells[$key];
        }

        return $values['x0'] <= $values['x1'] && $values['y0'] <= $values['y1'] ? $values : null;
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int}|null $extent
     * @param array<string, int>|null $lod
     * @return array{x0: int, y0: int, x1: int, y1: int}
     */
    private static function cellsOf(?array $extent, ?array $lod): array
    {
        if ($extent !== null) {
            $m = self::AUTO_MARGIN_CELLS;

            return ['x0' => $extent[0] - $m, 'y0' => $extent[1] - $m, 'x1' => $extent[2] + $m, 'y1' => $extent[3] + $m];
        }
        if ($lod !== null) {
            return ['x0' => $lod['x0'], 'y0' => $lod['y0'], 'x1' => $lod['x0'] + $lod['stride'] - 1, 'y1' => $lod['y0'] + $lod['stride'] - 1];
        }

        return ['x0' => -1, 'y0' => -1, 'x1' => 0, 'y1' => 0];
    }

    /**
     * @param array<string, int>|null $lod
     * @return list<int>
     */
    private static function levelsOf(?array $lod): array
    {
        if ($lod === null) {
            return self::LEVELS;
        }
        $levels = array_values(array_filter(self::LEVELS, static fn (int $level): bool => $level >= $lod['min_level'] && $level <= $lod['max_level']));

        return $levels === [] ? self::LEVELS : $levels;
    }

    public static function autoId(string $plugin, string $baseid): string
    {
        $stem = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($plugin, PATHINFO_FILENAME))), '-');

        return 'ws-' . substr($stem === '' ? 'plugin' : $stem, 0, 40) . '-' . strtolower($baseid);
    }

    public static function normalizeBaseId(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0 && $value <= 0xFFFFFFFF) {
            return strtoupper(str_pad(dechex($value), 8, '0', STR_PAD_LEFT));
        }
        if (is_string($value)) {
            $clean = trim($value);
            if (str_starts_with(strtolower($clean), '0x')) {
                $clean = substr($clean, 2);
            }
            if (preg_match('/^[0-9a-fA-F]{1,8}$/D', $clean) === 1) {
                return strtoupper(str_pad($clean, 8, '0', STR_PAD_LEFT));
            }
        }

        return null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $value));

        return $value === '' || mb_strlen($value, 'UTF-8') > $max ? null : $value;
    }
}

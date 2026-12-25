<?php

// BglMap: the Background Life map (CHIM 4 parity: chevo's BglMapRegistry, the map and positions routes, for Fallout 4). It
// lists the maps the page can switch between (the Commonwealth, Far Harbor and Nuka-World), places the catalog's locations
// on them, and works out one marker per roster NPC (its position, or its running routine's place) and one per story trip, and
// where the player is. Coordinates stay game units (x east, y north); the page projects them.
//
// No map picture ships with SYNTH: the game's own map art belongs to the game's publisher and may not be redistributed. A map is drawn from the
// location catalog under a cell grid, or over a picture the user supplies (resources/bgl-maps/README.md). Read-only.

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\BglNavGraph;
use Synth\Core\Entities\System\Location;
use Synth\Core\Entities\System\NpcPlace;
use Synth\Managers\LocationManager\LocationVicinity;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

/** The maps, places and markers of the Background Life map page. */
final class BglMap
{
    // A map id: lower-case letters, digits and dashes.
    public const ID = '/\A[a-z0-9][a-z0-9-]{0,63}\z/';
    public const IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    public const MAX_IMAGE_BYTES = 16 * 1024 * 1024;
    // How long the page's player read waits for the game.
    public const PLAYER_TIMEOUT_MS = 800;
    private const MAX_MANIFEST_BYTES = 4096;
    private const MAX_PLACES = 1500;
    private const CELL = 4096.0;
    // Cells drawn around the catalog's places.
    private const MARGIN_CELLS = 2;
    private const MAX_COORDINATE = 1000000.0;

    /** The folder of the map manifests shipped with the server. */
    public static function shippedDirectory(): string
    {
        return dirname(__DIR__, 2) . '/resources/bgl-maps';
    }

    /** The folder of the user's map pictures and their manifests; Git and updates leave it alone. */
    public static function userDirectory(): string
    {
        return dirname(__DIR__, 2) . '/data/bgl-maps';
    }

    /**
     * Everything the map page draws for one playthrough: the maps, the catalog's places on them (with the playthrough's
     * discovered flag) and a marker per enrolled NPC of the overview (BglRoster::overview).
     *
     * @param array{npcs: list<array<string, mixed>>} $overview
     * @return array{maps: list<array<string, mixed>>, places: list<array<string, mixed>>, markers: list<array<string, mixed>>, reveal_all: bool}
     */
    public static function view(string $playthroughId, array $overview): array
    {
        $maps = self::maps();
        $byWorldspace = [];
        foreach ($maps as $map) {
            if ($map['worldspace_id'] !== null) {
                $byWorldspace[$map['worldspace_id']] = $map['id'];
            }
        }
        $reveal = BglRoster::setting('BGL_MAP_REVEAL_ALL') === true;
        $visits = null;
        if (!$reveal) {
            $visits = [];
            foreach (BglLife::playerLocationRefs(null, $playthroughId) as $reference) {
                $ref = LocationVicinity::localRef($reference);
                if ($ref !== null) {
                    $visits[] = ['plugin' => $ref[0], 'baseid' => $ref[1]];
                }
            }
        }
        $places = [];
        $placesById = [];
        $visible = [];
        $visibleNames = [];
        foreach (Location::mapPlaces(null, array_keys($byWorldspace), $playthroughId, self::MAX_PLACES, $visits, $reveal) as $place) {
            $visible[strtolower($place['plugin'])][$place['baseid']] = $place['location_id'];
            $visibleNames[mb_strtolower($place['name'], 'UTF-8')] ??= $place;
            $entry = [
                'id' => $place['location_id'],
                'map' => $byWorldspace[$place['map_worldspace_id']],
                'name' => $place['name'],
                'x' => $place['x'],
                'y' => $place['y'],
                'tags' => $place['tags'],
                'discovered' => $place['discovered'],
                'parent' => $place['parent_id'],
                'region' => $place['region_id'] ?? null,
                'own' => $place['own_point'],
            ];
            $places[] = $entry;
            $placesById[$place['location_id']] = $entry;
        }

        // Only link to a visible dot by exact identity. A nickname never establishes a map or a position.
        $placeId = static function (?array $location) use ($visible): ?int {
            $ref = LocationVicinity::localRef(['form_id' => $location['location_form_id'] ?? $location['form_id'] ?? null,
                'origin_plugin' => $location['location_plugin'] ?? $location['plugin'] ?? null]);

            return $ref === null ? null : ($visible[$ref[0]][$ref[1]] ?? null);
        };

        $enrolled = array_values(array_filter($overview['npcs'], static fn (array $npc): bool => $npc['state'] === 'enrolled'));
        $ids = [];
        $points = [];
        foreach ($enrolled as $npc) {
            $location = $npc['where'] === 'routine' ? $npc['routine']['place'] : ($npc['seen']['location'] ?? null);
            $ids[$npc['form_id']] = $placeId($location);
            $points[$npc['form_id']] = $reveal || $ids[$npc['form_id']] !== null ? self::npcPoint($npc, $byWorldspace) : null;
        }
        // A trip goes to a roster NPC (a visit, placed at that NPC's marker) or to a named place the catalog knows.
        $byName = [];
        foreach ($enrolled as $npc) {
            $byName[mb_strtolower($npc['name'], 'UTF-8')] ??= $points[$npc['form_id']];
        }
        $named = $reveal ? Location::mapPointsByName(null, array_values(array_filter(array_map(static fn (array $npc): ?string
            => $npc['trip']['place'] ?? null, $enrolled)))) : $visibleNames;
        $mapsById = [];
        foreach ($maps as $m) {
            $mapsById[$m['id']] = $m;
        }
        try {
            $navGraph = BglNavGraph::newest(null);
        } catch (\Throwable) {
            $navGraph = null;
        }
        $routeBetween = static function (?array $fromPos, ?array $toPos) use ($mapsById, $navGraph): ?array {
            if (!is_array($fromPos) || !is_array($toPos) || ($fromPos['map'] ?? null) !== ($toPos['map'] ?? null)) {
                return null;
            }
            if ($navGraph === null) {
                return [[(float) $fromPos['x'], (float) $fromPos['y']], [(float) $toPos['x'], (float) $toPos['y']]];
            }
            $mapMeta = $mapsById[$fromPos['map']] ?? null;
            $plugin = is_string($mapMeta['plugin'] ?? null) ? $mapMeta['plugin'] : null;
            $baseid = is_string($mapMeta['baseid'] ?? null) ? ('0x' . strtoupper($mapMeta['baseid'])) : null;
            $from = [
                'interior' => false,
                'x' => (float) $fromPos['x'],
                'y' => (float) $fromPos['y'],
                'z' => 0.0,
                'cell_form_id' => null,
                'cell_plugin' => null,
                'worldspace_form_id' => $baseid,
                'worldspace_plugin' => $plugin,
            ];
            $to = [
                'interior' => false,
                'x' => (float) $toPos['x'],
                'y' => (float) $toPos['y'],
                'z' => 0.0,
                'cell_form_id' => null,
                'cell_plugin' => null,
                'worldspace_form_id' => $baseid,
                'worldspace_plugin' => $plugin,
            ];

            return BglRoutes::polyline($from, $to, $navGraph);
        };

        $markers = [];
        foreach ($enrolled as $npc) {
            $trip = $npc['trip'];
            $remembered = [];
            $destination = $trip === null ? null : mb_strtolower($trip['place'], 'UTF-8');
            foreach (NpcPlace::forNpc(null, $playthroughId, $npc['form_id'], NpcTaskActions::MAX_PLACES, $npc['plugin']) as $memory) {
                // Travel stories retain only a name. An owned nickname can collide with a different catalog location.
                if ($destination === mb_strtolower($memory['name'], 'UTF-8')) {
                    $destination = null;
                }
                $id = $placeId($memory);
                if ($reveal || $id !== null) {
                    $remembered[] = ['name' => $memory['name'], 'place_id' => $id];
                }
            }
            if (!$reveal && ($destination === null || !isset($visibleNames[$destination]))) {
                $trip = null;
            }
            $tripPoint = null;
            if ($trip !== null && $destination !== null) {
                $tripPoint = ($trip['with'] === null ? null : ($byName[mb_strtolower($trip['with'], 'UTF-8')] ?? null))
                    ?? self::catalogPoint($named[$destination] ?? null, $byWorldspace, 'place');
            }
            $tripPos = $tripPoint === null ? null : ['map' => $tripPoint['map'], 'x' => $tripPoint['x'], 'y' => $tripPoint['y']];
            $route = $routeBetween($points[$npc['form_id']], $tripPos);
            $markers[] = ['place_id' => $ids[$npc['form_id']], 'remembered' => $remembered,
                'form_id' => $npc['form_id'], 'name' => $npc['name'], 'where' => $npc['where'],
                'dead' => $npc['seen']['dead'] ?? false, 'position' => $points[$npc['form_id']],
                'route' => $route,
                'trip' => $trip === null ? null : ['place' => $trip['place'], 'with' => $trip['with'], 'date' => $trip['date'],
                    'position' => $tripPos]];
        }

        $markersByForm = [];
        foreach ($markers as $m) {
            $markersByForm[$m['form_id']] = $m;
        }
        $terrain = [];
        foreach ($maps as &$map) {
            $tiles = BglMapTiles::list($map['id']);
            $terrain[$map['id']] = $tiles;
            $map['tiles'] = count($tiles);
        }
        unset($map);
        $scheduled = BglScheduledTrips::forPlaythrough($playthroughId, $byWorldspace, $markersByForm, $placesById, $reveal);
        foreach ($scheduled['trips'] as &$scheduledTrip) {
            if (!isset($scheduledTrip['route'])) {
                $scheduledTrip['route'] = $routeBetween($scheduledTrip['from_position'] ?? null, $scheduledTrip['to_position'] ?? null);
            }
        }
        unset($scheduledTrip);

        return [
            'maps' => $maps,
            'places' => $places,
            'markers' => $markers,
            'terrain' => $terrain,
            'trips' => $scheduled['trips'],
            'trips_as_of' => $scheduled['as_of'],
            'reveal_all' => $reveal,
        ];
    }

    /**
     * Where the player is: asked of the running flat game when one is bound to the channel for this playthrough (`live`),
     * else the active flat load's newest context. Null when neither places the player on a map.
     *
     * @return array{live: bool, place: ?string, interior: bool, position: ?array{map: string, x: float, y: float, precision: string}}|null
     */
    public static function player(string $playthroughId): ?array
    {
        $maps = self::maps();
        $byWorldspace = [];
        foreach ($maps as $map) {
            if ($map['worldspace_id'] !== null) {
                $byWorldspace[$map['worldspace_id']] = $map['id'];
            }
        }
        // A busy or older game leaves the player at the newest context's place.
        $sample = BglTracker::livePlayer($playthroughId, self::PLAYER_TIMEOUT_MS);
        if ($sample !== null) {
            $name = $sample['location']['name'] ?? $sample['cell']['name'] ?? $sample['worldspace']['name'] ?? null;

            return ['live' => true, 'place' => $name, 'interior' => $sample['interior'],
                'position' => self::samplePoint($sample, $byWorldspace)];
        }
        $world = BglLife::mapWorld(null, $playthroughId);
        if ($world === null) {
            return null;
        }
        $ref = LocationVicinity::localRef($world['location_ref'] ?? null);
        $point = $ref === null ? null : self::catalogPoint(Location::mapPointOfRef(null, $ref[0], $ref[1]), $byWorldspace, 'place');

        return ['live' => false, 'place' => is_string($world['location'] ?? null) ? $world['location'] : null,
            'interior' => ($world['interior'] ?? false) === true, 'position' => $point];
    }

    /**
     * The page offers shipped maps in order. Only a unique plugin and editor id match binds a catalog worldspace.
     * Bounds use catalog places with a margin, else the manifest's cells. A user manifest can supply a picture (`image`)
     * or hide a map with `"enabled": false`.
     *
     * @return list<array{id: string, name: string, plugin: string, worldspace_id: ?int, places: int,
     *     bounds: array{x0: float, y0: float, x1: float, y1: float}, image: ?array{nw: array{0: float, 1: float}, se: array{0: float, 1: float}}}>
     */
    public static function maps(bool $recordedPlace = false): array {
        $maps = [];
        // Recorded places require current visibility and an exact world, even in a reused PHP process.
        $users = self::manifests(self::userDirectory(), $recordedPlace);
        $shipped = self::manifests(self::shippedDirectory(), $recordedPlace);
        if ($users === null || $shipped === null) {
            return [];
        }
        foreach ($shipped as $id => $manifest) {
            $user = $users[$id] ?? [];
            if (($user['enabled'] ?? true) === false) {
                continue;
            }
            $plugin = strtolower($manifest['worldspace']['plugin']);
            $editorId = $manifest['worldspace']['editor_id'];
            $exact = trim($plugin) === '' || trim($editorId) === '' ? [] : Location::mapWorldspaces(null, $plugin, $editorId);
            $row = count($exact) === 1 ? $exact[0] : null;
            if ($recordedPlace && $row === null) {
                continue;
            }
            $cells = $manifest['cells'];
            $margin = self::MARGIN_CELLS * self::CELL;
            $bounds = $row === null
                ? ['x0' => $cells['x0'] * self::CELL, 'y0' => $cells['y0'] * self::CELL, 'x1' => ($cells['x1'] + 1) * self::CELL,
                    'y1' => ($cells['y1'] + 1) * self::CELL]
                : ['x0' => $row['min_x'] - $margin, 'y0' => $row['min_y'] - $margin, 'x1' => $row['max_x'] + $margin,
                    'y1' => $row['max_y'] + $margin];
            $maps[] = [
                'id' => $id,
                'name' => $manifest['name'],
                'order' => $manifest['order'],
                'plugin' => $plugin,
                'baseid' => $manifest['worldspace']['baseid'] ?? null,
                'worldspace_id' => $row['worldspace_id'] ?? null,
                'places' => $row['places'] ?? 0,
                'cells' => $cells,
                'grid' => $manifest['grid'] ?? ['x0' => 0, 'y0' => 0],
                'levels' => $manifest['levels'] ?? BglMapRegistry::LEVELS,
                'regions' => $manifest['regions'] ?? 'regions',
                'bounds' => $bounds,
                'image' => self::image($id, $user),
            ];
        }
        if (!$recordedPlace) {
            $knownIds = array_column($maps, 'id');
            $knownWorldspaces = array_values(array_filter(array_column($maps, 'worldspace_id'), 'is_int'));
            try {
                foreach ((new BglMapRegistry())->maps() as $regMap) {
                    if ($regMap['source'] === 'shipped' || in_array($regMap['id'], $knownIds, true)) {
                        continue;
                    }
                    if ($regMap['worldspace_id'] !== null && in_array($regMap['worldspace_id'], $knownWorldspaces, true)) {
                        continue;
                    }
                    $c = $regMap['cells'];
                    $maps[] = [
                        'id' => $regMap['id'],
                        'name' => $regMap['name'],
                        'order' => $regMap['order'],
                        'plugin' => $regMap['worldspace']['plugin'],
                        'baseid' => $regMap['worldspace']['baseid'] ?? null,
                        'worldspace_id' => $regMap['worldspace_id'],
                        'places' => $regMap['places'],
                        'cells' => $c,
                        'grid' => $regMap['grid'] ?? ['x0' => 0, 'y0' => 0],
                        'levels' => $regMap['levels'],
                        'regions' => $regMap['regions'],
                        'bounds' => [
                            'x0' => $c['x0'] * self::CELL,
                            'y0' => $c['y0'] * self::CELL,
                            'x1' => ($c['x1'] + 1) * self::CELL,
                            'y1' => ($c['y1'] + 1) * self::CELL,
                        ],
                        'image' => self::image($regMap['id'], $users[$regMap['id']] ?? []),
                    ];
                }
            } catch (\Throwable) {
                // Keep shipped maps if catalog worldspaces cannot be scanned.
            }
        }
        usort($maps, static fn (array $left, array $right): int => [$left['order'], $left['id']] <=> [$right['order'], $right['id']]);

        return array_map(static function (array $map): array {
            unset($map['order']);

            return $map;
        }, $maps);
    }

    /**
     * The user's picture of a map as a readable file and its media type, or null (no picture, or one that breaks the rules).
     *
     * @return array{path: string, type: string}|null
     */
    public static function imageFile(string $mapId): ?array
    {
        if (preg_match(self::ID, $mapId) !== 1) {
            return null;
        }
        $file = self::manifests(self::userDirectory())[$mapId]['image']['file'] ?? null;
        if (!is_string($file)) {
            return null;
        }
        $directory = realpath(self::userDirectory());
        $path = realpath(self::userDirectory() . '/' . $file);
        $size = $path === false ? false : @filesize($path);
        if ($directory === false || $path === false || dirname($path) !== $directory || !is_file($path) || $size === false
            || $size < 1 || $size > self::MAX_IMAGE_BYTES) {
            return null;
        }

        return ['path' => $path, 'type' => self::IMAGE_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))]];
    }

    /**
     * The manifests of one folder, keyed by map id; a file that is malformed, too large or out of range is skipped. Shipped
     * manifests need `name`, `worldspace.plugin`, `worldspace.editor_id` and `cells`; a user manifest only carries `enabled` and
     * `image`.
     *
     * @return array<string, array<string, mixed>>|null A strict refresh with incomplete visibility withholds all maps.
     */
    private static function manifests(string $directory, bool $refresh = false): ?array {
        static $read = [];
        if (!$refresh && isset($read[$directory])) {
            return $read[$directory];
        }
        $shipped = $directory === self::shippedDirectory();
        $manifests = [];
        if ($refresh) {
            clearstatcache(true, $directory);
            // The optional override folder may be absent. Never treat a failed scan as a missing override.
            if (!$shipped && !file_exists($directory) && !is_link($directory) && is_executable(dirname($directory))) {
                return [];
            }
            if (!is_dir($directory)) {
                return null;
            }
        }
        $paths = glob($directory . '/*.json', $refresh ? GLOB_ERR : 0);
        if ($refresh && ($paths === false || count($paths) > 16)) {
            return null;
        }
        foreach (array_slice($paths ?: [], 0, 16) as $path) {
            $id = basename($path, '.json');
            if ($refresh) {
                clearstatcache(true, $path);
                if (!is_file($path) || !is_readable($path)) {
                    return null;
                }
            }
            $size = @filesize($path);
            if (preg_match(self::ID, $id) !== 1 || $size === false || $size > self::MAX_MANIFEST_BYTES) {
                continue;
            }
            try {
                $manifest = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (!is_array($manifest) || ($manifest['id'] ?? $id) !== $id) {
                continue;
            }
            $clean = $shipped ? self::shippedManifest($manifest) : self::userManifest($manifest);
            if ($clean !== null) {
                $manifests[$id] = $clean;
            }
        }

        // A skipped disable must not become an implicit enable. Leave the ordinary page cache alone.
        if ($refresh) {
            return count($manifests) === count($paths) ? $manifests : null;
        }

        return $read[$directory] = $manifests;
    }

    /** @return array<string, mixed>|null */
    private static function shippedManifest(array $manifest): ?array
    {
        $cells = $manifest['cells'] ?? null;
        $worldspace = $manifest['worldspace'] ?? null;
        if (!is_string($manifest['name'] ?? null) || !is_array($worldspace) || !is_string($worldspace['plugin'] ?? null)
            || !is_string($worldspace['editor_id'] ?? null) || !is_array($cells)) {
            return null;
        }
        foreach (['x0', 'y0', 'x1', 'y1'] as $key) {
            if (!is_int($cells[$key] ?? null) || abs($cells[$key]) > 1024) {
                return null;
            }
        }

        $grid = ['x0' => 0, 'y0' => 0];
        if (is_array($manifest['grid'] ?? null)
            && is_int($manifest['grid']['x0'] ?? null) && abs($manifest['grid']['x0']) <= 1024
            && is_int($manifest['grid']['y0'] ?? null) && abs($manifest['grid']['y0']) <= 1024) {
            $grid = ['x0' => $manifest['grid']['x0'], 'y0' => $manifest['grid']['y0']];
        }
        $levels = is_array($manifest['levels'] ?? null)
            ? array_values(array_intersect(BglMapRegistry::LEVELS, $manifest['levels']))
            : BglMapRegistry::LEVELS;
        if ($levels === []) {
            $levels = BglMapRegistry::LEVELS;
        }
        $regions = is_string($manifest['regions'] ?? null) && in_array($manifest['regions'], BglMapRegistry::REGIONS, true)
            ? $manifest['regions']
            : 'regions';

        return ['name' => mb_substr($manifest['name'], 0, 80, 'UTF-8'), 'order' => is_int($manifest['order'] ?? null) ? $manifest['order'] : 100,
            'worldspace' => ['plugin' => $worldspace['plugin'], 'editor_id' => $worldspace['editor_id'],
                'baseid' => BglMapRegistry::normalizeBaseId($worldspace['baseid'] ?? null)],
            'cells' => ['x0' => $cells['x0'], 'y0' => $cells['y0'], 'x1' => $cells['x1'], 'y1' => $cells['y1']],
            'grid' => $grid, 'levels' => $levels, 'regions' => $regions];
    }

    /** @return array<string, mixed>|null */
    private static function userManifest(array $manifest): ?array
    {
        $clean = [];
        if (isset($manifest['enabled'])) {
            if (!is_bool($manifest['enabled'])) {
                return null;
            }
            $clean['enabled'] = $manifest['enabled'];
        }
        $image = $manifest['image'] ?? null;
        if ($image !== null) {
            $file = is_array($image) ? ($image['file'] ?? null) : null;
            $corners = is_array($image) ? [self::corner($image['nw'] ?? null), self::corner($image['se'] ?? null)] : [null, null];
            if (!is_string($file) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $file) !== 1
                || !isset(self::IMAGE_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))]) || in_array(null, $corners, true)
                || $corners[0][0] >= $corners[1][0] || $corners[0][1] <= $corners[1][1]) {
                return null;
            }
            $clean['image'] = ['file' => $file, 'nw' => $corners[0], 'se' => $corners[1]];
        }

        return $clean;
    }

    /** A picture corner [x, y] in game units, or null. @return array{0: float, 1: float}|null */
    private static function corner(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
            return null;
        }
        foreach ($value as $axis) {
            if ((!is_int($axis) && !is_float($axis)) || abs((float) $axis) > self::MAX_COORDINATE) {
                return null;
            }
        }

        return [(float) $value[0], (float) $value[1]];
    }

    /** The user's picture corners of a map when its file is there, or null. */
    private static function image(string $id, array $user): ?array
    {
        return isset($user['image']) && self::imageFile($id) !== null ? ['nw' => $user['image']['nw'], 'se' => $user['image']['se']] : null;
    }

    /**
     * An NPC's marker point: its newest sample when it was seen near the player or nothing else is known, else the place of the
     * routine entry running now. Null when neither is on a map.
     *
     * @param array<int, string> $byWorldspace
     * @return array{map: string, x: float, y: float, precision: string, place: ?string}|null
     */
    private static function npcPoint(array $npc, array $byWorldspace): ?array
    {
        if ($npc['where'] === 'routine') {
            $place = $npc['routine']['place'];
            $ref = LocationVicinity::localRef(['form_id' => $place['location_form_id'] ?? null, 'origin_plugin' => $place['location_plugin'] ?? null]);
            $point = $ref === null ? null : self::catalogPoint(Location::mapPointOfRef(null, $ref[0], $ref[1]), $byWorldspace, 'place');
            return $point === null ? null : $point + ['place' => $place['name']];
        }
        if ($npc['seen'] === null) {
            return null;
        }
        $point = self::samplePoint($npc['seen'], $byWorldspace);
        $seen = $npc['seen'];

        return $point === null ? null : $point + ['place' => $seen['location']['name'] ?? $seen['cell']['name'] ?? $seen['worldspace']['name'] ?? null];
    }

    /**
     * A position sample's map point: its own coordinates outdoors (`exact`), the catalog point of its location indoors or when
     * its worldspace is on no map (`place`). Only a catalog binding establishes the worldspace's map.
     *
     * @param array<int, string> $byWorldspace
     * @return array{map: string, x: float, y: float, precision: string}|null
     */
    private static function samplePoint(array $sample, array $byWorldspace): ?array
    {
        $worldspace = $sample['interior'] ? null : ($sample['worldspace'] ?? null);
        $ref = $worldspace === null ? null : LocationVicinity::localRef(['form_id' => $worldspace['form_id'], 'origin_plugin' => $worldspace['plugin']]);
        if ($ref !== null) {
            $mapWorldspace = Location::mapOfWorldspace(null, $ref[0], $ref[1]);
            $map = $mapWorldspace === null ? null : ($byWorldspace[$mapWorldspace] ?? null);
            if ($map !== null) {
                return ['map' => $map, 'x' => (float) $sample['x'], 'y' => (float) $sample['y'], 'precision' => 'exact'];
            }
        }
        $location = $sample['location'] ?? null;
        $ref = $location === null ? null : LocationVicinity::localRef(['form_id' => $location['form_id'], 'origin_plugin' => $location['plugin']]);

        return $ref === null ? null : self::catalogPoint(Location::mapPointOfRef(null, $ref[0], $ref[1]), $byWorldspace, 'place');
    }

    /**
     * A catalog point as a marker point when its map is one of the page's maps.
     *
     * @param array{map_worldspace_id: int, x: float, y: float}|null $point
     * @param array<int, string> $byWorldspace
     * @return array{map: string, x: float, y: float, precision: string}|null
     */
    private static function catalogPoint(?array $point, array $byWorldspace, string $precision): ?array
    {
        $map = $point === null ? null : ($byWorldspace[$point['map_worldspace_id']] ?? null);

        return $map === null ? null : ['map' => $map, 'x' => $point['x'], 'y' => $point['y'], 'precision' => $precision];
    }
}

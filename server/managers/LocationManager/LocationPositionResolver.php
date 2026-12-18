<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

// LocationPositionResolver: from stored rows only, works out each location's parent link, region and position on a map
// (docs/LOCATION-CATALOG.md, 4.3). Nothing here reads the database, so the rules can be checked on their own and run again
// over the whole catalog after every batch; arrival order never matters.
//
// Map worldspaces: a worldspace that shows its parent's map shares the parent's coordinates. The client states it per
// worldspace (uses_parent_map); the store records the parent as that worldspace's map, and the chain is followed here to the
// worldspace that has a map of its own. The Commonwealth, Far Harbor and Nuka-World each have their own map, so their
// coordinates are never compared with each other.
//
// Position of a location, first match wins:
//   1. an enabled map marker in a worldspace with a map (map_marker);
//   2. else an enabled world marker (world_marker);
//   3. else the location centre, then the outside entrance, outdoors (center_marker);
//   4. else the position of the nearest ancestor that has one, up to 16 links (parent);
//   5. else none, never (0, 0).
// Region: the nearest location, itself included, tagged city or settlement; else the ancestor just below the root; else null.

final class LocationPositionResolver
{
    public const MAX_DEPTH = 16;

    // [marker type, must be outdoors, position source]
    private const OWN_POSITION_RULES = [
        ['map_marker', false, 'map_marker'],
        ['world_marker', false, 'world_marker'],
        ['location_center', true, 'center_marker'],
        ['outside_entrance', true, 'center_marker'],
    ];

    /**
     * The map worldspace of every worldspace, following direct sharing links to a worldspace that maps to itself.
     *
     * @param list<array{worldspace_id: int, parent_worldspace_id: ?int, map_worldspace_id: ?int}> $worldspaces
     * @return array<int, int> worldspace id => map worldspace id
     */
    public static function mapWorldspaces(array $worldspaces): array
    {
        $next = [];
        foreach ($worldspaces as $worldspace) {
            $id = $worldspace['worldspace_id'];
            // The store persists resolved roots. Only a non-self map signals sharing, even when a parent exists.
            $map = $worldspace['map_worldspace_id'] ?? $id;
            $next[$id] = $map !== $id ? ($worldspace['parent_worldspace_id'] ?? $id) : $id;
        }
        $maps = [];
        foreach (array_keys($next) as $id) {
            $current = $id;
            $seen = [];
            for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
                $step = $next[$current] ?? $current;
                if ($step === $current || !isset($next[$step])) break;
                $seen[$current] = true;
                if (isset($seen[$step])) {
                    $current = $id;
                    break;
                }
                $current = $step;
            }
            // A walk that exhausted the bound without reaching a root has no verified map.
            $maps[$id] = $depth === self::MAX_DEPTH && $next[$current] !== $current ? $id : $current;
        }

        return $maps;
    }

    /**
     * Computes parent, region and position for every location and returns only the rows whose stored values differ.
     *
     * @param list<array<string, mixed>> $locations rows as LocationDao::computeRows() returns them
     * @param array<int, list<array<string, mixed>>> $markers markers as LocationDao::markersByLocation() returns them
     * @param array<int, int> $maps worldspace id => map worldspace id
     * @return array<int, array{parent_location_id: ?int, region_location_id: ?int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float, position_source: string}>
     */
    public static function compute(array $locations, array $markers, array $maps): array
    {
        $byId = [];
        $byKey = [];
        foreach ($locations as $location) {
            $byId[$location['location_id']] = $location;
            $byKey[$location['plugin'].'|'.$location['baseid']] = $location['location_id'];
        }
        $parents = [];
        foreach ($byId as $id => $location) {
            $parent = null;
            if ($location['parent_plugin'] !== null && $location['parent_baseid'] !== null) {
                $parent = $byKey[$location['parent_plugin'].'|'.$location['parent_baseid']] ?? null;
            }
            $parents[$id] = $parent === $id ? null : $parent;
        }
        $own = [];
        foreach ($byId as $id => $location) $own[$id] = self::ownPosition($markers[$id] ?? [], $maps);

        $changes = [];
        foreach ($byId as $id => $location) {
            $position = $own[$id] ?? self::inherited($id, $parents, $own);
            $computed = [
                'parent_location_id' => $parents[$id],
                'region_location_id' => self::regionOf($id, $parents, $byId),
                'map_worldspace_id' => $position['map_worldspace_id'] ?? null,
                'map_x' => $position['map_x'] ?? null,
                'map_y' => $position['map_y'] ?? null,
                'position_source' => $position['position_source'] ?? 'none',
            ];
            if (!self::same($location, $computed)) $changes[$id] = $computed;
        }

        return $changes;
    }

    /** @param list<array<string, mixed>> $markers @param array<int, int> $maps @return array<string, mixed>|null */
    private static function ownPosition(array $markers, array $maps): ?array
    {
        foreach (self::OWN_POSITION_RULES as [$type, $outdoors, $source]) {
            foreach ($markers as $marker) {
                if ($marker['marker_type'] !== $type || $marker['disabled'] || $marker['x'] === null || $marker['y'] === null) continue;
                if ($outdoors && $marker['interior']) continue;
                $map = $marker['worldspace_id'] === null ? null : ($maps[$marker['worldspace_id']] ?? null);
                if ($map === null) continue;
                // (0, 0) is what an unplaced reference reports; it is never a position.
                if ((float) $marker['x'] === 0.0 && (float) $marker['y'] === 0.0) continue;
                return ['map_worldspace_id' => $map, 'map_x' => (float) $marker['x'], 'map_y' => (float) $marker['y'], 'position_source' => $source];
            }
        }

        return null;
    }

    /** @param array<int, ?int> $parents @param array<int, ?array<string, mixed>> $own @return array<string, mixed>|null */
    private static function inherited(int $id, array $parents, array $own): ?array
    {
        $current = $parents[$id] ?? null;
        for ($depth = 0; $current !== null && $depth < self::MAX_DEPTH; $depth++) {
            if ($current === $id) return null;
            if (($own[$current] ?? null) !== null) return ['position_source' => 'parent'] + $own[$current];
            $current = $parents[$current] ?? null;
        }

        return null;
    }

    /** @param array<int, ?int> $parents @param array<int, array<string, mixed>> $byId */
    private static function regionOf(int $id, array $parents, array $byId): ?int
    {
        $chain = [];
        $current = $id;
        for ($depth = 0; $current !== null && $depth <= self::MAX_DEPTH; $depth++) {
            if (in_array($current, $chain, true)) return null;
            $chain[] = $current;
            if (LocationTags::isRegion($byId[$current]['tags'])) return $current;
            $current = $parents[$current] ?? null;
        }
        // No city or settlement above: the ancestor just below the root, when the chain reached a root at all.
        if ($current !== null || count($chain) < 2) return null;

        return $chain[count($chain) - 2];
    }

    /** @param array<string, mixed> $location @param array<string, mixed> $computed */
    private static function same(array $location, array $computed): bool
    {
        foreach ($computed as $column => $value) {
            $stored = $location[$column];
            if (is_float($value) || is_float($stored)) {
                if ($value === null || $stored === null || abs((float) $value - (float) $stored) > 0.001) return false;
                continue;
            }
            if ($stored !== $value) return false;
        }

        return true;
    }
}

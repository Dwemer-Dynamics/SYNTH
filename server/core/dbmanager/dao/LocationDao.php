<?php

// Reads and writes the location catalog (core_location and core_location_marker; docs/LOCATION-CATALOG.md). This DAO stores and
// finds catalog rows. The computed fields (parent, region, position, tags) and the batch handling belong to the catalog
// protocol handler, which calls upsert() and replaceMarkers(); both are plain statements, so they run inside the caller's transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Synth\Core\Entities\Base\AbstractLocation;

/** Finds and stores catalog locations and their markers. */
final class LocationDao
{
    use UsesEntityManager;

    /** The longest ancestor walk, as the catalog design bounds it. */
    public const MAX_ANCESTRY = 16;

    /** Serialize catalog writers through recomputation, which can touch rows outside the submitted batch. */
    public function lockCatalogWriter(): void {
        $this->connection()->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-location-catalog', 0))");
    }

    /** One location by id, or null. */
    public function find(int $locationId): ?AbstractLocation
    {
        return $this->fresh()->find(AbstractLocation::class, $locationId);
    }

    /** One location by its plugin-local identity, or null. The plugin is lower-cased. */
    public function findByRef(string $plugin, int $baseid): ?AbstractLocation
    {
        return $this->fresh()->getRepository(AbstractLocation::class)->findOneBy(['plugin' => strtolower($plugin), 'baseid' => $baseid]);
    }

    /**
     * The location and its ancestors, nearest first, following parent_location_id; stops at the limit or a cycle.
     *
     * @return list<array<string, mixed>> location rows as arrays (location_id, name, parent_location_id, tags, ...)
     */
    public function ancestry(int $locationId, int $limit = self::MAX_ANCESTRY): array
    {
        $limit = max(1, min($limit, self::MAX_ANCESTRY));

        return $this->connection()->fetchAllAssociative(
            'WITH RECURSIVE chain AS (
                SELECT l.*, 1 AS depth, ARRAY[l.location_id] AS seen FROM public.core_location l WHERE l.location_id = :id
                UNION ALL
                SELECT p.*, c.depth + 1, c.seen || p.location_id
                  FROM chain c JOIN public.core_location p ON p.location_id = c.parent_location_id
                 WHERE c.depth < :limit AND NOT (p.location_id = ANY(c.seen)))
             SELECT location_id, name, plugin, baseid, parent_location_id, region_location_id, tags, depth FROM chain ORDER BY depth',
            ['id' => $locationId, 'limit' => $limit]
        );
    }

    /**
     * Inserts or updates one catalog record by plugin and base id and returns its location id. The computed columns (parent link,
     * region, map position) are not touched here.
     *
     * @param array<string, mixed> $record plugin, baseid, name required; editor_id, parent_plugin, parent_baseid, keywords, tags,
     *     last_catalog_sha256 optional
     */
    public function upsert(array $record): int
    {
        $plugin = strtolower((string) ($record['plugin'] ?? ''));
        $baseid = (int) ($record['baseid'] ?? -1);
        $name = (string) ($record['name'] ?? '');
        if ($plugin === '' || $baseid < 0 || $baseid > 0xFFFFFF || $name === '') {
            throw new InvalidArgumentException('A location needs a plugin, a 24-bit base id and a name.');
        }

        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_location (plugin, baseid, name, editor_id, parent_plugin, parent_baseid, keywords, tags, last_catalog_sha256)
             VALUES (:plugin, :baseid, :name, :editor_id, :parent_plugin, :parent_baseid, CAST(:keywords AS jsonb), COALESCE(CAST(:tags AS jsonb), CAST(:empty AS jsonb)), :sha)
             ON CONFLICT (plugin, baseid) DO UPDATE SET name = EXCLUDED.name, editor_id = EXCLUDED.editor_id,
               parent_plugin = EXCLUDED.parent_plugin, parent_baseid = EXCLUDED.parent_baseid, keywords = EXCLUDED.keywords,
               tags = COALESCE(CAST(:tags AS jsonb), core_location.tags), last_catalog_sha256 = EXCLUDED.last_catalog_sha256, updated_at = now()
             RETURNING location_id',
            ['plugin' => $plugin, 'baseid' => $baseid, 'name' => $name, 'editor_id' => $record['editor_id'] ?? null,
                'parent_plugin' => isset($record['parent_plugin']) ? strtolower((string) $record['parent_plugin']) : null,
                'parent_baseid' => $record['parent_baseid'] ?? null,
                'keywords' => json_encode(array_values((array) ($record['keywords'] ?? [])), JSON_THROW_ON_ERROR),
                'tags' => isset($record['tags']) ? json_encode(array_values((array) $record['tags']), JSON_THROW_ON_ERROR) : null,
                'empty' => '[]', 'sha' => $record['last_catalog_sha256'] ?? null]
        );
    }

    /**
     * Replaces every marker of a location with the given list: delete, then insert, as plain statements.
     *
     * @param list<array<string, mixed>> $markers marker_type, plugin, baseid required; cell_plugin, cell_baseid, interior, worldspace_id, x, y, z, disabled optional
     */
    public function replaceMarkers(int $locationId, array $markers): int
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM public.core_location_marker WHERE location_id = :id', ['id' => $locationId]);
        $count = 0;
        foreach ($markers as $marker) {
            $count += $connection->executeStatement(
                'INSERT INTO public.core_location_marker (location_id, marker_type, plugin, baseid, cell_plugin, cell_baseid, interior, worldspace_id, x, y, z, disabled)
                 VALUES (:location_id, :marker_type, :plugin, :baseid, :cell_plugin, :cell_baseid, :interior, :worldspace_id, :x, :y, :z, :disabled)
                 ON CONFLICT (location_id, marker_type, plugin, baseid) DO NOTHING',
                ['location_id' => $locationId, 'marker_type' => (string) $marker['marker_type'], 'plugin' => strtolower((string) $marker['plugin']),
                    'baseid' => (int) $marker['baseid'], 'cell_plugin' => isset($marker['cell_plugin']) ? strtolower((string) $marker['cell_plugin']) : null,
                    'cell_baseid' => $marker['cell_baseid'] ?? null, 'interior' => (bool) ($marker['interior'] ?? false),
                    'worldspace_id' => $marker['worldspace_id'] ?? null, 'x' => $marker['x'] ?? null, 'y' => $marker['y'] ?? null,
                    'z' => $marker['z'] ?? null, 'disabled' => (bool) ($marker['disabled'] ?? false)],
                ['interior' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'disabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]
            );
        }

        return $count;
    }

    /** The stored id and normalized-record hash of one game location, or null when it is new. @return array{location_id: int, sha: ?string}|null */
    public function refState(string $plugin, int $baseid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT location_id, last_catalog_sha256 FROM public.core_location WHERE plugin = :plugin AND baseid = :baseid',
            ['plugin' => strtolower($plugin), 'baseid' => $baseid]
        );

        return $row === false ? null : ['location_id' => (int) $row['location_id'],
            'sha' => $row['last_catalog_sha256'] === null ? null : trim((string) $row['last_catalog_sha256'])];
    }

    /** How many game locations the catalog holds. */
    public function countGame(): int
    {
        return (int) $this->connection()->fetchOne("SELECT count(*) FROM public.core_location WHERE kind = 'game'");
    }

    /**
     * Every location with the columns the computed fields are derived from, keywords and tags decoded.
     *
     * @return list<array<string, mixed>>
     */
    public function computeRows(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT location_id, kind, plugin, baseid, parent_plugin, parent_baseid, parent_location_id, region_location_id, keywords, tags,
                    map_worldspace_id, map_x, map_y, position_source FROM public.core_location ORDER BY location_id'
        );
        foreach ($rows as &$row) {
            $row['location_id'] = (int) $row['location_id'];
            $row['baseid'] = (int) $row['baseid'];
            $row['parent_baseid'] = $row['parent_baseid'] === null ? null : (int) $row['parent_baseid'];
            $row['parent_location_id'] = $row['parent_location_id'] === null ? null : (int) $row['parent_location_id'];
            $row['region_location_id'] = $row['region_location_id'] === null ? null : (int) $row['region_location_id'];
            $row['map_worldspace_id'] = $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'];
            $row['map_x'] = $row['map_x'] === null ? null : (float) $row['map_x'];
            $row['map_y'] = $row['map_y'] === null ? null : (float) $row['map_y'];
            $row['keywords'] = self::jsonList($row['keywords']);
            $row['tags'] = self::jsonList($row['tags']);
        }

        return $rows;
    }

    /**
     * Every marker that can place a location (has a position), grouped by location id.
     *
     * @return array<int, list<array{marker_type: string, interior: bool, worldspace_id: ?int, x: ?float, y: ?float, disabled: bool}>>
     */
    public function markersByLocation(): array
    {
        $grouped = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT location_id, marker_type, interior, worldspace_id, x, y, disabled FROM public.core_location_marker ORDER BY location_id, marker_id'
        ) as $row) {
            $grouped[(int) $row['location_id']][] = ['marker_type' => (string) $row['marker_type'], 'interior' => self::bool($row['interior']),
                'worldspace_id' => $row['worldspace_id'] === null ? null : (int) $row['worldspace_id'],
                'x' => $row['x'] === null ? null : (float) $row['x'], 'y' => $row['y'] === null ? null : (float) $row['y'],
                'disabled' => self::bool($row['disabled'])];
        }

        return $grouped;
    }

    /** Writes the computed columns of one location. */
    public function updateComputed(int $locationId, ?int $parentId, ?int $regionId, ?int $mapWorldspaceId, ?float $x, ?float $y, string $source): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_location SET parent_location_id = :parent, region_location_id = :region, map_worldspace_id = :map,
                    map_x = :x, map_y = :y, position_source = :source, updated_at = now() WHERE location_id = :id',
            ['parent' => $parentId, 'region' => $regionId, 'map' => $mapWorldspaceId, 'x' => $x, 'y' => $y, 'source' => $source, 'id' => $locationId]
        );
    }

    /**
     * One game location by plugin-local identity with the facts a prompt may use: name, tags, its region's name and tags, its map
     * position, and this playthrough's discovered flag. Null when the catalog does not know it.
     *
     * @return array<string, mixed>|null
     */
    public function placeFacts(string $plugin, int $baseid, string $playthroughId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT l.location_id, l.name, l.tags, l.map_worldspace_id, l.map_x, l.map_y, l.position_source, r.location_id AS region_id,
                    r.name AS region_name, r.tags AS region_tags, r.map_worldspace_id AS region_map_worldspace_id, s.discovered,
                    o.shown_name, o.description, coalesce(o.hidden, false) AS hidden, ro.shown_name AS region_shown_name,
                    coalesce(ro.hidden, false) AS region_hidden
               FROM public.core_location l
               LEFT JOIN public.core_location r ON r.location_id = l.region_location_id
               LEFT JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough
               LEFT JOIN public.core_location_override o ON o.location_id = l.location_id
               LEFT JOIN public.core_location_override ro ON ro.location_id = r.location_id
              WHERE l.plugin = :plugin AND l.baseid = :baseid',
            ['plugin' => strtolower($plugin), 'baseid' => $baseid, 'playthrough' => $playthroughId]
        );
        if ($row === false) {
            return null;
        }

        return ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'], 'tags' => self::jsonList($row['tags']),
            'map_worldspace_id' => $row['map_worldspace_id'] === null ? null : (int) $row['map_worldspace_id'],
            'map_x' => $row['map_x'] === null ? null : (float) $row['map_x'], 'map_y' => $row['map_y'] === null ? null : (float) $row['map_y'],
            'region_id' => $row['region_id'] === null ? null : (int) $row['region_id'],
            'region_name' => $row['region_name'] === null ? null : (string) $row['region_name'],
            'region_tags' => $row['region_tags'] === null ? [] : self::jsonList($row['region_tags']),
            'region_map_worldspace_id' => $row['region_map_worldspace_id'] === null ? null : (int) $row['region_map_worldspace_id'],
            'position_source' => (string) $row['position_source'],
            'discovered' => $row['discovered'] === null ? null : self::bool($row['discovered']),
            // The player's override (core_location_override) of the place and of its region; the game's own name stays in name.
            'shown_name' => $row['shown_name'] === null ? null : (string) $row['shown_name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'hidden' => self::bool($row['hidden']),
            'region_shown_name' => $row['region_shown_name'] === null ? null : (string) $row['region_shown_name'],
            'region_hidden' => self::bool($row['region_hidden'])];
    }

    /**
     * The nearest locations this playthrough has discovered on one map, nearest first, never from another map. Locations whose
     * position only comes from a parent are left out (they would repeat the parent's point), and so are locations the player
     * hid; a shown name the player set replaces the game's name.
     *
     * @param list<int> $exclude location ids to leave out (the current place and its ancestors)
     * @return list<array{location_id: int, name: string, tags: list<string>, distance: float}>
     */
    public function nearestDiscovered(int $mapWorldspaceId, float $x, float $y, string $playthroughId, array $exclude, int $limit): array
    {
        $limit = max(1, min($limit, 8));
        $exclude = array_values(array_map('intval', $exclude));
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT l.location_id, coalesce(o.shown_name, l.name) AS name, l.tags, sqrt(power(l.map_x - :x, 2) + power(l.map_y - :y, 2)) AS distance
               FROM public.core_location l
               JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough AND s.discovered
               LEFT JOIN public.core_location_override o ON o.location_id = l.location_id
              WHERE l.map_worldspace_id = :map AND l.map_x IS NOT NULL AND l.position_source <> 'parent' AND NOT coalesce(o.hidden, false)
                AND NOT (l.location_id = ANY(CAST(:exclude AS bigint[])))
              ORDER BY distance, l.location_id LIMIT ".$limit,
            ['x' => $x, 'y' => $y, 'playthrough' => $playthroughId, 'map' => $mapWorldspaceId, 'exclude' => '{'.implode(',', $exclude).'}']
        );

        return array_map(static fn(array $row): array => ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'],
            'tags' => self::jsonList($row['tags']), 'distance' => (float) $row['distance']], $rows);
    }

    /**
     * Go_To_Place's catalog choices (NpcTaskManager, NPC_GO_TO_DISCOVERED): the nearest game locations this playthrough has
     * discovered on one map, one per name (case-insensitive, the nearest wins), nearest first, with the plugin and local id the
     * game resolves. Same map and discovery rules as nearestDiscovered(); only places of the loaded plugins.
     *
     * @param list<int> $exclude location ids to leave out (the current place)
     * @param list<string> $plugins the loaded plugin file names
     * @return list<array{location_id: int, name: string, plugin: string, baseid: int, distance: float}>
     */
    public function discoveredDestinations(int $mapWorldspaceId, float $x, float $y, string $playthroughId, array $exclude, array $plugins,
        int $limit): array
    {
        $limit = max(1, min($limit, 25));
        $exclude = array_values(array_map('intval', $exclude));
        $plugins = array_values(array_map(static fn ($plugin): string => strtolower((string) $plugin), $plugins));
        if ($plugins === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT location_id, name, plugin, baseid, distance FROM (
                SELECT DISTINCT ON (lower(l.name)) l.location_id, l.name, l.plugin, l.baseid,
                       sqrt(power(l.map_x - :x, 2) + power(l.map_y - :y, 2)) AS distance
                  FROM public.core_location l
                  JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough AND s.discovered
                 WHERE l.kind = 'game' AND l.map_worldspace_id = :map AND l.map_x IS NOT NULL AND l.position_source <> 'parent'
                   AND btrim(l.name) <> '' AND l.plugin IN (:plugins) AND NOT (l.location_id = ANY(CAST(:exclude AS bigint[])))
                 ORDER BY lower(l.name), distance, l.location_id) d
              ORDER BY distance, location_id LIMIT ".$limit,
            ['x' => $x, 'y' => $y, 'playthrough' => $playthroughId, 'map' => $mapWorldspaceId, 'exclude' => '{'.implode(',', $exclude).'}',
                'plugins' => $plugins],
            ['plugins' => ArrayParameterType::STRING]
        );

        return array_map(static fn(array $row): array => ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'],
            'plugin' => (string) $row['plugin'], 'baseid' => (int) $row['baseid'], 'distance' => (float) $row['distance']], $rows);
    }

    /**
     * The game location with exactly this name (case-insensitive) that the playthrough has discovered, among the loaded plugins;
     * null when there is none or several share the name.
     *
     * @param list<string> $plugins the loaded plugin file names
     * @return array{plugin: string, baseid: int}|null
     */
    public function discoveredByName(string $playthroughId, string $name, array $plugins): ?array
    {
        $rows = $plugins === [] ? [] : $this->connection()->fetchAllAssociative(
            "SELECT l.plugin, l.baseid
               FROM public.core_location l
               JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough AND s.discovered
              WHERE l.kind = 'game' AND l.map_x IS NOT NULL AND l.position_source <> 'parent' AND l.plugin IN (:plugins)
                AND lower(btrim(l.name)) = lower(btrim(:name)) LIMIT 2",
            ['playthrough' => $playthroughId, 'name' => $name, 'plugins' => array_map('strtolower', $plugins)],
            ['plugins' => ArrayParameterType::STRING]
        );

        return count($rows) === 1 ? ['plugin' => (string) $rows[0]['plugin'], 'baseid' => (int) $rows[0]['baseid']] : null;
    }

    /**
     * One page of the catalog for the Locations page, by name, with the matching total. Filters (all optional): `q` (part of the
     * name or editor ID), `worldspace` (map worldspace id), `region` (region location id), `tag` (one derived tag) and `state`
     * (`cleared`, `not_cleared`, `discovered`, `undiscovered`, judged for `playthrough`). Each item carries that playthrough's
     * cleared and discovered flags, null when it recorded none.
     *
     * @param array{q?: string, worldspace?: int, region?: int, tag?: string, state?: string, playthrough?: ?string} $filters
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function browse(array $filters, int $limit, int $offset): array
    {
        $where = ["l.kind = 'game'"];
        $parameters = ['playthrough' => (string) ($filters['playthrough'] ?? '')];
        if (($filters['q'] ?? '') !== '') {
            $where[] = "(l.name ILIKE :q ESCAPE '\\' OR l.editor_id ILIKE :q ESCAPE '\\')";
            $parameters['q'] = '%' . addcslashes((string) $filters['q'], '\\%_') . '%';
        }
        if (isset($filters['worldspace'])) {
            $where[] = 'l.map_worldspace_id = :worldspace';
            $parameters['worldspace'] = (int) $filters['worldspace'];
        }
        if (isset($filters['region'])) {
            $where[] = 'l.region_location_id = :region';
            $parameters['region'] = (int) $filters['region'];
        }
        if (($filters['tag'] ?? '') !== '') {
            // Containment, not the jsonb `?` operator, which DBAL would read as a placeholder.
            $where[] = 'l.tags @> jsonb_build_array(CAST(:tag AS text))';
            $parameters['tag'] = (string) $filters['tag'];
        }
        $where[] = match ($filters['state'] ?? '') {
            'cleared' => 's.cleared IS TRUE',
            'not_cleared' => 's.cleared IS NOT TRUE',
            'discovered' => 's.discovered IS TRUE',
            'undiscovered' => 's.discovered IS NOT TRUE',
            default => 'TRUE',
        };
        $from = 'FROM public.core_location l
                 LEFT JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough';
        $filter = ' WHERE ' . implode(' AND ', $where);
        $connection = $this->connection();
        $rows = $connection->fetchAllAssociative(
            'SELECT l.location_id, l.name, l.editor_id, l.plugin, l.baseid, l.tags, l.position_source, s.cleared, s.discovered,
                    r.name AS region_name, w.name AS worldspace_name, w.editor_id AS worldspace_editor_id
             ' . $from . '
             LEFT JOIN public.core_location r ON r.location_id = l.region_location_id
             LEFT JOIN public.core_worldspace w ON w.worldspace_id = l.map_worldspace_id' . $filter . '
             ORDER BY lower(l.name), l.location_id LIMIT ' . max(1, min($limit, 200)) . ' OFFSET ' . max(0, $offset),
            $parameters
        );

        return ['total' => (int) $connection->fetchOne('SELECT count(*) ' . $from . $filter, $parameters),
            'items' => array_map(static fn(array $row): array => ['location_id' => (string) $row['location_id'], 'name' => (string) $row['name'],
                'editor_id' => $row['editor_id'], 'plugin' => (string) $row['plugin'], 'baseid' => (int) $row['baseid'],
                'tags' => self::jsonList($row['tags']), 'position_source' => (string) $row['position_source'],
                'region' => $row['region_name'], 'worldspace' => $row['worldspace_name'] ?? $row['worldspace_editor_id'],
                'cleared' => $row['cleared'] === null ? null : self::bool($row['cleared']),
                'discovered' => $row['discovered'] === null ? null : self::bool($row['discovered'])], $rows)];
    }

    /**
     * The choices of the Locations page's filters, each with its location count: the map worldspaces, the regions (cities and
     * settlements other locations belong to), the derived tags, and the playthroughs that recorded a cleared or discovered state,
     * most recently updated first. Each list is bounded.
     *
     * @return array{worldspaces: list<array<string, mixed>>, regions: list<array<string, mixed>>, tags: list<array<string, mixed>>, playthroughs: list<array<string, mixed>>}
     */
    public function browseChoices(): array
    {
        $connection = $this->connection();
        $worldspaces = $connection->fetchAllAssociative(
            "SELECT w.worldspace_id, w.name, w.editor_id, w.plugin, count(*) AS locations
               FROM public.core_location l JOIN public.core_worldspace w ON w.worldspace_id = l.map_worldspace_id
              WHERE l.kind = 'game' GROUP BY w.worldspace_id ORDER BY count(*) DESC, w.worldspace_id LIMIT 100"
        );
        $regions = $connection->fetchAllAssociative(
            "SELECT r.location_id, r.name, count(*) AS locations
               FROM public.core_location l JOIN public.core_location r ON r.location_id = l.region_location_id
              WHERE l.kind = 'game' GROUP BY r.location_id ORDER BY lower(r.name), r.location_id LIMIT 500"
        );
        $tags = $connection->fetchAllAssociative(
            "SELECT tag, count(*) AS locations FROM public.core_location l, jsonb_array_elements_text(l.tags) AS tag
              WHERE l.kind = 'game' GROUP BY tag ORDER BY tag LIMIT 50"
        );
        $playthroughs = $connection->fetchAllAssociative(
            'SELECT playthrough_id, max(updated_at) AS updated_at, count(*) FILTER (WHERE cleared) AS cleared,
                    count(*) FILTER (WHERE discovered) AS discovered
               FROM public.core_location_state GROUP BY playthrough_id ORDER BY max(updated_at) DESC, playthrough_id LIMIT 50'
        );

        return [
            'worldspaces' => array_map(static fn(array $row): array => ['worldspace_id' => (int) $row['worldspace_id'],
                'name' => $row['name'] ?? $row['editor_id'] ?? $row['plugin'], 'editor_id' => $row['editor_id'],
                'locations' => (int) $row['locations']], $worldspaces),
            'regions' => array_map(static fn(array $row): array => ['location_id' => (string) $row['location_id'], 'name' => (string) $row['name'],
                'locations' => (int) $row['locations']], $regions),
            'tags' => array_map(static fn(array $row): array => ['tag' => (string) $row['tag'], 'locations' => (int) $row['locations']], $tags),
            'playthroughs' => array_map(static fn(array $row): array => ['playthrough_id' => (string) $row['playthrough_id'],
                'updated_at' => (string) $row['updated_at'], 'cleared' => (int) $row['cleared'], 'discovered' => (int) $row['discovered']], $playthroughs),
        ];
    }

    /**
     * One game location with everything the Locations page shows about it: its own columns, parent, region and map worldspace
     * names, markers, up to 50 children, and the given playthrough's state. Null when the catalog does not hold it.
     *
     * @return array<string, mixed>|null
     */
    public function place(int $locationId, ?string $playthroughId): ?array
    {
        $connection = $this->connection();
        $row = $connection->fetchAssociative(
            "SELECT l.location_id, l.name, l.editor_id, l.plugin, l.baseid, l.parent_plugin, l.parent_baseid, l.keywords, l.tags,
                    l.map_x, l.map_y, l.position_source, l.created_at, l.updated_at,
                    p.location_id AS parent_id, p.name AS parent_name, r.location_id AS region_id, r.name AS region_name,
                    w.worldspace_id, w.name AS worldspace_name, w.editor_id AS worldspace_editor_id,
                    s.cleared, s.discovered, s.updated_at AS state_updated_at
               FROM public.core_location l
               LEFT JOIN public.core_location p ON p.location_id = l.parent_location_id
               LEFT JOIN public.core_location r ON r.location_id = l.region_location_id
               LEFT JOIN public.core_worldspace w ON w.worldspace_id = l.map_worldspace_id
               LEFT JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough
              WHERE l.location_id = :id AND l.kind = 'game'",
            ['id' => $locationId, 'playthrough' => (string) $playthroughId]
        );
        if ($row === false) {
            return null;
        }
        $markers = $connection->fetchAllAssociative(
            'SELECT m.marker_type, m.plugin, m.baseid, m.cell_plugin, m.cell_baseid, m.interior, m.x, m.y, m.z, m.disabled,
                    w.name AS worldspace_name, w.editor_id AS worldspace_editor_id
               FROM public.core_location_marker m LEFT JOIN public.core_worldspace w ON w.worldspace_id = m.worldspace_id
              WHERE m.location_id = :id ORDER BY m.marker_id',
            ['id' => $locationId]
        );
        $children = $connection->fetchAllAssociative(
            'SELECT location_id, name FROM public.core_location WHERE parent_location_id = :id ORDER BY lower(name), location_id LIMIT 50',
            ['id' => $locationId]
        );
        $float = static fn(mixed $value): ?float => $value === null ? null : (float) $value;

        return [
            'location_id' => (string) $row['location_id'], 'name' => (string) $row['name'], 'editor_id' => $row['editor_id'],
            'plugin' => (string) $row['plugin'], 'baseid' => (int) $row['baseid'],
            'parent' => $row['parent_id'] === null ? null : ['location_id' => (string) $row['parent_id'], 'name' => (string) $row['parent_name']],
            'parent_ref' => $row['parent_plugin'] === null ? null : ['plugin' => (string) $row['parent_plugin'], 'baseid' => (int) $row['parent_baseid']],
            'region' => $row['region_id'] === null ? null : ['location_id' => (string) $row['region_id'], 'name' => (string) $row['region_name']],
            'keywords' => self::jsonList($row['keywords']), 'tags' => self::jsonList($row['tags']),
            'worldspace' => $row['worldspace_id'] === null ? null : ['worldspace_id' => (int) $row['worldspace_id'],
                'name' => $row['worldspace_name'] ?? $row['worldspace_editor_id']],
            'map_x' => $float($row['map_x']), 'map_y' => $float($row['map_y']), 'position_source' => (string) $row['position_source'],
            'created_at' => (string) $row['created_at'], 'updated_at' => (string) $row['updated_at'],
            'state' => ['cleared' => $row['cleared'] === null ? null : self::bool($row['cleared']),
                'discovered' => $row['discovered'] === null ? null : self::bool($row['discovered']),
                'updated_at' => $row['state_updated_at']],
            'markers' => array_map(static fn(array $marker): array => ['marker_type' => (string) $marker['marker_type'],
                'plugin' => (string) $marker['plugin'], 'baseid' => (int) $marker['baseid'],
                'cell' => $marker['cell_plugin'] === null ? null : ['plugin' => (string) $marker['cell_plugin'], 'baseid' => (int) $marker['cell_baseid']],
                'interior' => self::bool($marker['interior']), 'disabled' => self::bool($marker['disabled']),
                'worldspace' => $marker['worldspace_name'] ?? $marker['worldspace_editor_id'],
                'x' => $float($marker['x']), 'y' => $float($marker['y']), 'z' => $float($marker['z'])], $markers),
            'children' => array_map(static fn(array $child): array => ['location_id' => (string) $child['location_id'],
                'name' => (string) $child['name']], $children),
        ];
    }

    /**
     * Two mapped worlds for the same manifest key suffice to reject an ambiguous binding.
     *
     * @return list<array{worldspace_id: int, plugin: string, editor_id: ?string, name: ?string, places: int, min_x: float,
     *     min_y: float, max_x: float, max_y: float}>
     */
    public function mapWorldspaces(string $plugin, string $editorId): array
    {
        return array_map(static fn(array $row): array => ['worldspace_id' => (int) $row['worldspace_id'], 'plugin' => (string) $row['plugin'],
            'editor_id' => $row['editor_id'] === null ? null : (string) $row['editor_id'], 'name' => $row['name'] === null ? null : (string) $row['name'],
            'places' => (int) $row['places'], 'min_x' => (float) $row['min_x'], 'min_y' => (float) $row['min_y'],
            'max_x' => (float) $row['max_x'], 'max_y' => (float) $row['max_y']],
            $this->connection()->fetchAllAssociative(
                "SELECT w.worldspace_id, w.plugin, w.editor_id, w.name, count(*) AS places, min(l.map_x) AS min_x, min(l.map_y) AS min_y,
                        max(l.map_x) AS max_x, max(l.map_y) AS max_y
                   FROM public.core_location l JOIN public.core_worldspace w ON w.worldspace_id = l.map_worldspace_id
                  WHERE l.kind = 'game' AND l.map_x IS NOT NULL
                    AND w.plugin = :plugin AND lower(w.editor_id COLLATE \"C\") = :editor_id
                  GROUP BY w.worldspace_id LIMIT 2",
                ['plugin' => $plugin, 'editor_id' => strtolower($editorId)]
            ));
    }

    /**
     * Filter before limiting. An observed place, or one the save reports discovered, includes its descendants, even when they
     * share its point.
     *
     * @param list<array{plugin: string, baseid: int}>|null $visits null leaves visits unrestricted.
     *
     * @param list<int> $mapIds
     * @return list<array{location_id: int, plugin: string, baseid: int, name: string, tags: list<string>, map_worldspace_id: int, x: float, y: float,
     *     discovered: bool, parent_id: ?int, own_point: bool}> own_point is false when the point is the parent's.
     */
    public function mapPlaces(array $mapIds, string $playthroughId, int $limit, ?array $visits = null, bool $revealAll = false): array
    {
        if ($mapIds === []) {
            return [];
        }

        $params = ['playthrough' => $playthroughId, 'maps' => array_values(array_map('intval', $mapIds)), 'limit' => max(1, $limit)];
        // Legacy callers omit both arguments and keep the original direct points only.
        $filter = $revealAll ? '' : "AND l.position_source <> 'parent'";
        if ($visits !== null) {
            $params['visits'] = json_encode($visits, JSON_THROW_ON_ERROR);
            $params['depth'] = self::MAX_ANCESTRY;
            $filter = "AND l.location_id IN (
                WITH RECURSIVE visible(id, depth) AS (
                    SELECT seed.location_id, 1 FROM (
                        SELECT root.location_id FROM public.core_location root
                          JOIN jsonb_to_recordset(CAST(:visits AS jsonb)) AS v(plugin text, baseid integer)
                            ON root.plugin = v.plugin AND root.baseid = v.baseid
                         WHERE root.kind = 'game'
                        UNION
                        SELECT root.location_id FROM public.core_location root
                          JOIN public.core_location_state d ON d.location_id = root.location_id
                               AND d.playthrough_id = :playthrough AND d.discovered
                         WHERE root.kind = 'game'
                    ) seed
                    UNION
                    SELECT child.location_id, v.depth + 1 FROM visible v
                      JOIN public.core_location child ON child.parent_location_id = v.id
                     WHERE child.kind = 'game' AND v.depth < :depth
                ) SELECT id FROM visible
            )";
        }

        return array_map(static fn(array $row): array => ['location_id' => (int) $row['location_id'], 'name' => (string) $row['name'],
            'plugin' => (string) $row['plugin'], 'baseid' => (int) $row['baseid'],
            'tags' => self::jsonList($row['tags']), 'map_worldspace_id' => (int) $row['map_worldspace_id'],
            'x' => (float) $row['map_x'], 'y' => (float) $row['map_y'], 'discovered' => self::bool($row['discovered']),
            'parent_id' => $row['parent_location_id'] === null ? null : (int) $row['parent_location_id'],
            'region_id' => $row['region_location_id'] === null ? null : (int) $row['region_location_id'],
            'own_point' => $row['position_source'] !== 'parent'],
            $this->connection()->fetchAllAssociative(
                "SELECT l.location_id, l.plugin, l.baseid, l.name, l.tags, l.map_worldspace_id, l.map_x, l.map_y, COALESCE(s.discovered, false) AS discovered,
                        l.parent_location_id, l.region_location_id, l.position_source
                   FROM public.core_location l
                   LEFT JOIN public.core_location_state s ON s.location_id = l.location_id AND s.playthrough_id = :playthrough
                  WHERE l.kind = 'game' AND l.map_worldspace_id IN (:maps)
                    AND l.map_x IS NOT NULL AND l.map_y IS NOT NULL $filter
                  ORDER BY (l.position_source = 'parent'), l.location_id LIMIT :limit",
                $params,
                ['maps' => ArrayParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
            ));
    }

    /**
     * The map point of one location by plugin-local identity (its own or its parent's), or null when the catalog does not
     * know it or cannot place it.
     *
     * @return array{map_worldspace_id: int, x: float, y: float, name: string}|null
     */
    public function mapPointOfRef(string $plugin, int $baseid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, map_worldspace_id, map_x, map_y FROM public.core_location
              WHERE plugin = :plugin AND baseid = :baseid AND map_worldspace_id IS NOT NULL AND map_x IS NOT NULL',
            ['plugin' => strtolower($plugin), 'baseid' => $baseid]
        );

        return $row === false ? null : ['map_worldspace_id' => (int) $row['map_worldspace_id'], 'x' => (float) $row['map_x'],
            'y' => (float) $row['map_y'], 'name' => (string) $row['name']];
    }

    /**
     * The map point of each name that names a placed location (case-insensitive), keyed by the lower-cased name. A name shared
     * by several locations takes one with its own point first, then the lowest id.
     *
     * @param list<string> $names
     * @return array<string, array{map_worldspace_id: int, x: float, y: float, name: string}>
     */
    public function mapPointsByName(array $names): array
    {
        $names = array_values(array_unique(array_map(static fn(string $name): string => mb_strtolower($name, 'UTF-8'), $names)));
        if ($names === []) {
            return [];
        }
        $points = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT DISTINCT ON (lower(name)) lower(name) AS key, name, map_worldspace_id, map_x, map_y FROM public.core_location
              WHERE kind = 'game' AND lower(name) IN (:names) AND map_worldspace_id IS NOT NULL AND map_x IS NOT NULL
              ORDER BY lower(name), position_source = 'parent', location_id",
            ['names' => $names], ['names' => ArrayParameterType::STRING]
        ) as $row) {
            $points[(string) $row['key']] = ['map_worldspace_id' => (int) $row['map_worldspace_id'], 'x' => (float) $row['map_x'],
                'y' => (float) $row['map_y'], 'name' => (string) $row['name']];
        }

        return $points;
    }

    /**
     * All placed non-hidden catalog locations for map extent & worldspace auto-discovery.
     *
     * @return list<array{location_id: int, map_worldspace_id: int, map_x: float, map_y: float, hidden: bool}>
     */
    public function allPlacedLocations(): array
    {
        return array_map(static fn (array $row): array => [
            'location_id' => (int) $row['location_id'],
            'map_worldspace_id' => (int) $row['map_worldspace_id'],
            'map_x' => (float) $row['map_x'],
            'map_y' => (float) $row['map_y'],
            'hidden' => self::bool($row['hidden']),
        ], $this->connection()->fetchAllAssociative(
            "SELECT l.location_id, l.map_worldspace_id, l.map_x, l.map_y, COALESCE(o.hidden, false) AS hidden
               FROM public.core_location l
               LEFT JOIN public.core_location_override o ON o.location_id = l.location_id
              WHERE l.kind = 'game' AND l.map_worldspace_id IS NOT NULL AND l.map_x IS NOT NULL AND l.map_y IS NOT NULL"
        ));
    }

    /** Decodes a jsonb list column into a list of strings. @return list<string> */
    private static function jsonList(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /** A PostgreSQL boolean as the driver returns it. */
    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }
}

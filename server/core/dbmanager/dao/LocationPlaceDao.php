<?php

// Reads and writes the outdoor places the player named (managers/LocationManager/LocationPlaces): core_location_place, whose
// rows belong to one playthrough and are never seen or changed from another, and core_location_place_shared, whose rows every
// playthrough sees. An id names one place across both tables.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Lists, stores, changes and removes the named places a playthrough sees, and finds those near a point. */
final class LocationPlaceDao
{
    use UsesEntityManager;

    /** The most places one playthrough may hold. */
    public const MAX_PER_PLAYTHROUGH = 64;
    /** The most places shared by every playthrough. */
    public const MAX_SHARED = 64;

    private const OWN = 'public.core_location_place';
    private const SHARED = 'public.core_location_place_shared';

    // Exact updated_at text, so a PATCH can name the version it read.
    private const COLUMNS = "p.place_id, p.name, p.description, p.tags, p.map_worldspace_id, p.map_x, p.map_y, p.radius,
        w.name AS worldspace_name,
        to_char(p.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS created_at,
        to_char(p.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS updated_at";

    /** Every place a playthrough sees, its own and the shared ones, by name; only the shared ones for null. @return list<array<string, mixed>> */
    public function all(?string $playthroughId): array
    {
        return array_map(self::row(...), $this->connection()->fetchAllAssociative(
            'SELECT * FROM (' . self::select(self::OWN) . ' WHERE p.playthrough_id = ? UNION ALL ' . self::select(self::SHARED) . ') places
              ORDER BY lower(name), shared, place_id',
            [$playthroughId]
        ));
    }

    /**
     * Stores a new place, of the playthrough or $shared, and returns it. Or 'limit' (the playthrough holds the most places),
     * 'shared_limit', or 'name_taken' when the playthrough already sees a place of that name (any case). One transaction,
     * serialized per playthrough and over the shared places.
     *
     * @param list<string> $tags The place's types, already checked (LocationPlaces::tags()).
     * @return array<string, mixed>|string
     */
    public function create(string $playthroughId, string $name, ?string $description, float $radius, int $mapWorldspaceId, float $x, float $y,
        array $tags = [], bool $shared = false): array|string
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $name, $description, $radius, $mapWorldspaceId, $x, $y, $tags, $shared): array|string {
                $this->lock($playthroughId);
                $connection = $this->connection();
                if ($shared ? $this->sharedFull() : (int) $connection->fetchOne(
                    'SELECT count(*) FROM public.core_location_place WHERE playthrough_id = ?', [$playthroughId]) >= self::MAX_PER_PLAYTHROUGH) {
                    return $shared ? 'shared_limit' : 'limit';
                }
                if ($this->nameTaken($playthroughId, $name, null)) {
                    return 'name_taken';
                }
                $values = [$name, $description, $mapWorldspaceId, $x, $y, $radius, json_encode(array_values($tags), JSON_THROW_ON_ERROR)];
                $id = (int) ($shared ? $connection->fetchOne(
                    "INSERT INTO public.core_location_place_shared (place_id, name, description, map_worldspace_id, map_x, map_y, radius, tags)
                     VALUES (nextval(pg_get_serial_sequence('public.core_location_place', 'place_id')), ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
                     RETURNING place_id",
                    $values
                ) : $connection->fetchOne(
                    'INSERT INTO public.core_location_place (playthrough_id, name, description, map_worldspace_id, map_x, map_y, radius, tags)
                     VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb)) RETURNING place_id',
                    [$playthroughId, ...$values]
                ));

                return $this->one($playthroughId, $id) ?? throw new \RuntimeException('The new place could not be read back.');
            }
        );
    }

    /**
     * Changes the name, radius, description or types of one place the playthrough sees, when it is still at the version the
     * caller read. $share moves a place of the playthrough to the shared ones under a new id, so a loaded
     * bookmark that still holds the old row cannot clash with it. With a null $expectedUpdatedAt (the game) any version
     * changes, but only a place of the playthrough. Returns the changed place, or 'not_found', 'stale', 'name_taken' or
     * 'shared_limit'.
     *
     * @param array{name?: string, radius?: float, description?: ?string, tags?: list<string>} $changes
     * @return array<string, mixed>|string
     */
    public function update(string $playthroughId, int $placeId, array $changes, ?string $expectedUpdatedAt, bool $share = false): array|string
    {
        $shared = $expectedUpdatedAt !== null && $this->isShared($placeId);
        $write = function () use ($playthroughId, $placeId, $changes, $expectedUpdatedAt, $share, $shared): array|string {
            $this->lock($playthroughId);
            $connection = $this->connection();
            $table = $shared ? self::SHARED : self::OWN;
            $where = $shared ? 'place_id = ?' : 'place_id = ? AND playthrough_id = ?';
            $key = $shared ? [$placeId] : [$placeId, $playthroughId];
            $current = $connection->fetchAssociative(
                "SELECT name, (CAST(? AS timestamptz) IS NULL OR updated_at = CAST(? AS timestamptz)) AS same FROM $table WHERE $where FOR UPDATE",
                [$expectedUpdatedAt, $expectedUpdatedAt, ...$key]
            );
            if ($current === false) {
                return 'not_found';
            }
            if (!self::bool($current['same'])) {
                return 'stale';
            }
            $move = $share && !$shared;
            $name = $changes['name'] ?? (string) $current['name'];
            if (($move || mb_strtolower($name) !== mb_strtolower((string) $current['name'])) && $this->nameTaken($playthroughId, $name, $placeId)) {
                return 'name_taken';
            }
            if ($move && $this->sharedFull()) {
                return 'shared_limit';
            }
            $sets = [];
            $parameters = [];
            foreach (['name', 'radius', 'description'] as $column) {
                if (array_key_exists($column, $changes)) {
                    $sets[] = $column . ' = ?';
                    $parameters[] = $changes[$column];
                }
            }
            if (array_key_exists('tags', $changes)) {
                $sets[] = 'tags = CAST(? AS jsonb)';
                $parameters[] = json_encode(array_values($changes['tags']), JSON_THROW_ON_ERROR);
            }
            // clock_timestamp(): two changes in one transaction still get distinct versions.
            $connection->executeStatement(
                "UPDATE $table SET " . implode(', ', [...$sets, 'updated_at = clock_timestamp()']) . " WHERE $where",
                [...$parameters, ...$key]
            );
            if ($move) {
                $columns = 'name, description, tags, map_worldspace_id, map_x, map_y, radius, created_at, updated_at';
                $placeId = (int) $connection->fetchOne(
                    "WITH moved AS (DELETE FROM public.core_location_place WHERE $where RETURNING $columns)
                     INSERT INTO public.core_location_place_shared (place_id, $columns)
                     SELECT nextval(pg_get_serial_sequence('public.core_location_place', 'place_id')), $columns FROM moved RETURNING place_id",
                    $key
                );
            }

            return $this->one($playthroughId, $placeId) ?? 'not_found';
        };

        return $shared ? $this->inTransaction($write) : TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, $write);
    }

    /** Removes one place the playthrough sees, or only one of its own ($ownOnly, the game); true when a row was removed. */
    public function delete(string $playthroughId, int $placeId, bool $ownOnly = false): bool
    {
        if (!$ownOnly && $this->connection()->executeStatement('DELETE FROM public.core_location_place_shared WHERE place_id = ?', [$placeId]) === 1) {
            return true;
        }

        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_location_place WHERE playthrough_id = ? AND place_id = ?',
                [$playthroughId, $placeId]
            ) === 1
        );
    }

    /**
     * The places a playthrough sees on one map whose centre lies within $maxDistance of the point, nearest first. At the same
     * distance the playthrough's own place comes first, and its own place hides a shared one of the same name.
     *
     * @return list<array{place_id: int, shared: bool, name: string, description: ?string, tags: list<string>, radius: float, distance: float}>
     */
    public function near(string $playthroughId, int $mapWorldspaceId, float $x, float $y, float $maxDistance): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT place_id, shared, name, description, tags, radius, distance FROM (
                SELECT *, sqrt(power(map_x - :x, 2) + power(map_y - :y, 2)) AS distance FROM (
                    SELECT place_id, false AS shared, name, description, tags, radius, map_worldspace_id, map_x, map_y
                      FROM public.core_location_place WHERE playthrough_id = :playthrough
                    UNION ALL
                    SELECT place_id, true, name, description, tags, radius, map_worldspace_id, map_x, map_y
                      FROM public.core_location_place_shared s
                     WHERE NOT EXISTS (SELECT 1 FROM public.core_location_place o
                                        WHERE o.playthrough_id = :playthrough AND lower(o.name) = lower(s.name))
                ) seen WHERE map_worldspace_id = :map
             ) placed WHERE distance <= :max
             ORDER BY distance, shared, place_id',
            ['x' => $x, 'y' => $y, 'playthrough' => $playthroughId, 'map' => $mapWorldspaceId, 'max' => $maxDistance]
        );

        return array_map(static fn (array $row): array => ['place_id' => (int) $row['place_id'], 'shared' => self::bool($row['shared']),
            'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'], 'tags' => self::tags($row['tags']),
            'radius' => (float) $row['radius'], 'distance' => (float) $row['distance']], $rows);
    }

    /** One place the playthrough sees, or null. @return array<string, mixed>|null */
    private function one(string $playthroughId, int $placeId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            self::select(self::OWN) . ' WHERE p.playthrough_id = ? AND p.place_id = ? UNION ALL ' . self::select(self::SHARED) . ' WHERE p.place_id = ?',
            [$playthroughId, $placeId, $placeId]
        );

        return $row === false ? null : self::row($row);
    }

    private function nameTaken(string $playthroughId, string $name, ?int $exceptId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_location_place WHERE playthrough_id = ? AND lower(name) = lower(?) AND place_id <> ?
             UNION ALL SELECT 1 FROM public.core_location_place_shared WHERE lower(name) = lower(?) AND place_id <> ?',
            [$playthroughId, $name, $exceptId ?? 0, $name, $exceptId ?? 0]
        ) !== false;
    }

    private function isShared(int $placeId): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM public.core_location_place_shared WHERE place_id = ?', [$placeId]) !== false;
    }

    private function sharedFull(): bool
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM public.core_location_place_shared') >= self::MAX_SHARED;
    }

    // Serializes the count, name check and write of one playthrough and of the shared places until the transaction ends. The
    // shared lock is always taken last.
    private function lock(string $playthroughId): void
    {
        foreach ([$playthroughId, ''] as $scope) {
            $this->connection()->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-location-place:' || ?, 0))", [$scope]);
        }
    }

    // The SELECT of one of the two tables, up to its WHERE.
    private static function select(string $table): string
    {
        return 'SELECT ' . self::COLUMNS . ', ' . ($table === self::SHARED ? 'true' : 'false') . " AS shared FROM $table p
            LEFT JOIN public.core_worldspace w ON w.worldspace_id = p.map_worldspace_id";
    }

    private static function bool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
    }

    /** The stored types of a place: the strings of its tags column. @return list<string> */
    private static function tags(mixed $raw): array
    {
        $tags = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
    }

    /** @return array<string, mixed> */
    private static function row(array $row): array
    {
        return ['place_id' => (int) $row['place_id'], 'shared' => self::bool($row['shared']), 'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'tags' => self::tags($row['tags']),
            'map_worldspace_id' => (int) $row['map_worldspace_id'],
            'worldspace' => $row['worldspace_name'] === null ? null : (string) $row['worldspace_name'],
            'x' => (float) $row['map_x'], 'y' => (float) $row['map_y'], 'radius' => (float) $row['radius'],
            'created_at' => (string) $row['created_at'], 'updated_at' => (string) $row['updated_at']];
    }
}

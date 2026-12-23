<?php

// Reads and writes core_location_place, the outdoor places the player named (managers/LocationManager/LocationPlaces). Every
// read and write names its playthrough, so one playthrough never sees or changes another's places.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Lists, stores, changes and removes the named places of one playthrough, and finds those near a point. */
final class LocationPlaceDao
{
    use UsesEntityManager;

    /** The most places one playthrough may hold. */
    public const MAX_PER_PLAYTHROUGH = 64;

    // Exact updated_at text, so a PATCH can name the version it read.
    private const COLUMNS = "p.place_id, p.name, p.description, p.tags, p.map_worldspace_id, p.map_x, p.map_y, p.radius,
        w.name AS worldspace_name,
        to_char(p.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS created_at,
        to_char(p.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS updated_at";

    /** Every place of a playthrough, by name. @return list<array<string, mixed>> */
    public function all(string $playthroughId): array
    {
        return array_map(self::row(...), $this->connection()->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM public.core_location_place p
               LEFT JOIN public.core_worldspace w ON w.worldspace_id = p.map_worldspace_id
              WHERE p.playthrough_id = ? ORDER BY lower(p.name), p.place_id',
            [$playthroughId]
        ));
    }

    /**
     * Stores a new place and returns it, or 'limit' when the playthrough holds the most places, or 'name_taken' when it
     * already has a place of that name (any case). One transaction, serialized per playthrough.
     *
     * @param list<string> $tags The place's types, already checked (LocationPlaces::tags()).
     * @return array<string, mixed>|string
     */
    public function create(string $playthroughId, string $name, ?string $description, float $radius, int $mapWorldspaceId, float $x, float $y,
        array $tags = []): array|string
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $name, $description, $radius, $mapWorldspaceId, $x, $y, $tags): array|string {
                $this->lock($playthroughId);
                $connection = $this->connection();
                if ((int) $connection->fetchOne('SELECT count(*) FROM public.core_location_place WHERE playthrough_id = ?', [$playthroughId])
                    >= self::MAX_PER_PLAYTHROUGH) {
                    return 'limit';
                }
                if ($this->nameTaken($playthroughId, $name, null)) {
                    return 'name_taken';
                }
                $id = (int) $connection->fetchOne(
                    'INSERT INTO public.core_location_place (playthrough_id, name, description, map_worldspace_id, map_x, map_y, radius, tags)
                     VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb)) RETURNING place_id',
                    [$playthroughId, $name, $description, $mapWorldspaceId, $x, $y, $radius, json_encode(array_values($tags), JSON_THROW_ON_ERROR)]
                );

                return $this->one($playthroughId, $id) ?? throw new \RuntimeException('The new place could not be read back.');
            }
        );
    }

    /**
     * Changes the name, radius, description or types of one place when it is still at the version the caller read (any
     * version when $expectedUpdatedAt is null, as from the game). Returns the changed place, or 'not_found', 'stale' or
     * 'name_taken'.
     *
     * @param array{name?: string, radius?: float, description?: ?string, tags?: list<string>} $changes
     * @return array<string, mixed>|string
     */
    public function update(string $playthroughId, int $placeId, array $changes, ?string $expectedUpdatedAt): array|string
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $placeId, $changes, $expectedUpdatedAt): array|string {
                $this->lock($playthroughId);
                $connection = $this->connection();
                $current = $connection->fetchAssociative(
                    'SELECT (CAST(? AS timestamptz) IS NULL OR updated_at = CAST(? AS timestamptz)) AS same
                       FROM public.core_location_place WHERE playthrough_id = ? AND place_id = ? FOR UPDATE',
                    [$expectedUpdatedAt, $expectedUpdatedAt, $playthroughId, $placeId]
                );
                if ($current === false) {
                    return 'not_found';
                }
                if (!in_array($current['same'], [true, 't', 1, '1'], true)) {
                    return 'stale';
                }
                if (array_key_exists('name', $changes) && $this->nameTaken($playthroughId, $changes['name'], $placeId)) {
                    return 'name_taken';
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
                    'UPDATE public.core_location_place SET ' . implode(', ', [...$sets, 'updated_at = clock_timestamp()'])
                    . ' WHERE playthrough_id = ? AND place_id = ?',
                    [...$parameters, $playthroughId, $placeId]
                );

                return $this->one($playthroughId, $placeId) ?? 'not_found';
            }
        );
    }

    /** Removes one place of a playthrough; true when a row was removed. */
    public function delete(string $playthroughId, int $placeId): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_location_place WHERE playthrough_id = ? AND place_id = ?',
                [$playthroughId, $placeId]
            ) === 1
        );
    }

    /**
     * The places of a playthrough on one map whose centre lies within $maxDistance of the point, nearest first, at most $limit.
     *
     * @return list<array{place_id: int, name: string, description: ?string, tags: list<string>, radius: float, distance: float}>
     */
    public function near(string $playthroughId, int $mapWorldspaceId, float $x, float $y, float $maxDistance, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT place_id, name, description, tags, radius, sqrt(power(map_x - :x, 2) + power(map_y - :y, 2)) AS distance
               FROM public.core_location_place
              WHERE playthrough_id = :playthrough AND map_worldspace_id = :map
                AND sqrt(power(map_x - :x, 2) + power(map_y - :y, 2)) <= :max
              ORDER BY distance, place_id LIMIT ' . max(1, min($limit, self::MAX_PER_PLAYTHROUGH)),
            ['x' => $x, 'y' => $y, 'playthrough' => $playthroughId, 'map' => $mapWorldspaceId, 'max' => $maxDistance]
        );

        return array_map(static fn (array $row): array => ['place_id' => (int) $row['place_id'], 'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'], 'tags' => self::tags($row['tags']),
            'radius' => (float) $row['radius'], 'distance' => (float) $row['distance']], $rows);
    }

    /** One place of a playthrough, or null. @return array<string, mixed>|null */
    private function one(string $playthroughId, int $placeId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM public.core_location_place p
               LEFT JOIN public.core_worldspace w ON w.worldspace_id = p.map_worldspace_id
              WHERE p.playthrough_id = ? AND p.place_id = ?',
            [$playthroughId, $placeId]
        );

        return $row === false ? null : self::row($row);
    }

    private function nameTaken(string $playthroughId, string $name, ?int $exceptId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_location_place WHERE playthrough_id = ? AND lower(name) = lower(?) AND place_id <> ?',
            [$playthroughId, $name, $exceptId ?? 0]
        ) !== false;
    }

    // Serializes the count, name check and write of one playthrough until the transaction ends.
    private function lock(string $playthroughId): void
    {
        $this->connection()->executeStatement("SELECT pg_advisory_xact_lock(hashtextextended('synth-location-place:' || ?, 0))", [$playthroughId]);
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
        return ['place_id' => (int) $row['place_id'], 'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'tags' => self::tags($row['tags']),
            'map_worldspace_id' => (int) $row['map_worldspace_id'],
            'worldspace' => $row['worldspace_name'] === null ? null : (string) $row['worldspace_name'],
            'x' => (float) $row['map_x'], 'y' => (float) $row['map_y'], 'radius' => (float) $row['radius'],
            'created_at' => (string) $row['created_at'], 'updated_at' => (string) $row['updated_at']];
    }
}

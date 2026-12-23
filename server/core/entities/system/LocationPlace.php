<?php

// The places the player named, as managers read and write them (core_location_place).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LocationPlaceDao;

/** Named places: outdoor spots one playthrough's player named, each a centre on a map and a radius in game units. */
final class LocationPlace
{
    public const MAX_PER_PLAYTHROUGH = LocationPlaceDao::MAX_PER_PLAYTHROUGH;

    /** @return list<array<string, mixed>> */
    public static function all(?object $db, string $playthroughId): array
    {
        return LocationPlaceDao::current($db)->all($playthroughId);
    }

    /** The stored place, or 'limit' or 'name_taken'. @param list<string> $tags @return array<string, mixed>|string */
    public static function create(?object $db, string $playthroughId, string $name, ?string $description, float $radius, int $mapWorldspaceId, float $x, float $y,
        array $tags = []): array|string
    {
        return LocationPlaceDao::current($db)->create($playthroughId, $name, $description, $radius, $mapWorldspaceId, $x, $y, $tags);
    }

    /**
     * The changed place, or 'not_found', 'stale' or 'name_taken'. A null $expectedUpdatedAt changes any version (the game).
     *
     * @param array{name?: string, radius?: float, description?: ?string, tags?: list<string>} $changes
     * @return array<string, mixed>|string
     */
    public static function update(?object $db, string $playthroughId, int $placeId, array $changes, ?string $expectedUpdatedAt): array|string
    {
        return LocationPlaceDao::current($db)->update($playthroughId, $placeId, $changes, $expectedUpdatedAt);
    }

    public static function delete(?object $db, string $playthroughId, int $placeId): bool
    {
        return LocationPlaceDao::current($db)->delete($playthroughId, $placeId);
    }

    /** @return list<array{place_id: int, name: string, description: ?string, tags: list<string>, radius: float, distance: float}> */
    public static function near(?object $db, string $playthroughId, int $mapWorldspaceId, float $x, float $y, float $maxDistance, int $limit): array
    {
        return LocationPlaceDao::current($db)->near($playthroughId, $mapWorldspaceId, $x, $y, $maxDistance, $limit);
    }
}

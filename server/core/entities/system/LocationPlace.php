<?php

// The places the player named, as managers read and write them (core_location_place,
// core_location_place_shared).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LocationPlaceDao;

/** Named places: outdoor spots the player named for one playthrough or for all, each a centre on a map and a radius in game units. */
final class LocationPlace
{
    public const MAX_PER_PLAYTHROUGH = LocationPlaceDao::MAX_PER_PLAYTHROUGH;
    public const MAX_SHARED = LocationPlaceDao::MAX_SHARED;

    /** The playthrough's own places and the shared ones ('shared'); only the shared ones for null. @return list<array<string, mixed>> */
    public static function all(?object $db, ?string $playthroughId): array
    {
        return LocationPlaceDao::current($db)->all($playthroughId);
    }

    /** The stored place, or 'limit', 'shared_limit' or 'name_taken'. @param list<string> $tags @return array<string, mixed>|string */
    public static function create(?object $db, string $playthroughId, string $name, ?string $description, float $radius, int $mapWorldspaceId, float $x, float $y,
        array $tags = [], bool $shared = false): array|string
    {
        return LocationPlaceDao::current($db)->create($playthroughId, $name, $description, $radius, $mapWorldspaceId, $x, $y, $tags, $shared);
    }

    /**
     * The changed place, or 'not_found', 'stale', 'name_taken' or 'shared_limit'. A null $expectedUpdatedAt (the game) changes
     * any version of a place of the playthrough, never a shared one. $share gives the place to every playthrough.
     *
     * @param array{name?: string, radius?: float, description?: ?string, tags?: list<string>} $changes
     * @return array<string, mixed>|string
     */
    public static function update(?object $db, string $playthroughId, int $placeId, array $changes, ?string $expectedUpdatedAt, bool $share = false): array|string
    {
        return LocationPlaceDao::current($db)->update($playthroughId, $placeId, $changes, $expectedUpdatedAt, $share);
    }

    public static function delete(?object $db, string $playthroughId, int $placeId, bool $ownOnly = false): bool
    {
        return LocationPlaceDao::current($db)->delete($playthroughId, $placeId, $ownOnly);
    }

    /** @return list<array{place_id: int, shared: bool, name: string, description: ?string, tags: list<string>, radius: float, distance: float}> */
    public static function near(?object $db, string $playthroughId, int $mapWorldspaceId, float $x, float $y, float $maxDistance): array
    {
        return LocationPlaceDao::current($db)->near($playthroughId, $mapWorldspaceId, $x, $y, $maxDistance);
    }
}

<?php

// A game location of the catalog as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\RequestExecutionDao;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;
use Synth\Core\Entities\Base\AbstractLocation;

/** One row of core_location. */
final class Location extends AbstractLocation
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLocation $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Follow claim lock order and hold the generation and playthrough stable until the catalog transaction ends. */
    public static function lockCatalogSession(object $db, string $sessionId): ?array {
        if (!RequestExecutionDao::current($db)->lockSession($sessionId)) {
            throw new \RuntimeException('location_catalog_session_lock_failed');
        }

        return RuntimeSessionDao::current($db)->lockForClaim($sessionId);
    }

    /** Take the catalog writer lock inside the caller's transaction. */
    public static function lockCatalogWriter(object $db): void {
        LocationDao::current($db)->lockCatalogWriter();
    }

    /** Up to two mapped worlds matching a manifest key, with their place counts and extents. */
    public static function mapWorldspaces(?object $db, string $plugin, string $editorId): array
    {
        return LocationDao::current($db)->mapWorldspaces($plugin, $editorId);
    }

    /** @param list<int> $mapIds @param list<array{plugin: string, baseid: int}>|null $visits @return list<array<string, mixed>> */
    public static function mapPlaces(?object $db, array $mapIds, string $playthroughId, int $limit, ?array $visits = null, bool $revealAll = false): array
    {
        return LocationDao::current($db)->mapPlaces($mapIds, $playthroughId, $limit, $visits, $revealAll);
    }

    /** @return array{map_worldspace_id: int, x: float, y: float, name: string}|null */
    public static function mapPointOfRef(?object $db, string $plugin, int $baseid): ?array
    {
        return LocationDao::current($db)->mapPointOfRef($plugin, $baseid);
    }

    /** @param list<string> $names @return array<string, array{map_worldspace_id: int, x: float, y: float, name: string}> */
    public static function mapPointsByName(?object $db, array $names): array
    {
        return LocationDao::current($db)->mapPointsByName($names);
    }

    /** @param list<string> $plugins @return array{plugin: string, baseid: int}|null */
    public static function discoveredByName(?object $db, string $playthroughId, string $name, array $plugins): ?array
    {
        return LocationDao::current($db)->discoveredByName($playthroughId, $name, $plugins);
    }

    /** The map worldspace of the worldspace with this plugin-local identity, or null when the catalog has never seen it. */
    public static function mapOfWorldspace(?object $db, string $plugin, int $baseid): ?int
    {
        return WorldspaceDao::current($db)->mapOfRef($plugin, $baseid);
    }

    /** All catalog worldspaces for BGL map registry discovery. @return list<array<string, mixed>> */
    public static function allWorldspaces(?object $db = null): array
    {
        return WorldspaceDao::current($db)->allRows();
    }

    /** All placed catalog locations for BGL map registry discovery. @return list<array<string, mixed>> */
    public static function allPlacedLocations(?object $db = null): array
    {
        return LocationDao::current($db)->allPlacedLocations();
    }

    /** Check the game catalog without hydrating a mapped location in the native panel. */
    public static function hasGameRef(string $plugin, int $baseid): bool
    {
        return LocationDao::current()->refState($plugin, $baseid) !== null;
    }

    /** The place with this plugin-local identity, or null when the catalog has never seen it. */
    public static function findByRef(string $plugin, int $baseid): ?self
    {
        $mapped = LocationDao::current()->findByRef($plugin, $baseid);

        return $mapped === null ? null : self::copyOf($mapped);
    }

    /** The place and what it lies in, nearest first. @return list<array<string, mixed>> */
    public static function ancestry(int $locationId): array
    {
        return LocationDao::current()->ancestry($locationId);
    }

    /** The location id. */
    public function locationId(): int
    {
        return $this->locationId;
    }
}

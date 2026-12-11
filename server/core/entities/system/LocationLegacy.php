<?php

// One row of core_location_legacy as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LocationLegacyDao;
use Synth\Core\Entities\Base\AbstractLocationLegacy;

/** One row of core_location_legacy. */
final class LocationLegacy extends AbstractLocationLegacy
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLocationLegacy $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** How many locations the game has exported. */
    public static function count(): int
    {
        return LocationLegacyDao::current()->dashboardCount();
    }
}

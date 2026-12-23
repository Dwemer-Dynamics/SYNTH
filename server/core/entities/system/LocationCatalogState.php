<?php

// The last complete location export as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractLocationCatalogState;

/** The one row of core_location_catalog_state. */
final class LocationCatalogState extends AbstractLocationCatalogState
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLocationCatalogState $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The plugin fingerprint of the last complete export, or null. */
    public function loadOrderFingerprint(): ?string
    {
        return $this->loadOrderFingerprint;
    }

    /** Whether an export ever reached its final batch. */
    public function exported(): bool
    {
        return $this->lastFullExportAt !== null;
    }
}

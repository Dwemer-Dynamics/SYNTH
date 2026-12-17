<?php

// One row of core_playthrough_profile as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractPlaythroughProfile;

/** One row of core_playthrough_profile. */
final class PlaythroughProfile extends AbstractPlaythroughProfile
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractPlaythroughProfile $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** List inactive runtime ids or read the direct row counts for one of them. */
    public static function inactiveImpact(?string $id, string $after): ?array
    {
        return \Synth\Core\DbManager\Dao\PlaythroughProfileDao::shared()->inactiveImpact($id, $after);
    }
}

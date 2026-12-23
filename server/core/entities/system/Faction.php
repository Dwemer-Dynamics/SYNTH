<?php

// One row of core_faction as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\FactionDao;
use Synth\Core\Entities\Base\AbstractFaction;

/** One row of core_faction. */
final class Faction extends AbstractFaction
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractFaction $mapped): self
    {
        return self::copyOf($mapped);
    }

    // Hold the load order stable until this claim commits or rolls back.
    public static function lockLoad(object $db, bool $init): void {
        FactionDao::current($db)->lockFactionLoad($init);
    }

    // Return only verified actor readings and retain their v2 aliases in the same transaction.
    public static function observeContext(object $db, string $session, int $generation, int $sequence): array {
        return FactionDao::current($db)->observeFactions($session, $generation, $sequence);
    }

    // Limit prompt reads to observed memberships. The editor needs the full catalogue.
    public static function catalogue(?array $memberships = null): array {
        return FactionDao::current()->catalogue($memberships);
    }

    // Let the editor select changes while the database holds the catalogue locks.
    public static function editCatalogue(\Closure $select): int {
        return FactionDao::current()->editCatalogue($select);
    }
}

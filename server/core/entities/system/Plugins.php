<?php

// One row of core_plugins as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\PluginsDao;
use Synth\Core\Entities\Base\AbstractPlugins;

/** One row of core_plugins. */
final class Plugins extends AbstractPlugins
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractPlugins $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** How many game plugins (mods) the game reported. */
    public static function count(): int
    {
        return PluginsDao::current()->dashboardCount();
    }

    /** Home counts shared plugin records independent of any playthrough manifest revision. */
    public static function dashboardPage(int $limit, int $offset): array {
        if ($limit < 1 || $limit > 50 || $offset < 0) {
            throw new \InvalidArgumentException('Invalid mod page.');
        }

        return ['scope' => 'shared_plugins', 'playthrough_id' => null, 'limit' => $limit, 'offset' => $offset]
            + PluginsDao::current()->dashboardPage($limit, $offset);
    }
}

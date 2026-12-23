<?php

// One row of core_item_description as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractItemDescription;

/** One row of core_item_description. */
final class ItemDescription extends AbstractItemDescription
{
    use CopiesMappedEntity;

    /** Refresh stock using the content pack transaction and its existing connection. */
    public static function seedStock(object $db, array $items): void
    {
        (new \Synth\Core\DbManager\Dao\WorldknowledgeInstallDao($db))->seedItemDescriptions($items);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractItemDescription $mapped): self
    {
        return self::copyOf($mapped);
    }
}

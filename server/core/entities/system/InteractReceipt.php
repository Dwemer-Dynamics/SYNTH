<?php

// One row of core_interact_receipt as managers see it, copied out of the mapped row.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractInteractReceipt;

/** One stored receipt row of core_interact_receipt. */
final class InteractReceipt extends AbstractInteractReceipt
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractInteractReceipt $mapped): self
    {
        return self::copyOf($mapped);
    }
}

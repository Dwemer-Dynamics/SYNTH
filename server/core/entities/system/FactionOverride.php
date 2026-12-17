<?php

// Expose saved faction edits without retaining a managed Doctrine row.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractFactionOverride;

final class FactionOverride extends AbstractFactionOverride {
    use CopiesMappedEntity;

    // Detach the result so callers can change their copy safely.
    public static function fromMapped(AbstractFactionOverride $mapped): self {
        return self::copyOf($mapped);
    }
}

<?php

// Expose one captured alias without retaining a managed Doctrine row.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\FactionExportDao;
use Synth\Core\Entities\Base\AbstractFactionExport;

final class FactionExport extends AbstractFactionExport {
    use CopiesMappedEntity;

    // Detach the result so callers can change their copy safely.
    public static function fromMapped(AbstractFactionExport $mapped): self {
        return self::copyOf($mapped);
    }

    // Validate against the acknowledged load while the DAO holds its transaction locks.
    public static function storeExport(string $session, int $generation, string $lane, string $hash, \Closure $validate): int {
        return FactionExportDao::current()->storeExport($session, $generation, $lane, $hash, $validate);
    }
}

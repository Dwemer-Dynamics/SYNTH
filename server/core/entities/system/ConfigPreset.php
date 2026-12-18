<?php

// One row of core_config_preset as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ConfigPresetDao;
use Synth\Core\Entities\Base\AbstractConfigPreset;

/** One row of core_config_preset. */
final class ConfigPreset extends AbstractConfigPreset
{
    use CopiesMappedEntity;

    /** Return all catalog inputs from one statement. */
    public static function catalogRows(): array {
        return ConfigPresetDao::current()->catalogRows();
    }

    /** Keep the selected snapshot stable through commit. */
    public static function selected(int $id): ?array {
        return ConfigPresetDao::current()->selected($id);
    }

    /** Serialize the count, duplicate check and write. */
    public static function lockStorage(): void {
        if (!ConfigPresetDao::current()->lockTable()) {
            throw new \DomainException('Could not lock preset storage. Try again shortly.', 503);
        }
    }

    /** Keep both limits under the same lock. */
    public static function countsForName(string $name): array {
        return ConfigPresetDao::current()->countsForName($name);
    }

    /** Insert the validated draft and return its identity. */
    public static function insert(string $name, string $snapshot): int {
        return ConfigPresetDao::current()->insert($name, $snapshot);
    }

    /** Verify the write before releasing the preset lock. */
    public static function matchesSnapshot(int $id, string $name, string $snapshot): bool {
        return ConfigPresetDao::current()->matchesSnapshot($id, $name, $snapshot);
    }

    /** Replace only the checked preset. */
    public static function overwrite(int $id, string $snapshot): bool {
        return ConfigPresetDao::current()->overwrite($id, $snapshot, date('Y-m-d H:i:s'));
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractConfigPreset $mapped): self
    {
        return self::copyOf($mapped);
    }
}

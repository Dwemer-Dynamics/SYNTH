<?php

// One row of core_action_custom as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\ActionCustomDao;
use Synth\Core\Entities\Base\AbstractActionCustom;

/** One row of core_action_custom. */
final class ActionCustom extends AbstractActionCustom
{
    use CopiesMappedEntity;

    /** Keep the override and prompt-name checks in one transaction. */
    public static function withCatalogLock(\Closure $edit, bool $lockBase = false): array {
        return ActionCustomDao::current()->withCatalogLock($edit, $lockBase);
    }

    /** Include codes hidden by the combined view when checking ownership. */
    public static function storedCodes(): array {
        return ActionCustomDao::current()->storedCodes();
    }

    /** Save changed editor fields while holding the catalog lock. */
    public static function patchCatalog(string $code, array $changes, ?array $defaults = null): bool {
        return ActionCustomDao::current()->patchCatalog($code, $changes, $defaults);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractActionCustom $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Every Action Editor row (catalog columns, JSON as text), ordered by code name.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogRows(): array
    {
        return ActionCustomDao::current()->catalogRows();
    }
}

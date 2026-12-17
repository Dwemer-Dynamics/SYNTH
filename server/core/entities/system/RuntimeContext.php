<?php

// One row of core_runtime_context as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Core\Entities\Base\AbstractRuntimeContext;

/** One row of core_runtime_context. */
final class RuntimeContext extends AbstractRuntimeContext
{
    use CopiesMappedEntity;

    /** The canonical player matching the snapshot's saved identity, or zero. */
    public static function savedPlayerIdentityId(string $sessionId, int $generation, int $sequence): int
    {
        return RuntimeContextDao::current()->savedPlayerIdentityId($sessionId, $generation, $sequence);
    }

    /** Recent snapshots for the addressed NPC in the latest initialized load. */
    public static function addressedSnapshots(int $npcId): array
    {
        return RuntimeContextDao::current()->addressedSnapshots($npcId);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRuntimeContext $mapped): self
    {
        return self::copyOf($mapped);
    }
}

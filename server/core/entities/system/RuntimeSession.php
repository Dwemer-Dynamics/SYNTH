<?php

// One row of core_runtime_session as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Core\Entities\Base\AbstractRuntimeSession;

/** One row of core_runtime_session. */
final class RuntimeSession extends AbstractRuntimeSession
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRuntimeSession $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** Whether the session is active and $generation is its current generation. */
    public static function isCurrentGeneration(?object $db, string $sessionId, int $generation): bool
    {
        $row = RuntimeSessionDao::current($db)->generationAndState($sessionId);

        return $row !== null && $row['state'] === 'active' && (int) $row['active_generation'] === $generation;
    }

    /** The runtime lane ('flat' or 'vr') of the game that talked to the server last, or null when none is active. */
    public static function connectedLane(?object $db): ?string
    {
        return RuntimeSessionDao::current($db)->latestActiveVariant();
    }
}

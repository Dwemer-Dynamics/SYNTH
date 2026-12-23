<?php

// One row of core_narrator_lane_head as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractNarratorLaneHead;

/** One row of core_narrator_lane_head. */
final class NarratorLaneHead extends AbstractNarratorLaneHead
{
    use CopiesMappedEntity;

    /** Hold the lane through claim. Only a live lane with a stale checkpoint can be resynced. */
    public static function lockForTurn(object $db, string $sessionId, int $generation, string $playthroughId, int $stateId): bool
    {
        $head = \Synth\Core\DbManager\Dao\NarratorLaneHeadDao::current($db)->lockHead($sessionId, $generation);
        if ($head === null || $head['playthrough_id'] !== $playthroughId
            || !in_array($head['active'], [true, 't', 1, '1'], true)) {
            throw new \DomainException('superseded_turn');
        }

        return (int) ($head['state_id'] ?? 0) === $stateId;
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNarratorLaneHead $mapped): self
    {
        return self::copyOf($mapped);
    }
}

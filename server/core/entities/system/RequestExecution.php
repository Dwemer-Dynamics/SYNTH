<?php

// One row of core_request_execution as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\Entities\Base\AbstractRequestExecution;

/** One row of core_request_execution. */
final class RequestExecution extends AbstractRequestExecution
{
    use CopiesMappedEntity;

    // Only a committed, unfenced request still waiting for its first line can use a filler.
    public static function awaitingDirectReply(object $db, array $event, int $actor, string $digest): bool
    {
        return !self::spectatorFenced($db, $event)
            && \Synth\Core\DbManager\Dao\RequestExecutionDao::current($db)->awaitingDirectReply($event, $actor, $digest);
    }

    // Only a caller holding the request lock may persist a delivery revocation.
    public static function spectatorBlocks(object $db, array $event, ?string $lockedState = null): bool
    {
        $requests = \Synth\Core\DbManager\Dao\RequestExecutionDao::current($db);
        return $lockedState === null
            ? $requests->spectatorBlocksReply($event['session_id'], $event['request_id'], $event['generation'])
            : $requests->withdrawSpectatorReply($event['session_id'], $event['request_id'], $event['generation'], $lockedState);
    }

    public static function spectatorFenced(object $db, array $event): bool
    {
        return \Synth\Core\DbManager\Dao\RequestExecutionDao::current($db)
            ->spectatorFenced($event['session_id'], $event['request_id'], intval($event['generation']));
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRequestExecution $mapped): self
    {
        return self::copyOf($mapped);
    }
}

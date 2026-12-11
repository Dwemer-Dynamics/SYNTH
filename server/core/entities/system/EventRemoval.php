<?php

// One Event Log delete as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\EventRemovalDao;
use Synth\Core\Entities\Base\AbstractEventRemoval;

/** One row of core_event_removal: Event Log lines deleted together, kept 30 days for Undo. */
final class EventRemoval extends AbstractEventRemoval
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractEventRemoval $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The rowids of the newest events, newest first. @return list<int> */
    public static function latestRowids(int $limit): array
    {
        return EventRemovalDao::current()->latestRowids($limit);
    }

    /** Deletes and archives the events that exist; null when none did. @param list<int> $rowids @return array{id: int, count: int}|null */
    public static function removeAndArchive(array $rowids, string $channel, ?string $remoteAddr): ?array
    {
        return EventRemovalDao::current()->removeAndArchive($rowids, $channel, $remoteAddr);
    }

    /** Puts one removal's events back. @return array{found: int, restored: int, total: int} */
    public static function restore(int $id): array
    {
        return EventRemovalDao::current()->restore($id);
    }

    /** Why a removal cannot be restored ('missing', 'restored', 'expired'), or null. */
    public static function refusal(int $id): ?string
    {
        return EventRemovalDao::current()->refusal($id);
    }

    /** The newest removals of the last 30 days. @return list<array<string, mixed>> */
    public static function recent(int $limit): array
    {
        return EventRemovalDao::current()->recent($limit);
    }

    /** Removes the removals older than 30 days. */
    public static function purgeExpired(): void
    {
        EventRemovalDao::current()->purgeExpired();
    }
}

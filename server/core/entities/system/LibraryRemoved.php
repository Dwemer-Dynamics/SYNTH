<?php

// A deleted biography or description as pages and managers see it, copied out of the mapped row so changing it never
// touches the database, plus Recently Deleted's list, delete all and restore (see LibraryRemovedDao).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LibraryRemovedDao;
use Synth\Core\Entities\Base\AbstractLibraryRemoved;

/** One row of core_library_removed. */
final class LibraryRemoved extends AbstractLibraryRemoved
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLibraryRemoved $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** @param 'npcbio'|'items' $library @return list<array<string, mixed>> */
    public static function listed(?object $db, string $library): array
    {
        return LibraryRemovedDao::current($db)->listed($library);
    }

    /** @param 'npcbio'|'items' $library */
    public static function moveAll(?object $db, string $library): int
    {
        return LibraryRemovedDao::current($db)->moveAll($library);
    }

    /**
     * @param 'npcbio'|'items' $library
     * @param list<string>|null $key the entry's key, or null for every deleted entry
     * @return array{restored: int, clashes: list<string>}
     */
    public static function restore(?object $db, string $library, ?array $key): array
    {
        return LibraryRemovedDao::current($db)->restore($library, $key);
    }
}

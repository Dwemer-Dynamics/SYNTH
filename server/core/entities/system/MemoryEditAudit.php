<?php

// One row of core_memory_edit_audit as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\MemoryEditAuditDao;
use Synth\Core\Entities\Base\AbstractMemoryEditAudit;

/** One row of core_memory_edit_audit: one memory change with the rows before and after it. */
final class MemoryEditAudit extends AbstractMemoryEditAudit
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractMemoryEditAudit $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Appends one memory change and returns its id.
     *
     * @param list<int> $targetIds
     */
    public static function record(string $channel, ?string $remoteAddr, string $action, string $store, array $targetIds, string $before, string $after, ?int $undoOf = null): int
    {
        return MemoryEditAuditDao::current()->record($channel, $remoteAddr, $action, $store, $targetIds, $before, $after, $undoOf);
    }

    /**
     * Locks one entry for an undo and returns it decoded, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function lockEntry(int $id): ?array
    {
        return MemoryEditAuditDao::current()->lockEntry($id);
    }

    /** Marks an entry undone by a later one; false when it was already undone. */
    public static function markUndone(int $id, int $undoneBy): bool
    {
        return MemoryEditAuditDao::current()->markUndone($id, $undoneBy);
    }

    /**
     * The newest entries, without remote addresses or row contents.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(int $limit, ?int $beforeId = null): array
    {
        return MemoryEditAuditDao::current()->recent($limit, $beforeId);
    }
}

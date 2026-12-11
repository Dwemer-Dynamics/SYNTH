<?php

// Reads and appends core_memory_edit_audit, the record of every memory admin change (managers/MemoryManager/MemoryEditor). Rows
// are never deleted; undone_by is the only column written after insert. No method begins a transaction; lockEntry() takes a row
// lock inside the caller's.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMemoryEditAudit;

/** Finds and appends rows of core_memory_edit_audit. */
final class MemoryEditAuditDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractMemoryEditAudit
    {
        return $this->fresh()->find(AbstractMemoryEditAudit::class, $id);
    }

    /**
     * Appends one change and returns its id. $before and $after are JSON objects keyed by target id.
     *
     * @param list<int> $targetIds
     */
    public function record(string $channel, ?string $remoteAddr, string $action, string $store, array $targetIds, string $before, string $after, ?int $undoOf): int
    {
        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_memory_edit_audit (channel,remote_addr,action,store,target_ids,before_state,after_state,undo_of)
             VALUES (?,?,?,?,CAST(? AS bigint[]),CAST(? AS jsonb),CAST(? AS jsonb),?) RETURNING id',
            [$channel, $remoteAddr, $action, $store, '{' . implode(',', array_map('intval', $targetIds)) . '}', $before, $after, $undoOf]
        );
    }

    /**
     * Locks one entry and returns id, action, store, target_ids (as a list), before_state and after_state (decoded) and undone_by,
     * or null when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function lockEntry(int $id): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT id,action,store,array_to_json(target_ids) AS target_ids,before_state,after_state,undone_by
             FROM public.core_memory_edit_audit WHERE id=? FOR UPDATE',
            [$id]
        );
        if ($row === false) {
            return null;
        }
        foreach (['target_ids', 'before_state', 'after_state'] as $column) {
            $row[$column] = json_decode((string) $row[$column], true, 32, JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    /** Marks an entry undone by a later one; false when it was already undone. */
    public function markUndone(int $id, int $undoneBy): bool
    {
        return $this->connection()->executeStatement(
            'UPDATE public.core_memory_edit_audit SET undone_by=? WHERE id=? AND undone_by IS NULL',
            [$undoneBy, $id]
        ) === 1;
    }

    /**
     * The newest entries, at most $limit, older than $beforeId when given: id, created_at, channel, action, store, target_ids,
     * undo_of and undone_by. Remote addresses and row contents stay out of the list.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit, ?int $beforeId = null): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id,created_at,channel,action,store,array_to_json(target_ids) AS target_ids,undo_of,undone_by
             FROM public.core_memory_edit_audit WHERE (CAST(? AS bigint) IS NULL OR id<CAST(? AS bigint))
             ORDER BY created_at DESC,id DESC LIMIT ?',
            [$beforeId, $beforeId, max(1, min(200, $limit))]
        );
        foreach ($rows as &$row) {
            $row['target_ids'] = json_decode((string) $row['target_ids'], true, 4, JSON_THROW_ON_ERROR);
        }

        return $rows;
    }
}

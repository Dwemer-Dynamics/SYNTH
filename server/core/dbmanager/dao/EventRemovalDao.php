<?php

// Deletes Event Log lines into core_event_removal and puts them back (managers/ContextManager/EventLogEdits). Each write is one
// statement, so a delete and its archive row, or a restore and its mark, commit together.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractEventRemoval;

/** Finds, writes and restores rows of core_event_removal. */
final class EventRemovalDao
{
    use UsesEntityManager;

    /** How long a delete can be undone. */
    public const KEEP = '30 days';

    /** One row by its primary key, or null. */
    public function find(int|string $id): ?AbstractEventRemoval
    {
        return $this->fresh()->find(AbstractEventRemoval::class, $id);
    }

    /** The rowids of the newest events, newest first (the Event Log's order). @return list<int> */
    public function latestRowids(int $limit): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn(
            'SELECT rowid FROM public.core_context_event ORDER BY rowid DESC LIMIT ' . max(1, $limit)
        ));
    }

    /**
     * Deletes the events that still exist and stores them as one removal. Returns the removal's id and how many events it
     * holds, or null when none of the rowids existed.
     *
     * @param list<int> $rowids
     * @return array{id: int, count: int}|null
     */
    public function removeAndArchive(array $rowids, string $channel, ?string $remoteAddr): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'WITH gone AS (DELETE FROM public.core_context_event WHERE rowid = ANY (CAST(? AS bigint[])) RETURNING *)
             INSERT INTO public.core_event_removal (channel, remote_addr, event_count, event_rows)
             SELECT ?, ?, count(*), jsonb_agg(to_jsonb(gone) ORDER BY gone.rowid) FROM gone HAVING count(*) > 0
             RETURNING id, event_count',
            ['{' . implode(',', array_map('intval', $rowids)) . '}', $channel, $remoteAddr]
        );

        return $row === false ? null : ['id' => (int) $row['id'], 'count' => (int) $row['event_count']];
    }

    /**
     * Puts the events of one removal back, skipping any rowid in use again, and marks the removal restored. found is 0 when
     * the removal is missing, already restored or expired; restored counts the events written back, of total.
     *
     * @return array{found: int, restored: int, total: int}
     */
    public function restore(int $id): array
    {
        $row = $this->connection()->fetchAssociative(
            "WITH target AS (
                 UPDATE public.core_event_removal SET restored_at = clock_timestamp()
                 WHERE id = ? AND restored_at IS NULL AND created_at >= clock_timestamp() - interval '" . self::KEEP . "'
                 RETURNING event_rows),
             back AS (
                 INSERT INTO public.core_context_event
                 SELECT r.* FROM target CROSS JOIN LATERAL jsonb_populate_recordset(NULL::public.core_context_event, target.event_rows) AS r
                 ON CONFLICT (rowid) DO NOTHING
                 RETURNING rowid)
             SELECT (SELECT count(*) FROM target) AS found, (SELECT count(*) FROM back) AS restored,
                    (SELECT coalesce(sum(jsonb_array_length(event_rows)), 0) FROM target) AS total",
            [$id]
        );

        return ['found' => (int) ($row['found'] ?? 0), 'restored' => (int) ($row['restored'] ?? 0), 'total' => (int) ($row['total'] ?? 0)];
    }

    /** Why a removal cannot be restored: 'missing', 'restored' or 'expired'; null when it still can. */
    public function refusal(int $id): ?string
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT restored_at IS NOT NULL AS restored, created_at < clock_timestamp() - interval '" . self::KEEP . "' AS expired
             FROM public.core_event_removal WHERE id = ?",
            [$id]
        );
        if ($row === false) {
            return 'missing';
        }

        return $row['restored'] ? 'restored' : ($row['expired'] ? 'expired' : null);
    }

    /**
     * The newest removals of the last 30 days, newest first, each with up to three of its events (rowid, type and the first
     * 160 characters of the text).
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT id, created_at, channel, event_count, restored_at,
                    (SELECT jsonb_agg(jsonb_build_object('rowid', e->'rowid', 'type', e->>'type', 'text', left(e->>'data', 160)) ORDER BY n)
                     FROM jsonb_array_elements(event_rows) WITH ORDINALITY AS t(e, n) WHERE n <= 3) AS preview
             FROM public.core_event_removal
             WHERE created_at >= clock_timestamp() - interval '" . self::KEEP . "'
             ORDER BY id DESC LIMIT " . max(1, $limit)
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['event_count'] = (int) $row['event_count'];
            $row['preview'] = json_decode((string) ($row['preview'] ?? '[]'), true) ?: [];
        }

        return $rows;
    }

    /** Removes the removals that can no longer be undone. */
    public function purgeExpired(): void
    {
        $this->connection()->executeStatement(
            "DELETE FROM public.core_event_removal WHERE created_at < clock_timestamp() - interval '" . self::KEEP . "'"
        );
    }
}

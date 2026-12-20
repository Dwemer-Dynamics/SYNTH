<?php

// Deletes Event Log lines into core_event_removal and puts them back (managers/ContextManager/EventLogEdits). Game edits use a transaction so a delete and its archive row, or a restore and its mark, commit together.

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
     * Keep diary results and source lines used by accepted diaries. Check them in the archive statement.
     * @param list<int> $rowids
     * @return array{id: ?int, count: int, protected: int}
     */
    public function removeAndArchive(array $rowids, string $channel, ?string $remoteAddr): array
    {
        return $this->inTransaction(function () use ($rowids, $channel, $remoteAddr): array {
            if ($this->connection()->fetchOne('SHOW transaction_isolation') !== 'read committed') {
                throw new \RuntimeException('Event Log deletion requires a fresh snapshot after locking.');
            }
            $ids = '{' . implode(',', array_map('intval', $rowids)) . '}';
            // Rollback locks history before looking for archives. Finish this edit first or see its deletion.
            $this->connection()->fetchFirstColumn(
                'SELECT id FROM public.core_history_event WHERE eventlog_rowid = ANY (CAST(? AS bigint[])) ORDER BY id FOR SHARE',
                [$ids]
            );
            // Wait for publishers, then check accepted results in a fresh snapshot. Never delete a late arrival.
            $locked = $this->connection()->fetchFirstColumn(
                'SELECT rowid FROM public.core_context_event WHERE rowid = ANY (CAST(? AS bigint[])) ORDER BY rowid FOR UPDATE',
                [$ids]
            );

            return $this->archiveLocked($locked, $channel, $remoteAddr);
        });
    }

    /** Archive only rows locked by this edit. @param list<int|string> $rowids */
    private function archiveLocked(array $rowids, string $channel, ?string $remoteAddr): array
    {
        $row = $this->connection()->fetchAssociative(<<<'SQL'
            WITH requested AS (
                SELECT rowid FROM public.core_context_event WHERE rowid = ANY (CAST(? AS bigint[]))
            ), kept AS (
                SELECT DISTINCT h.eventlog_rowid AS rowid FROM public.core_history_event h
                JOIN requested r ON r.rowid=h.eventlog_rowid
                WHERE EXISTS (SELECT 1 FROM public.core_diary_result d WHERE d.history_event_id=h.id)
                   OR EXISTS (SELECT 1 FROM public.core_diary_input_source s
                       JOIN public.core_diary_result d ON d.input_id=s.input_id WHERE s.history_event_id=h.id)
            ), gone AS (
                DELETE FROM public.core_context_event e USING requested r
                WHERE e.rowid=r.rowid AND NOT EXISTS (SELECT 1 FROM kept k WHERE k.rowid=e.rowid)
                RETURNING e.*
            ), archived AS (
                INSERT INTO public.core_event_removal (channel, remote_addr, event_count, event_rows)
                SELECT ?, ?, count(*), jsonb_agg(to_jsonb(gone) ORDER BY gone.rowid) FROM gone HAVING count(*) > 0
                RETURNING id, event_count
            )
            SELECT (SELECT id FROM archived) AS id, (SELECT event_count FROM archived) AS event_count,
                (SELECT count(*) FROM kept) AS protected
            SQL, ['{' . implode(',', array_map('intval', $rowids)) . '}', $channel, $remoteAddr]);

        return ['id' => $row['id'] === null ? null : (int) $row['id'],
            'count' => (int) $row['event_count'], 'protected' => (int) $row['protected']];
    }

    // M09 proved event_payload is the entire context row. Keep it once, inside its history owner.
    // Version pins deliberately refuse even a same-value rewrite of an owner or receipt.
    private const GAME_ROWS = <<<'SQL'
        SELECT jsonb_agg(item ORDER BY history_id)
        FROM (
            SELECT h.id AS history_id, jsonb_build_object(
                'history', to_jsonb(h), 'reader', reader.snapshot_sequence, 'receipt', receipt.request_id,
                'player', origin.player_identity_id, 'target', origin.target_identity_id,
                'versions', jsonb_build_array(s.xmin, reader.xmin, origin.xmin, pc.xmin, npc.xmin,
                    receipt.xmin, ack.xmin, ingress.xmin, execution.xmin)
            ) AS item
            FROM public.core_history_event h
            JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid AND h.event_payload = to_jsonb(e)
                AND e.synth_session_id = h.session_id AND e.synth_generation = h.generation
                AND e.synth_request_id = h.request_id AND e.synth_context_sequence = h.context_sequence
            JOIN public.core_runtime_session s ON s.session_id = h.session_id AND s.active_generation = h.generation
                AND s.playthrough_id = h.playthrough_id AND s.state = 'active' AND s.active_turn_id IS NULL
            JOIN public.core_runtime_context origin ON origin.session_id = h.session_id AND origin.generation = h.generation
                AND origin.playthrough_id = h.playthrough_id
            JOIN public.core_runtime_context reader ON reader.session_id = h.session_id AND reader.generation = h.generation
                AND reader.playthrough_id = h.playthrough_id AND reader.snapshot_sequence = ?
            JOIN public.core_actor_identity pc ON pc.id = origin.player_identity_id
            JOIN public.core_actor_identity npc ON npc.id = origin.target_identity_id
            JOIN public.core_protocol_event receipt ON receipt.session_id = h.session_id AND receipt.generation = h.generation
                AND receipt.request_id = ?
            JOIN public.core_request_execution ack ON ack.session_id = h.session_id AND ack.request_id = receipt.request_id
            JOIN public.core_protocol_event ingress ON ingress.session_id = h.session_id AND ingress.request_id = h.request_id
            JOIN public.core_request_execution execution ON execution.session_id = h.session_id AND execution.request_id = h.request_id
            WHERE origin.snapshot_sequence = h.context_sequence AND h.id = ANY(CAST(? AS bigint[]))
              AND NOT EXISTS (SELECT 1 FROM public.core_runtime_context c WHERE c.playthrough_id = h.playthrough_id
                  AND ((c.session_id = h.session_id AND c.generation = h.generation AND c.snapshot_sequence > reader.snapshot_sequence)
                    OR (c.context_payload#>>'{loaded_context,session_id}' = h.session_id
                        AND c.context_payload#>>'{loaded_context,generation}' = h.generation::text)))
            FOR SHARE OF s, reader, origin, pc, npc, receipt, ack, ingress, execution
        ) locked
        SQL;

    /** Caller holds the checked history and context rows and owns the transaction. */
    public static function archiveGame(\Doctrine\DBAL\Connection $db, array $ids, int $sequence, string $receipt): void
    {
        $db->executeStatement("DELETE FROM public.core_event_removal WHERE channel = 'game'
            AND created_at < clock_timestamp() - interval '".self::KEEP."'");
        $keys = '{'.implode(',', array_map('intval', $ids)).'}';
        $count = $db->fetchOne(
            "INSERT INTO public.core_event_removal(channel, event_count, event_rows, game_archive)
             SELECT 'game', jsonb_array_length(items), '[]', items FROM (".self::GAME_ROWS.") AS batch(items)
             RETURNING event_count", [$sequence, $receipt, $keys]);
        if ((int) $count !== count($ids)) throw new \RuntimeException('Incomplete game archive');
    }

    /** Reuse the Events undo entry point, but never skip a collision or leave half a pair. */
    private function restoreGame(int $id, string $session, string $playthrough): array
    {
        $db = $this->connection();
        return $this->inTransaction(static function () use ($db, $id, $session, $playthrough): array {
            $db->executeStatement("SET LOCAL lock_timeout = '2s'");
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$session]);
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('synth-save-rollback:' || ?, 0))", [$playthrough]);
            $row = $db->fetchAssociative(
                "SELECT event_count, game_archive#>>'{0,reader}' AS reader, game_archive#>>'{0,receipt}' AS receipt,
                    ARRAY(SELECT i#>>'{history,id}' FROM jsonb_array_elements(game_archive) i)::text AS ids
                 FROM public.core_event_removal WHERE id = ? AND channel = 'game' AND restored_at IS NULL
                   AND invalidated_at IS NULL AND created_at >= clock_timestamp() - interval '".self::KEEP."'
                   AND game_archive#>>'{0,history,session_id}' = ? AND game_archive#>>'{0,history,playthrough_id}' = ?
                 FOR UPDATE", [$id, $session, $playthrough]);
            if (!$row) return ['found' => 0, 'restored' => 0, 'total' => 0];

            // Exclude a concurrently published newer scene or loaded anchor during the comparison.
            ChatPanelDao::lockRecentWriters($db, $playthrough, $session);
            $total = (int) $row['event_count'];
            foreach (['core_context_event' => "item->'history'->'event_payload'", 'core_history_event' => "item->'history'"] as $table => $json) {
                $written = $db->executeStatement(
                    "INSERT INTO public.{$table} SELECT r.* FROM public.core_event_removal a
                     CROSS JOIN LATERAL jsonb_array_elements(a.game_archive) item
                     CROSS JOIN LATERAL jsonb_populate_record(NULL::public.{$table}, {$json}) r
                     WHERE a.id = ? ON CONFLICT DO NOTHING", [$id]);
                if ((int) $written !== $total) throw new \DomainException('Game history collision');
            }
            $marked = $db->executeStatement(
                "UPDATE public.core_event_removal SET restored_at = clock_timestamp()
                 WHERE id = ? AND game_archive = (".self::GAME_ROWS.")",
                [$id, $row['reader'], $row['receipt'], $row['ids']]);
            if ((int) $marked !== 1) throw new \DomainException('Game history changed');
            return ['found' => 1, 'restored' => $total, 'total' => $total];
        });
    }

    /**
     * Puts the events of one removal back, skipping any rowid in use again, and marks the removal restored. found is 0 when
     * the removal is missing, already restored or expired; restored counts the events written back, of total.
     *
     * @return array{found: int, restored: int, total: int}
     */
    public function restore(int $id): array
    {
        $owner = $this->connection()->fetchAssociative(
            "SELECT game_archive#>>'{0,history,session_id}' AS session_id,
                    game_archive#>>'{0,history,playthrough_id}' AS playthrough_id
             FROM public.core_event_removal WHERE id = ? AND channel = 'game'", [$id]);
        if ($owner) {
            try {
                return $this->restoreGame($id, $owner['session_id'], $owner['playthrough_id']);
            } catch (\DomainException) {
                return ['found' => -1, 'restored' => 0, 'total' => 0];
            }
        }
        $row = $this->connection()->fetchAssociative(
            "WITH target AS (
                 UPDATE public.core_event_removal SET restored_at = clock_timestamp()
                 WHERE id = ? AND channel IN ('web','cli') AND restored_at IS NULL AND created_at >= clock_timestamp() - interval '" . self::KEEP . "'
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

    /** Why a removal cannot be restored: 'missing', 'restored', 'invalidated' or 'expired'; null when it still can. */
    public function refusal(int $id): ?string
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT invalidated_at IS NOT NULL AS invalidated, restored_at IS NOT NULL AS restored, created_at < clock_timestamp() - interval '" . self::KEEP . "' AS expired
             FROM public.core_event_removal WHERE id = ?",
            [$id]
        );
        if ($row === false) {
            return 'missing';
        }

        if ($row['invalidated']) return 'invalidated';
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
        // Bound the game checks before expanding archives (at most 100 pairs each). Keep ordinary
        // deletes independently visible even when the newest game batches have gone stale.
        $limit = max(1, $limit);
        $keep = self::KEEP;
        // Substitute fixed column expressions only. Archive values stay inside the query.
        $owner = strtr(ChatPanelDao::RECENT_OWNER, [
            ':save_id' => "(a.first_pair#>>'{history,playthrough_id}')",
            ':owner_id' => "(a.first_pair#>>'{history,session_id}')",
        ]);
        $rows = $this->connection()->fetchAllAssociative(<<<SQL
            WITH candidates AS MATERIALIZED (
                (SELECT id, created_at, channel, event_count, restored_at, event_rows, game_archive, NULL::jsonb AS first_pair
                 FROM public.core_event_removal WHERE channel IN ('web','cli')
                    AND invalidated_at IS NULL AND created_at >= statement_timestamp() - interval '{$keep}'
                    ORDER BY id DESC LIMIT {$limit})
                UNION ALL
                (SELECT id, created_at, channel, event_count, restored_at, event_rows, game_archive, game_archive->0 AS first_pair
                 FROM public.core_event_removal WHERE channel = 'game'
                    AND invalidated_at IS NULL AND created_at >= statement_timestamp() - interval '{$keep}'
                    ORDER BY id DESC LIMIT {$limit})
            )
            SELECT id, created_at, channel, event_count, restored_at,
                CASE WHEN channel = 'game' AND restored_at IS NOT NULL THEN '[]'::jsonb ELSE
                    (SELECT jsonb_agg(jsonb_build_object('rowid', e->'rowid', 'type', e->>'type', 'text', left(e->>'data', 160)) ORDER BY n)
                     FROM jsonb_array_elements(coalesce(game_archive, event_rows)) WITH ORDINALITY AS t(item, n)
                     CROSS JOIN LATERAL (SELECT CASE WHEN channel = 'game' THEN item#>'{history,event_payload}' ELSE item END AS e) preview_row
                     WHERE n <= 3) END AS preview
            FROM candidates a
            WHERE channel <> 'game' OR restored_at IS NOT NULL OR (
                (SELECT count(*) FROM pg_trigger WHERE tgname = 'synth_recent_history_writer'
                    AND tgrelid IN ('public.core_history_event'::regclass, 'public.core_runtime_context'::regclass, 'public.core_runtime_session'::regclass)
                    AND tgtype = 31 AND tgqual IS NULL AND tgattr = ''::int2vector
                    AND tgenabled IN ('O','A') AND tgfoid = to_regprocedure('public.synth_recent_history_writer()')
                    AND current_setting('transaction_isolation') = 'read committed'
                    AND current_setting('session_replication_role') = 'origin') = 3
                AND NOT EXISTS (
                    SELECT 1 FROM public.core_runtime_context c
                    WHERE c.playthrough_id = a.first_pair#>>'{history,playthrough_id}'
                      AND ((c.session_id = a.first_pair#>>'{history,session_id}'
                            AND c.generation = (a.first_pair#>>'{history,generation}')::bigint
                            AND c.snapshot_sequence > (a.first_pair#>>'{reader}')::bigint)
                        OR (c.context_payload#>>'{loaded_context,session_id}' = a.first_pair#>>'{history,session_id}'
                            AND c.context_payload#>>'{loaded_context,generation}' = a.first_pair#>>'{history,generation}'))
                )
                AND EXISTS ({$owner})
                AND CASE WHEN event_count BETWEEN 1 AND 100 AND event_count = (
                    SELECT count(DISTINCT pair#>'{history,id}') FROM jsonb_array_elements(a.game_archive) pair
                    HAVING count(DISTINCT pair#>'{history,eventlog_rowid}') = a.event_count
                )
                THEN event_count = (
                    SELECT count(*) FROM jsonb_array_elements(a.game_archive) item
                    CROSS JOIN LATERAL jsonb_populate_record(NULL::public.core_history_event, item->'history') h
                    JOIN public.core_runtime_session s ON s.session_id = h.session_id AND s.active_generation = h.generation
                        AND s.playthrough_id = h.playthrough_id AND s.state = 'active' AND s.active_turn_id IS NULL
                    JOIN public.core_runtime_context reader ON reader.session_id = h.session_id AND reader.generation = h.generation
                        AND reader.playthrough_id = h.playthrough_id
                    JOIN public.core_runtime_context origin ON origin.session_id = h.session_id AND origin.generation = h.generation
                        AND origin.playthrough_id = h.playthrough_id AND origin.snapshot_sequence = h.context_sequence
                    JOIN public.core_actor_identity pc ON pc.id = origin.player_identity_id
                    JOIN public.core_actor_identity npc ON npc.id = origin.target_identity_id
                    JOIN public.core_protocol_event receipt ON receipt.session_id = h.session_id AND receipt.generation = h.generation
                        AND receipt.request_id = a.first_pair#>>'{receipt}' AND receipt.event_type = 'context'
                    JOIN public.core_request_execution ack ON ack.session_id = h.session_id AND ack.request_id = receipt.request_id
                        AND ack.state = 'complete' AND ack.request_sha256 = receipt.event_sha256
                    JOIN public.core_protocol_event ingress ON ingress.session_id = h.session_id AND ingress.request_id = h.request_id
                    JOIN public.core_request_execution execution ON execution.session_id = h.session_id AND execution.request_id = h.request_id
                        AND execution.state = 'complete' AND execution.request_sha256 = ingress.event_sha256
                    WHERE reader.snapshot_sequence = (a.first_pair#>>'{reader}')::bigint
                      AND item->'reader' = a.first_pair#>'{reader}' AND item->'receipt' = a.first_pair#>'{receipt}'
                      AND item->'versions' = jsonb_build_array(s.xmin, reader.xmin, origin.xmin, pc.xmin, npc.xmin,
                          receipt.xmin, ack.xmin, ingress.xmin, execution.xmin)
                      AND item->'player' = to_jsonb(pc.id) AND item->'target' = to_jsonb(npc.id)
                      AND h.session_id = a.first_pair#>>'{history,session_id}'
                      AND h.playthrough_id = a.first_pair#>>'{history,playthrough_id}'
                      AND NOT EXISTS (SELECT 1 FROM public.core_context_event e WHERE e.rowid = h.eventlog_rowid)
                      AND NOT EXISTS (SELECT 1 FROM public.core_history_event x WHERE x.id = h.id OR x.eventlog_rowid = h.eventlog_rowid)
                ) ELSE false END
            )
            ORDER BY id DESC LIMIT {$limit}
            SQL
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

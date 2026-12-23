<?php

// Reads and writes core_npc_task, the commitments NPCs took on in conversation or an author gave them (managers/NpcTaskManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/**
 * One NPC's tasks in one playthrough: added open, closed once (done, failed, dropped or expired). Every read and write is
 * scoped to the placed NPC (playthrough, form id and origin plugin, the plugin compared case-insensitively), and the open
 * reads are projected to the current game time: a task created later or already past its deadline is not open now.
 */
final class NpcTaskDao
{
    use UsesEntityManager;

    private const COLUMNS = 'id, kind, task_text, state, source, created_gamets, due_gamets, resolved_gamets';

    private const OWNER = 'playthrough_id = ? AND npc_form_id = ? AND lower(npc_plugin) = lower(?)';

    /** The NPC's tasks open at $gamets, oldest first, at most $limit, each with its row version. @return list<array<string, mixed>> */
    public function open(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ', xmin::text AS version FROM public.core_npc_task
             WHERE ' . self::OWNER . " AND state = 'open' AND created_gamets <= ? AND (due_gamets IS NULL OR due_gamets > ?)
             ORDER BY id LIMIT " . max(1, $limit),
            [$playthroughId, $npcFormId, $npcPlugin, $gamets, $gamets]
        );
    }

    /** The NPC's tasks closed at or before $gamets, newest first, at most $limit. @return list<array<string, mixed>> */
    public function recentlyClosed(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets, int $limit): array
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM public.core_npc_task
             WHERE ' . self::OWNER . " AND state <> 'open' AND resolved_gamets <= ?
             ORDER BY resolved_gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, $npcFormId, $npcPlugin, $gamets]
        );
    }

    /** Adds an open task and returns its id. */
    public function add(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $kind,
        string $text, int $gamets, ?int $dueGamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => (int) $this->connection()->fetchOne(
                'INSERT INTO public.core_npc_task
                    (playthrough_id, npc_form_id, npc_plugin, npc_name, kind, task_text, created_gamets, due_gamets)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $gamets, $dueGamets]
            ));
    }

    /**
     * Closes exactly the offered row: still open at $gamets, owned by this NPC and unchanged since it was read ($version
     * is its xmin). False when anything differs; no other row is ever tried in its place.
     */
    public function close(string $playthroughId, string $npcFormId, string $npcPlugin, int $id, string $version, string $state,
        int $gamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'UPDATE public.core_npc_task SET state = ?, resolved_gamets = ?, resolved_at = now()
                 WHERE id = ? AND ' . self::OWNER . " AND state = 'open' AND xmin::text = ?
                   AND created_gamets <= ? AND (due_gamets IS NULL OR due_gamets > ?)",
                [$state, $gamets, $id, $playthroughId, $npcFormId, $npcPlugin, $version, $gamets, $gamets]
            ) === 1);
    }

    /** Expires the NPC's open tasks whose deadline passed by $gamets and returns them. @return list<array<string, mixed>> */
    public function expire(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets): array
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->rows(
                "UPDATE public.core_npc_task SET state = 'expired', resolved_gamets = due_gamets, resolved_at = now()
                 WHERE " . self::OWNER . " AND state = 'open' AND due_gamets IS NOT NULL AND due_gamets <= ?
                 RETURNING " . self::COLUMNS,
                [$playthroughId, $npcFormId, $npcPlugin, $gamets]
            ));
    }

    /**
     * The NPC editor's Tasks tab: every open task (oldest first) and the $closedLimit newest closed ones, whatever the game
     * time, each with its row version (the edit API's revision). @return list<array<string, mixed>>
     */
    public function forEditor(string $playthroughId, string $npcFormId, string $npcPlugin, int $closedLimit): array
    {
        return array_merge(
            $this->rows('SELECT ' . self::COLUMNS . ', xmin::text AS version FROM public.core_npc_task
                 WHERE ' . self::OWNER . " AND state = 'open' ORDER BY id", [$playthroughId, $npcFormId, $npcPlugin]),
            $this->rows('SELECT ' . self::COLUMNS . ', xmin::text AS version FROM public.core_npc_task
                 WHERE ' . self::OWNER . " AND state <> 'open' ORDER BY resolved_at DESC, id DESC LIMIT " . max(1, $closedLimit),
                [$playthroughId, $npcFormId, $npcPlugin])
        );
    }

    /**
     * Takes the placed NPC's task lock for the rest of the caller's transaction, so an author's assignment and the NPC's own
     * Create_Task count the open tasks one at a time and share the cap.
     */
    public function lockOwner(string $playthroughId, string $npcFormId, string $npcPlugin): void
    {
        $this->connection()->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))',
            ['core_npc_task|' . $playthroughId . '|' . $npcFormId . '|' . strtolower($npcPlugin)]);
    }

    /**
     * Adds an author's open task under the NPC's task lock unless it already carries $cap tasks open and not past their
     * deadline at $gamets; returns the new id, or null when full. created_gamets is 0, so loading an earlier save of the
     * playthrough keeps showing it (open() hides tasks created after the loaded game time).
     */
    public function assign(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $kind,
        string $text, int $gamets, ?int $dueGamets, int $cap): ?int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, function () use (
            $playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $gamets,
            $dueGamets, $cap
        ): ?int {
            $this->lockOwner($playthroughId, $npcFormId, $npcPlugin);
            $open = (int) $this->connection()->fetchOne('SELECT count(*) FROM public.core_npc_task WHERE ' . self::OWNER
                . " AND state = 'open' AND (due_gamets IS NULL OR due_gamets > ?)", [$playthroughId, $npcFormId, $npcPlugin, $gamets]);
            if ($open >= $cap) {
                return null;
            }

            return (int) $this->connection()->fetchOne(
                "INSERT INTO public.core_npc_task
                    (playthrough_id, npc_form_id, npc_plugin, npc_name, kind, task_text, source, created_gamets, due_gamets)
                 VALUES (?, ?, ?, ?, ?, ?, 'author', 0, ?) RETURNING id",
                [$playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $dueGamets]
            );
        });
    }

    /**
     * Rewrites the kind, text and deadline of exactly the open row at $version (its xmin). False when the row changed,
     * closed, is another NPC's, or the deadline would not fall after its creation.
     */
    public function edit(string $playthroughId, string $npcFormId, string $npcPlugin, int $id, string $version, string $kind,
        string $text, ?int $dueGamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'UPDATE public.core_npc_task SET kind = ?, task_text = ?, due_gamets = ?
                 WHERE id = ? AND ' . self::OWNER . " AND state = 'open' AND xmin::text = ?
                   AND (?::bigint IS NULL OR ?::bigint > created_gamets)",
                [$kind, $text, $dueGamets, $id, $playthroughId, $npcFormId, $npcPlugin, $version, $dueGamets, $dueGamets]
            ) === 1);
    }

    /** An author closes exactly the open row at $version as $state (done or dropped) at $gamets; false when it changed. */
    public function settle(string $playthroughId, string $npcFormId, string $npcPlugin, int $id, string $version, string $state,
        int $gamets): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'UPDATE public.core_npc_task SET state = ?, resolved_gamets = ?, resolved_at = now()
                 WHERE id = ? AND ' . self::OWNER . " AND state = 'open' AND xmin::text = ?",
                [$state, $gamets, $id, $playthroughId, $npcFormId, $npcPlugin, $version]
            ) === 1);
    }

    /**
     * Runs $work in one transaction (the caller's when one is open) after taking the session's advisory lock, the one claim,
     * cancellation, supersession and outcome share, so $work can recheck the request's owner and write before they move on.
     */
    public function underSessionLock(string $sessionId, \Closure $work): mixed
    {
        $db = $this->connection();
        $active = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();
        // The same key as RequestExecutionDao::lockSessionForOutcome, taken on this DAO's own connection.
        $locked = static function () use ($db, $sessionId, $work): mixed {
            $db->fetchOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$sessionId]);

            return $work();
        };

        return $active ? $locked() : $this->inTransaction($locked);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'text' => (string) $row['task_text'],
            'state' => (string) $row['state'],
            'source' => (string) $row['source'],
            'created_gamets' => (int) $row['created_gamets'],
            'due_gamets' => $row['due_gamets'] === null ? null : (int) $row['due_gamets'],
            'resolved_gamets' => $row['resolved_gamets'] === null ? null : (int) $row['resolved_gamets'],
        ] + (isset($row['version']) ? ['version' => (string) $row['version']] : []), $this->connection()->fetchAllAssociative($sql, $params));
    }
}

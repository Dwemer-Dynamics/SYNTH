<?php

// Reads and writes core_npc_task, the commitments NPCs took on in conversation (managers/NpcTaskManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** One NPC's tasks in one playthrough: added open, closed once (done, failed, dropped or expired). */
final class NpcTaskDao
{
    use UsesEntityManager;

    private const COLUMNS = 'id, kind, task_text, state, created_gamets, due_gamets, resolved_gamets';

    /** The NPC's open tasks, oldest first, at most $limit. @return list<array<string, mixed>> */
    public function open(string $playthroughId, string $npcFormId, int $limit): array
    {
        return $this->rows(
            "SELECT " . self::COLUMNS . " FROM public.core_npc_task
             WHERE playthrough_id = ? AND npc_form_id = ? AND state = 'open'
             ORDER BY id LIMIT " . max(1, $limit),
            [$playthroughId, $npcFormId]
        );
    }

    /** The NPC's tasks closed at or before $gamets, newest first, at most $limit. @return list<array<string, mixed>> */
    public function recentlyClosed(string $playthroughId, string $npcFormId, int $gamets, int $limit): array
    {
        return $this->rows(
            "SELECT " . self::COLUMNS . " FROM public.core_npc_task
             WHERE playthrough_id = ? AND npc_form_id = ? AND state <> 'open' AND resolved_gamets <= ?
             ORDER BY resolved_gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, $npcFormId, $gamets]
        );
    }

    /** Adds an open task and returns its id. */
    public function add(string $playthroughId, string $npcFormId, string $npcPlugin, string $npcName, string $kind,
        string $text, int $gamets, ?int $dueGamets): int
    {
        return (int) $this->connection()->fetchOne(
            'INSERT INTO public.core_npc_task
                (playthrough_id, npc_form_id, npc_plugin, npc_name, kind, task_text, created_gamets, due_gamets)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$playthroughId, $npcFormId, $npcPlugin, $npcName, $kind, $text, $gamets, $dueGamets]
        );
    }

    /** Closes one open task of this NPC; false when it was not open. */
    public function close(string $playthroughId, string $npcFormId, int $id, string $state, int $gamets): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_npc_task SET state = ?, resolved_gamets = ?, resolved_at = now()
             WHERE id = ? AND playthrough_id = ? AND npc_form_id = ? AND state = 'open'",
            [$state, $gamets, $id, $playthroughId, $npcFormId]
        ) > 0;
    }

    /** Expires the NPC's open tasks whose deadline passed by $gamets and returns them. @return list<array<string, mixed>> */
    public function expire(string $playthroughId, string $npcFormId, int $gamets): array
    {
        return $this->rows(
            "UPDATE public.core_npc_task SET state = 'expired', resolved_gamets = due_gamets, resolved_at = now()
             WHERE playthrough_id = ? AND npc_form_id = ? AND state = 'open' AND due_gamets IS NOT NULL AND due_gamets <= ?
             RETURNING " . self::COLUMNS,
            [$playthroughId, $npcFormId, $gamets]
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'text' => (string) $row['task_text'],
            'state' => (string) $row['state'],
            'created_gamets' => (int) $row['created_gamets'],
            'due_gamets' => $row['due_gamets'] === null ? null : (int) $row['due_gamets'],
            'resolved_gamets' => $row['resolved_gamets'] === null ? null : (int) $row['resolved_gamets'],
        ], $this->connection()->fetchAllAssociative($sql, $params));
    }
}

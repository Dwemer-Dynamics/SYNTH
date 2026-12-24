<?php

// Reads and writes core_quest_witness, the quest steps each companion witnessed (managers/QuestManager/QuestMilestones).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/**
 * Stores each witnessed quest step once per playthrough and companion, lists one companion's recent steps and forgets
 * the steps a reloaded earlier save never reached. Writes run inside context admission's own transaction (the caller
 * holds it), so they open none.
 */
final class QuestWitnessDao
{
    use UsesEntityManager;

    /**
     * Stores the rows a playthrough does not hold yet and returns how many were new. A row already held keeps its first
     * game time, name and objective.
     *
     * @param list<array{quest_plugin: string, quest_form_id: string, quest_name: string, objective_text: ?string, kind: string, stage: int, failed: bool, actor_form_id: string, actor_origin_plugin: string}> $rows
     */
    public function record(string $playthroughId, string $sessionId, int $gamets, array $rows): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, function () use (
            $playthroughId, $sessionId, $gamets, $rows
        ): int {
            $inserted = 0;
            foreach ($rows as $row) {
                $inserted += $this->connection()->executeStatement(
                    'INSERT INTO public.core_quest_witness
                        (playthrough_id, session_id, quest_plugin, quest_form_id, kind, stage, failed, quest_name, objective_text,
                         actor_form_id, actor_origin_plugin, gamets)
                     VALUES (?, ?, ?, ?, ?, ?, CAST(? AS boolean), ?, ?, ?, ?, ?)
                     ON CONFLICT (playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage, upper(actor_form_id),
                                  lower(actor_origin_plugin)) DO NOTHING',
                    [$playthroughId, $sessionId, $row['quest_plugin'], $row['quest_form_id'], $row['kind'], $row['stage'],
                     $row['failed'] ? 'true' : 'false', $row['quest_name'], $row['objective_text'], $row['actor_form_id'],
                     $row['actor_origin_plugin'], $gamets]
                );
            }

            return $inserted;
        });
    }

    /**
     * The newest steps one companion witnessed at or before $gamets (every step when $gamets is 0), newest first, at most
     * $limit.
     *
     * @return list<array{quest_name: string, objective_text: ?string, kind: string, stage: int, failed: bool, gamets: int}>
     */
    public function recent(string $playthroughId, string $actorFormId, string $actorPlugin, int $gamets, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT quest_name, objective_text, kind, stage, failed, gamets FROM public.core_quest_witness
             WHERE playthrough_id = ? AND upper(actor_form_id) = upper(?) AND lower(actor_origin_plugin) = lower(?)
               AND (CAST(? AS bigint) = 0 OR gamets <= ?)
             ORDER BY gamets DESC, id DESC LIMIT ' . max(1, $limit),
            [$playthroughId, $actorFormId, $actorPlugin, $gamets, $gamets]
        );

        return array_map(static fn (array $row): array => [
            'quest_name' => (string) $row['quest_name'],
            'objective_text' => $row['objective_text'] === null ? null : (string) $row['objective_text'],
            'kind' => (string) $row['kind'],
            'stage' => (int) $row['stage'],
            'failed' => in_array($row['failed'], [true, 't', '1', 1], true),
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }

    /** Removes the steps of a playthrough witnessed after $gamets; returns how many. */
    public function forgetAfter(string $playthroughId, int $gamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            fn () => $this->connection()->executeStatement(
                'DELETE FROM public.core_quest_witness WHERE playthrough_id = ? AND gamets > ?',
                [$playthroughId, $gamets]
            ));
    }
}

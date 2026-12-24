<?php

// Reads and writes core_quest_milestone, the quest steps a playthrough reached (managers/QuestManager/QuestMilestones).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Stores each quest step once per playthrough and lists the recent ones. */
final class QuestMilestoneDao
{
    use UsesEntityManager;

    /**
     * Stores the steps a playthrough does not hold yet and returns how many were new. A step already held keeps its
     * first game time and name.
     *
     * @param list<array{quest_plugin: string, quest_form_id: string, quest_name: string, kind: string, stage: int, failed: bool}> $steps
     */
    public function record(string $playthroughId, string $sessionId, string $source, int $gamets, array $steps): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId, function () use (
            $playthroughId, $sessionId, $source, $gamets, $steps
        ): int {
            $inserted = 0;
            foreach ($steps as $step) {
                $inserted += $this->connection()->executeStatement(
                    'INSERT INTO public.core_quest_milestone
                        (playthrough_id, session_id, quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets)
                     VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS boolean), ?, ?)
                     ON CONFLICT (playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage) DO NOTHING',
                    [$playthroughId, $sessionId, $step['quest_plugin'], $step['quest_form_id'], $step['quest_name'], $step['kind'],
                     $step['stage'], $step['failed'] ? 'true' : 'false', $source, $gamets]
                );
            }

            return $inserted;
        });
    }

    /**
     * The newest steps of a playthrough reached at or before $gamets (every step when $gamets is 0), newest first, at
     * most $limit.
     *
     * @return list<array{quest_plugin: string, quest_form_id: string, quest_name: string, kind: string, stage: int, failed: bool, gamets: int}>
     */
    public function recent(string $playthroughId, int $gamets, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT quest_plugin, quest_form_id, quest_name, kind, stage, failed, gamets FROM public.core_quest_milestone
             WHERE playthrough_id = ? AND (CAST(? AS bigint) = 0 OR gamets <= ?) AND quest_name NOT LIKE 'actor_death:%'
             ORDER BY gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, $gamets, $gamets]
        );

        return array_map(static fn (array $row): array => [
            'quest_plugin' => (string) $row['quest_plugin'],
            'quest_form_id' => (string) $row['quest_form_id'],
            'quest_name' => (string) $row['quest_name'],
            'kind' => (string) $row['kind'],
            'stage' => (int) $row['stage'],
            'failed' => (bool) $row['failed'],
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }

    /**
     * The stages a playthrough set at or before $gamets (every one when $gamets is 0), newest first, at most $limit:
     * what the quest-stage rules key on.
     *
     * @return list<array{quest_plugin: string, quest_form_id: string, stage: int, gamets: int}>
     */
    public function reachedStages(string $playthroughId, int $gamets, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT quest_plugin, quest_form_id, stage, gamets FROM public.core_quest_milestone
             WHERE playthrough_id = ? AND kind = 'stage' AND (CAST(? AS bigint) = 0 OR gamets <= ?)
             ORDER BY gamets DESC, id DESC LIMIT " . max(1, $limit),
            [$playthroughId, $gamets, $gamets]
        );

        return array_map(static fn (array $row): array => [
            'quest_plugin' => (string) $row['quest_plugin'],
            'quest_form_id' => (string) $row['quest_form_id'],
            'stage' => (int) $row['stage'],
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }
}

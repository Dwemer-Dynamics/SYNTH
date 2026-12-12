<?php

// Reads and writes core_bgl_position, the raw position samples of Background Life NPCs (managers/BglManager).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Position samples per NPC and playthrough, newest last, a bounded number each. */
final class BglPositionDao
{
    use UsesEntityManager;

    private const FORMS = ['cell', 'worldspace', 'location'];

    /**
     * Stores one checked sample (BglTracker::sample()) and keeps only the NPC's newest $keep samples.
     *
     * @param array<string, mixed> $sample
     */
    public function add(string $playthroughId, string $npcFormId, int $gamets, array $sample, int $keep): void
    {
        $columns = ['playthrough_id', 'npc_form_id', 'gamets', 'loaded', 'interior', 'dead', 'x', 'y', 'z'];
        $values = [$playthroughId, $npcFormId, $gamets, $sample['loaded'] ? 't' : 'f', $sample['interior'] ? 't' : 'f',
            $sample['dead'] ? 't' : 'f', $sample['x'], $sample['y'], $sample['z']];
        foreach (self::FORMS as $form) {
            foreach (['form_id', 'plugin', 'name'] as $part) {
                $columns[] = "{$form}_{$part}";
                $values[] = $sample[$form][$part] ?? null;
            }
        }
        $connection = $this->connection();
        $connection->transactional(static function () use ($connection, $columns, $values, $playthroughId, $npcFormId, $keep): void {
            $connection->executeStatement(
                'INSERT INTO public.core_bgl_position (' . implode(', ', $columns) . ') VALUES ('
                    . implode(', ', array_fill(0, count($columns), '?')) . ')',
                $values
            );
            $connection->executeStatement(
                'DELETE FROM public.core_bgl_position WHERE playthrough_id = ? AND npc_form_id = ? AND id < (
                    SELECT id FROM public.core_bgl_position WHERE playthrough_id = ? AND npc_form_id = ?
                     ORDER BY id DESC OFFSET ' . max(0, $keep - 1) . ' LIMIT 1)',
                [$playthroughId, $npcFormId, $playthroughId, $npcFormId]
            );
        });
    }
}

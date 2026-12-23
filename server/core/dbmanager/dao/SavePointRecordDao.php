<?php

// Writes core_save_point. Named apart from SavepointDao (database savepoints): the two would share a file name on Windows.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Records the moments at which the player saved. */
final class SavePointRecordDao
{
    use UsesEntityManager;

    /**
     * Records a save at the game time of the load's newest context. The save signal carries no time of its own, so a load
     * without a context records nothing. Later points stay: an older save hides later history here, it does not remove it.
     */
    public function record(string $playthroughId, string $sessionId, int $generation): bool
    {
        return (int) $this->connection()->executeStatement(<<<'SQL'
            INSERT INTO public.core_save_point (playthrough_id, gamets, session_id, generation)
            SELECT playthrough_id, CAST(ticks AS bigint), session_id, generation
            FROM (
                SELECT playthrough_id, session_id, generation, context_payload->'world'->>'game_time_ticks' AS ticks
                FROM public.core_runtime_context
                WHERE session_id = ? AND generation = ? AND playthrough_id = ?
                ORDER BY snapshot_sequence DESC LIMIT 1
            ) newest
            WHERE ticks ~ '^[0-9]{1,18}$'
            ON CONFLICT (playthrough_id, gamets) DO UPDATE SET
                created_at = now(), session_id = EXCLUDED.session_id, generation = EXCLUDED.generation
            SQL, [$sessionId, $generation, $playthroughId]) === 1;
    }
}

<?php

// Reads saved profiles and inactive runtime counts. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractPlaythroughProfile;

/** Reads legacy profiles and runtime scopes independently. */
final class PlaythroughProfileDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $id): ?AbstractPlaythroughProfile
    {
        return $this->fresh()->find(AbstractPlaythroughProfile::class, $id);
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractPlaythroughProfile> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractPlaythroughProfile::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /** Rows for the playthrough manager, most recent game time first. @return list<array<string, mixed>> */
    public function managerRows(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT id, name, created_at, size_bytes, storage_type, schema_name, notes, is_active, player_name, game, eventlog_count, worldknowledge_count, last_gamets FROM public.core_playthrough_profile ORDER BY COALESCE(last_gamets,0) DESC, created_at DESC');
    }

    /** Runtime bindings are independent of legacy profile ids. A single snapshot covers eligibility and counts. */
    public function inactiveImpact(?string $id, string $after): ?array
    {
        $db = $this->connection();
        if ($id === null) {
            $ids = $db->fetchFirstColumn(
                "SELECT playthrough_id FROM public.core_runtime_session
                 WHERE playthrough_id > ?
                 GROUP BY playthrough_id HAVING bool_and(state IN ('halted', 'expired'))
                 ORDER BY playthrough_id LIMIT 51", [$after]);
            return ['ids' => array_slice($ids, 0, 50), 'more' => count($ids) > 50];
        }

        // Exact row tags only. Never infer ownership from a mutable session binding or a shared character.
        $row = $db->fetchAssociative(<<<'SQL'
            SELECT
                (SELECT count(*) FROM public.core_runtime_session WHERE playthrough_id = eligible.playthrough_id) AS runtime_session,
                (SELECT count(*) FROM public.core_runtime_context WHERE playthrough_id = eligible.playthrough_id) AS runtime_context,
                (SELECT count(*) FROM public.core_actor_identity WHERE playthrough_id = eligible.playthrough_id) AS actor_identity,
                (SELECT count(*) FROM public.core_npc WHERE scope_playthrough_id = eligible.playthrough_id) AS npc,
                (SELECT count(*) FROM public.core_npc_history WHERE scope_playthrough_id = eligible.playthrough_id) AS npc_history,
                (SELECT count(*) FROM public.core_npc_runtime_actor WHERE playthrough_id = eligible.playthrough_id) AS npc_runtime_actor,
                (SELECT count(*) FROM public.core_npc_schedule WHERE playthrough_id = eligible.playthrough_id) AS npc_schedule,
                (SELECT count(*) FROM public.core_npc_place WHERE playthrough_id = eligible.playthrough_id) AS npc_place,
                (SELECT count(*) FROM public.core_npc_task WHERE playthrough_id = eligible.playthrough_id) AS npc_task,
                (SELECT count(*) FROM public.core_relationship_config WHERE playthrough_id = eligible.playthrough_id) AS relationship_config,
                (SELECT count(*) FROM public.core_ai_quest WHERE playthrough_id = eligible.playthrough_id) AS ai_quest,
                (SELECT count(*) FROM public.core_ai_quest_activation WHERE playthrough_id = eligible.playthrough_id) AS ai_quest_activation,
                (SELECT count(*) FROM public.core_quest_milestone WHERE playthrough_id = eligible.playthrough_id) AS quest_milestone,
                (SELECT count(*) FROM public.core_location_state WHERE playthrough_id = eligible.playthrough_id) AS location_state,
                (SELECT count(*) FROM public.core_bgl_enrollment WHERE playthrough_id = eligible.playthrough_id) AS bgl_enrollment,
                (SELECT count(*) FROM public.core_bgl_position WHERE playthrough_id = eligible.playthrough_id) AS bgl_position,
                (SELECT count(*) FROM public.core_bgl_npc_rule WHERE playthrough_id = eligible.playthrough_id) AS bgl_npc_rule,
                (SELECT count(*) FROM public.core_worldknowledge_fact WHERE playthrough_id = eligible.playthrough_id) AS worldknowledge_fact,
                (SELECT count(*) FROM public.core_worldknowledge_acquaintance WHERE playthrough_id = eligible.playthrough_id) AS worldknowledge_acquaintance,
                (SELECT count(*) FROM public.core_plugin_manifest_revision WHERE playthrough_id = eligible.playthrough_id) AS plugin_manifest_revision,
                (SELECT count(*) FROM public.core_song WHERE playthrough_id = eligible.playthrough_id) AS song,
                (SELECT count(*) FROM public.core_save_point WHERE playthrough_id = eligible.playthrough_id) AS save_point
            FROM (
                SELECT playthrough_id FROM public.core_runtime_session WHERE playthrough_id = ?
                GROUP BY playthrough_id HAVING bool_and(state IN ('halted', 'expired'))
            ) eligible
            SQL, [$id]);

        if ($row === false) {
            return null;
        }
        $counts = array_map('intval', $row);

        // The delete confirms exactly these counts: it refuses when the digest it is sent no longer matches.
        return ['id' => $id, 'counts' => $counts, 'digest' => hash('sha256', json_encode([$id, $counts], JSON_THROW_ON_ERROR))];
    }
}

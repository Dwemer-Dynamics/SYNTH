<?php

// Reads saved profiles and inactive runtime counts. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractPlaythroughProfile;

/** Reads legacy profiles and runtime scopes independently. */
final class PlaythroughProfileDao
{
    use UsesEntityManager;

    public const SAVE_NAME_SCOPE = 'save_name';
    public const GAMETS_PER_DAY = 10_000_000;
    public const SAVE_NAME_MAX_LENGTH = 80;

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

    /**
     * Builds SaveLabel fields for one playthrough: save_name, else character_name, else "New game".
     *
     * @return array{label: string, label_detail: string, short_id: string}
     */
    public static function buildSaveLabel(string $playthroughId, ?string $saveName, ?string $characterName, ?int $lastGamets): array
    {
        $custom = trim((string) ($saveName ?? ''));
        $character = trim((string) ($characterName ?? ''));
        $label = $custom !== '' ? $custom : ($character !== '' ? $character : 'New game');
        $parts = [];
        if ($custom !== '' && $character !== '') {
            $parts[] = $character;
        }
        if ($lastGamets !== null && $lastGamets >= 0) {
            $parts[] = 'Day ' . (intdiv($lastGamets, self::GAMETS_PER_DAY) + 1);
        }

        return [
            'label' => $label,
            'label_detail' => implode(' · ', $parts),
            'short_id' => substr($playthroughId, 0, 8),
        ];
    }

    /**
     * Friendly save labels keyed by playthrough_id, combining runtime sessions, saved profiles and custom names.
     *
     * @return array<string, array<string, mixed>>
     */
    public function saveLabels(): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            WITH runtime AS (
                SELECT s.playthrough_id,
                       bool_or(s.state = 'active') AS active,
                       max(s.updated_at) AS last_played_at,
                       (SELECT max(sp.gamets) FROM public.core_save_point sp WHERE sp.playthrough_id = s.playthrough_id) AS save_gamets,
                       (SELECT max(CASE WHEN c.context_payload#>>'{world,game_time_ticks}' ~ '^[0-9]{1,18}$'
                           THEN (c.context_payload#>>'{world,game_time_ticks}')::bigint END)
                          FROM public.core_runtime_context c WHERE c.playthrough_id = s.playthrough_id) AS ctx_gamets,
                       (SELECT NULLIF(trim(c.context_payload#>>'{player,name}'), '')
                          FROM public.core_runtime_context c
                         WHERE c.playthrough_id = s.playthrough_id
                           AND NULLIF(trim(c.context_payload#>>'{player,name}'), '') IS NOT NULL
                         ORDER BY c.received_at DESC LIMIT 1) AS ctx_player
                  FROM public.core_runtime_session s
                 WHERE s.playthrough_id <> 'unknown' AND s.playthrough_id NOT LIKE 'unbound:%'
                 GROUP BY s.playthrough_id
            ),
            ids AS (
                SELECT playthrough_id FROM runtime
                UNION
                SELECT name AS playthrough_id FROM public.core_playthrough_profile
            )
            SELECT i.playthrough_id,
                   COALESCE(r.active, p.is_active, false) AS active,
                   COALESCE(r.last_played_at, p.created_at::timestamptz) AS last_played_at,
                   GREATEST(r.save_gamets, r.ctx_gamets, p.last_gamets) AS last_gamets,
                   NULLIF(trim(cfg.config_value), '') AS save_name,
                   COALESCE(NULLIF(trim(p.player_name), ''), r.ctx_player) AS character_name
              FROM ids i
              LEFT JOIN runtime r ON r.playthrough_id = i.playthrough_id
              LEFT JOIN public.core_playthrough_profile p ON p.name = i.playthrough_id
              LEFT JOIN public.core_config_setting cfg ON cfg.scope = ? AND cfg.config_key = i.playthrough_id
             ORDER BY COALESCE(r.last_played_at, p.created_at::timestamptz) DESC NULLS LAST, i.playthrough_id
            SQL, [self::SAVE_NAME_SCOPE]);

        $labels = [];
        foreach ($rows as $row) {
            $id = (string) $row['playthrough_id'];
            $saveName = is_string($row['save_name'] ?? null) && trim($row['save_name']) !== '' ? trim($row['save_name']) : null;
            $characterName = is_string($row['character_name'] ?? null) && trim($row['character_name']) !== '' ? trim($row['character_name']) : null;
            $lastGamets = is_numeric($row['last_gamets'] ?? null) ? (int) $row['last_gamets'] : null;
            $built = self::buildSaveLabel($id, $saveName, $characterName, $lastGamets);
            $labels[$id] = [
                'playthrough_id' => $id,
                'short_id' => $built['short_id'],
                'save_name' => $saveName,
                'character_name' => $characterName,
                'label' => $built['label'],
                'label_detail' => $built['label_detail'],
                'active' => (bool) $row['active'],
                'last_played_at' => $row['last_played_at'] === null ? null : (string) $row['last_played_at'],
                'last_gamets' => $lastGamets,
            ];
        }

        return $labels;
    }

    /**
     * Sets or clears the player's friendly name for a save in core_config_setting (scope = save_name).
     * Returns null when no runtime session or saved profile matches $playthroughId.
     *
     * @return array{playthrough_id: string, save_name: ?string, label: string, label_detail: string}|null
     */
    public function renameSave(string $playthroughId, string $saveName): ?array
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $playthroughId) !== 1
            || $playthroughId === 'unknown' || str_starts_with($playthroughId, 'unbound:')) {
            throw new \InvalidArgumentException('Invalid save ID.');
        }
        $trimmed = trim($saveName);
        if (mb_strlen($trimmed, 'UTF-8') > self::SAVE_NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException('Use at most ' . self::SAVE_NAME_MAX_LENGTH . ' characters for the save name.');
        }
        if ($trimmed !== '' && preg_match('/\p{Cc}/u', $trimmed) === 1) {
            throw new \InvalidArgumentException('Remove control characters from the save name.');
        }

        $db = $this->connection();
        $exists = $db->fetchOne(
            'SELECT 1 WHERE EXISTS (SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = ?)
                OR EXISTS (SELECT 1 FROM public.core_playthrough_profile WHERE name = ?)',
            [$playthroughId, $playthroughId]
        );
        if ($exists === false) {
            return null;
        }
        if ($trimmed === '') {
            $db->executeStatement(
                'DELETE FROM public.core_config_setting WHERE scope = ? AND config_key = ?',
                [self::SAVE_NAME_SCOPE, $playthroughId]
            );
        } else {
            $db->executeStatement(
                'INSERT INTO public.core_config_setting (scope, config_key, config_value, updated_at)
                 VALUES (?, ?, ?, CURRENT_TIMESTAMP)
                 ON CONFLICT (scope, config_key) DO UPDATE SET config_value = EXCLUDED.config_value, updated_at = CURRENT_TIMESTAMP',
                [self::SAVE_NAME_SCOPE, $playthroughId, $trimmed]
            );
        }
        $labels = $this->saveLabels();
        $info = $labels[$playthroughId] ?? self::buildSaveLabel($playthroughId, $trimmed === '' ? null : $trimmed, null, null);

        return [
            'playthrough_id' => $playthroughId,
            'save_name' => $trimmed === '' ? null : $trimmed,
            'label' => $info['label'],
            'label_detail' => $info['label_detail'],
        ];
    }

    /**
     * Per-save metadata for Control Panel > Manage Saves > Delete A Save, inactive saves only.
     *
     * @return list<array<string, mixed>>
     */
    public function deletableSaves(string $after = ''): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            WITH eligible AS (
                SELECT playthrough_id, max(updated_at) AS last_played_at
                  FROM public.core_runtime_session
                 WHERE playthrough_id > :after
                   AND playthrough_id <> 'unknown' AND playthrough_id NOT LIKE 'unbound:%'
                 GROUP BY playthrough_id
                HAVING bool_and(state IN ('halted', 'expired'))
                 ORDER BY playthrough_id LIMIT 50
            )
            SELECT e.playthrough_id,
                   e.last_played_at,
                   NULLIF(trim(cfg.config_value), '') AS save_name,
                   COALESCE(
                       NULLIF(trim(p.player_name), ''),
                       (SELECT NULLIF(trim(c.context_payload#>>'{player,name}'), '')
                          FROM public.core_runtime_context c
                         WHERE c.playthrough_id = e.playthrough_id
                           AND NULLIF(trim(c.context_payload#>>'{player,name}'), '') IS NOT NULL
                         ORDER BY c.received_at DESC LIMIT 1)
                   ) AS character_name,
                   GREATEST(
                       (SELECT max(sp.gamets) FROM public.core_save_point sp WHERE sp.playthrough_id = e.playthrough_id),
                       (SELECT max(CASE WHEN c.context_payload#>>'{world,game_time_ticks}' ~ '^[0-9]{1,18}$'
                           THEN (c.context_payload#>>'{world,game_time_ticks}')::bigint END)
                          FROM public.core_runtime_context c WHERE c.playthrough_id = e.playthrough_id),
                       p.last_gamets
                   ) AS last_gamets,
                   (SELECT count(*) FROM public.core_history_event h WHERE h.playthrough_id = e.playthrough_id) AS events,
                   (SELECT count(*) FROM public.core_memory_batch b
                     WHERE b.playthrough_id = e.playthrough_id
                       AND EXISTS (SELECT 1 FROM public.core_memory_summary ms WHERE ms.batch_id = b.id)) AS memories,
                   (SELECT count(*) FROM public.core_diary_result r
                      JOIN public.core_history_event h ON h.id = r.history_event_id
                     WHERE h.playthrough_id = e.playthrough_id) AS diaries,
                   (SELECT count(*) FROM public.core_save_point sp WHERE sp.playthrough_id = e.playthrough_id) AS save_points
              FROM eligible e
              LEFT JOIN public.core_playthrough_profile p ON p.name = e.playthrough_id
              LEFT JOIN public.core_config_setting cfg ON cfg.scope = :scope AND cfg.config_key = e.playthrough_id
             ORDER BY e.last_played_at DESC NULLS LAST, e.playthrough_id
            SQL, ['after' => $after, 'scope' => self::SAVE_NAME_SCOPE]);

        $saves = [];
        foreach ($rows as $row) {
            $id = (string) $row['playthrough_id'];
            $saveName = is_string($row['save_name'] ?? null) && trim($row['save_name']) !== '' ? trim($row['save_name']) : null;
            $characterName = is_string($row['character_name'] ?? null) && trim($row['character_name']) !== '' ? trim($row['character_name']) : null;
            $lastGamets = is_numeric($row['last_gamets'] ?? null) ? (int) $row['last_gamets'] : null;
            $events = (int) $row['events'];
            $memories = (int) $row['memories'];
            $diaries = (int) $row['diaries'];
            $savePoints = (int) $row['save_points'];
            $built = self::buildSaveLabel($id, $saveName, $characterName, $lastGamets);
            $saves[] = [
                'playthrough_id' => $id,
                'short_id' => $built['short_id'],
                'save_name' => $saveName,
                'character_name' => $characterName,
                'label' => $built['label'],
                'label_detail' => $built['label_detail'],
                'last_played_at' => $row['last_played_at'] === null ? null : (string) $row['last_played_at'],
                'last_gamets' => $lastGamets,
                'events' => $events,
                'memories' => $memories,
                'diaries' => $diaries,
                'save_points' => $savePoints,
                'empty' => $savePoints === 0 && $events < 5,
            ];
        }

        return $saves;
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
            return [
                'ids' => array_slice($ids, 0, 50),
                'more' => count($ids) > 50,
                'saves' => $this->deletableSaves($after),
            ];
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

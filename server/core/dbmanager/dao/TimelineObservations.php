<?php

// Capture only playthrough-owned observations, never the entire editable NPC profile.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

trait TimelineObservations {
    private const OBSERVED = [
        'worldknowledge_acquaintance', 'worldknowledge_fact', 'worldknowledge_rumor_scan',
        'worldknowledge_death_tally', 'bgl_position', 'npc_runtime_actor',
    ];

    // The actor owns the observed base identity. The NPC's editable base reference stays shared.
    private const FACTIONS = [
        'actor_identity' => ['metadata', '{factions,faction_observation,faction_completeness,base_identity}'],
        'npc' => ['extended_data', '{factions,faction_observation,faction_completeness}'],
    ];

    /** Hold the same locks through review or through the final post-switch readback. */
    private function observations(string $source): array {
        $db = $this->connection();
        $tables = 'public.core_' . implode(', public.core_', self::OBSERVED);
        $db->executeStatement("LOCK TABLE $tables, public.core_actor_identity, public.core_npc
            IN SHARE ROW EXCLUSIVE MODE NOWAIT");
        $names = '{core_' . implode(',core_', self::OBSERVED) . '}';
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_constraint c JOIN pg_class t ON t.oid = c.confrelid
            WHERE t.relnamespace = 'public'::regnamespace AND t.relname = ANY(CAST(? AS text[]))
            UNION ALL SELECT 1 FROM public.core_npc_runtime_actor r
                JOIN public.core_npc n ON n.id = r.character_id
                LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                WHERE r.playthrough_id = ? AND (n.scope_playthrough_id <> r.playthrough_id
                    OR a.playthrough_id <> r.playthrough_id OR a.game <> 'fo4')
            UNION ALL SELECT 1 FROM public.core_npc n JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
                WHERE a.playthrough_id = ? AND n.scope_playthrough_id <> a.playthrough_id
                    AND jsonb_exists_any(n.extended_data, '{factions,faction_observation,faction_completeness}'::text[])
            UNION ALL SELECT 1 FROM public.core_bgl_position p
                LEFT JOIN public.core_bgl_enrollment e USING (playthrough_id, npc_form_id)
                WHERE p.playthrough_id = ? AND e.npc_plugin IS NULL
            LIMIT 1
            SQL, [$names, $source, $source, $source])) {
            throw new \DomainException('World observation ownership changed.');
        }
        $sets = ['layout' => $db->fetchOne(<<<'SQL'
            SELECT jsonb_agg(jsonb_build_array(t.relname, a.attname, a.atttypid, a.atttypmod)
                ORDER BY t.relname, a.attnum)::text FROM pg_class t JOIN pg_attribute a ON a.attrelid = t.oid
            WHERE t.relnamespace = 'public'::regnamespace AND t.relname = ANY(CAST(? AS text[]))
                AND a.attnum > 0 AND NOT a.attisdropped
            SQL, [$names])];
        $zone = $db->fetchOne('SHOW TIME ZONE');
        $db->executeStatement("SET LOCAL TIME ZONE 'UTC'");
        foreach (self::OBSERVED as $name) {
            $sets[$name] = $this->progressRows("SELECT to_jsonb(r) AS item FROM public.core_$name r
                WHERE r.playthrough_id = ?", $source);
        }
        $sets['positions'] = $this->progressRows('SELECT DISTINCT jsonb_build_array(p.npc_form_id, e.npc_plugin) AS item
            FROM public.core_bgl_position p JOIN public.core_bgl_enrollment e USING (playthrough_id, npc_form_id)
            WHERE p.playthrough_id = ?', $source);
        $sets['characters'] = $this->progressRows('SELECT DISTINCT jsonb_build_array(n.id, n.actor_identity_id,
            n.scope_playthrough_id, a.full_form_id, a.origin_plugin, a.first_seen_at) AS item
            FROM public.core_npc_runtime_actor r JOIN public.core_npc n ON n.id = r.character_id
            LEFT JOIN public.core_actor_identity a ON a.id = n.actor_identity_id WHERE r.playthrough_id = ?', $source);
        foreach (self::FACTIONS as $name => [$column, $keys]) {
            $binding = $name === 'npc' ? 'r.actor_identity_id' : 'r.id';
            $sets[$name] = $this->progressRows("SELECT jsonb_build_object('id', r.id, 'actor', a.id,
                'first', a.first_seen_at, 'form', a.full_form_id, 'plugin', a.origin_plugin,
                'data', (SELECT jsonb_object_agg(key, value) FROM jsonb_each(r.$column)
                    WHERE key = ANY('$keys'::text[]))) AS item
                FROM public.core_$name r JOIN public.core_actor_identity a ON a.id = $binding
                WHERE a.playthrough_id = ? AND a.game = 'fo4' AND jsonb_typeof(r.$column) = 'object'
                    AND jsonb_exists_any(r.$column, '$keys'::text[])", $source);
        }
        $db->fetchOne("SELECT set_config('TimeZone', ?, true)", [$zone]);
        return $sets;
    }

    /** Restore stable row IDs and patch just the native keys on existing identities. */
    private function restoreObservations(string $source, array $live, array $target): void {
        if (($target['layout'] ?? null) !== $live['layout'] || array_keys($target) !== array_keys($live)) {
            throw new \DomainException('Incompatible world observations.');
        }
        $db = $this->connection();
        foreach (self::OBSERVED as $name) {
            if ($live[$name] === $target[$name]) {
                continue;
            }
            $db->executeStatement("DELETE FROM public.core_$name WHERE playthrough_id = ?", [$source]);
            $db->executeStatement("INSERT INTO public.core_$name SELECT r.* FROM
                jsonb_populate_recordset(NULL::public.core_$name, CAST(? AS jsonb)) r WHERE r.playthrough_id = ?",
                [$target[$name], $source]);
        }
        foreach (self::FACTIONS as $name => [$column, $keys]) {
            $binding = $name === 'npc' ? 'r.actor_identity_id' : 'r.id';
            if ($live[$name] === $target[$name]) {
                continue;
            }
            $db->executeStatement("UPDATE public.core_$name r SET $column =
                (COALESCE(r.$column, '{}'::jsonb) - '$keys'::text[]) || COALESCE(s.data, '{}'::jsonb)
                FROM public.core_actor_identity a
                LEFT JOIN jsonb_to_recordset(CAST(? AS jsonb)) AS s(id bigint, actor bigint, data jsonb) ON s.actor = a.id
                WHERE a.playthrough_id = ? AND a.game = 'fo4' AND a.id = $binding
                    AND (s.id IS NULL OR s.id = r.id)
                    AND (r.$column IS NULL OR jsonb_typeof(r.$column) = 'object')
                    AND (s.id IS NOT NULL OR jsonb_exists_any(r.$column, '$keys'::text[]))",
                [$target[$name], $source]);
        }
    }
}

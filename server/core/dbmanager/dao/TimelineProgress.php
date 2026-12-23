<?php

// Park mutable progress in the same transaction as the load and its natural world.
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

trait TimelineProgress {
    // Parent before child. Only these static identifiers and ownership predicates enter SQL.
    private const PROGRESS = [
        'npc_schedule' => 'r.playthrough_id = ?',
        'npc_task' => 'r.playthrough_id = ?',
        'npc_errand' => 'r.task_id IN (SELECT id FROM public.core_npc_task WHERE playthrough_id = ?)',
        'quest' => 'r.sess = ?',
        'quest_milestone' => 'r.playthrough_id = ?',
        'quest_witness' => 'r.playthrough_id = ?',
        'ai_quest_activation' => 'r.playthrough_id = ?',
        'ai_quest_progress' => 'r.quest_id IN (SELECT quest_id FROM public.core_ai_quest WHERE playthrough_id = ?)',
        // Knowledge earned from a milestone is removed with it, so it has to travel with it.
        'worldknowledge_update' => "r.source = 'rule' AND r.playthrough_id = ?",
    ];

    /** Serialize native and management writers. Reject unexpected dependants before any cascading delete. */
    private function progressSnapshot(string $source, int $player, bool $fork): array {
        $db = $this->connection();
        $tables = 'public.core_' . implode(', public.core_', array_keys(self::PROGRESS));
        $db->executeStatement("LOCK TABLE $tables, public.core_memory_batch IN SHARE ROW EXCLUSIVE MODE NOWAIT");
        $db->executeStatement('LOCK TABLE public.core_ai_quest, public.core_ai_quest_definition,
            public.core_actor_identity IN SHARE MODE NOWAIT');
        $names = '{core_' . implode(',core_', array_keys(self::PROGRESS)) . '}';
        if ($db->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_constraint c JOIN pg_class t ON t.oid = c.confrelid
            WHERE t.relnamespace = 'public'::regnamespace AND t.relname = ANY(CAST(? AS text[]))
                AND NOT (t.relname = 'core_npc_task' AND c.conrelid = 'public.core_npc_errand'::regclass
                    AND c.conname = 'core_npc_errand_task_id_fkey')
                AND NOT (c.conrelid = 'public.core_worldknowledge_update'::regclass
                    AND c.conname IN ('core_worldknowledge_update_milestone_fk', 'core_worldknowledge_update_parent_fk'))
            UNION ALL SELECT 1 FROM public.core_worldknowledge_update u JOIN public.core_quest_milestone m ON m.id = u.milestone_id
                WHERE (m.playthrough_id = ? OR u.playthrough_id = ?)
                    AND (u.source <> 'rule' OR u.playthrough_id <> m.playthrough_id)
            UNION ALL SELECT 1 FROM public.core_worldknowledge_update u JOIN public.core_worldknowledge_update p
                ON p.update_id = u.parent_update_id WHERE p.playthrough_id = ? AND p.source = 'rule'
            UNION ALL SELECT 1 FROM (
                SELECT npc_form_id, npc_plugin FROM public.core_npc_schedule WHERE playthrough_id = ?
                UNION SELECT npc_form_id, npc_plugin FROM public.core_npc_task WHERE playthrough_id = ?
            ) n WHERE 1 <> (SELECT count(*) FROM public.core_actor_identity a
                WHERE a.game = 'fo4' AND a.playthrough_id = ? AND upper(a.full_form_id) = upper(n.npc_form_id)
                    AND lower(a.origin_plugin) = lower(n.npc_plugin) AND a.id <> ?)
            UNION ALL SELECT 1 FROM public.core_npc_errand e JOIN public.core_npc_task t ON t.id = e.task_id
                WHERE t.playthrough_id = ? AND (e.player_id <> ? OR jsonb_typeof(e.script) <> 'object'
                    OR NOT EXISTS (SELECT 1 FROM public.core_actor_identity a WHERE a.playthrough_id = t.playthrough_id
                        AND a.game = 'fo4' AND upper(a.full_form_id) = upper(t.npc_form_id)
                        AND lower(a.origin_plugin) = lower(t.npc_plugin) AND a.id::text = e.script->>'owner'))
            UNION ALL SELECT 1 FROM public.core_ai_quest_activation a JOIN public.core_ai_quest q USING (quest_id)
                WHERE (a.playthrough_id = ? OR q.playthrough_id = ?) AND a.playthrough_id <> q.playthrough_id
            UNION ALL SELECT 1 FROM public.core_memory_batch b
                JOIN public.core_actor_identity a ON a.id = b.actor_identity_id
                JOIN public.core_runtime_context c USING (session_id, generation)
                WHERE b.playthrough_id = ? AND c.snapshot_sequence = b.context_sequence
                    AND (a.playthrough_id <> b.playthrough_id OR c.playthrough_id <> b.playthrough_id OR c.player_identity_id <> ?)
            LIMIT 1
            SQL, [$names, $source, $source, $source, $source, $source, $source, $player, $source, $player, $source, $source, $source, $player])) {
            throw new \DomainException('World progress ownership changed.');
        }
        $sets = ['layout' => $db->fetchOne(<<<'SQL'
            SELECT jsonb_agg(jsonb_build_array(t.relname, a.attname, a.atttypid, a.atttypmod)
                ORDER BY t.relname, a.attnum)::text FROM pg_class t JOIN pg_attribute a ON a.attrelid = t.oid
            WHERE t.relnamespace = 'public'::regnamespace AND t.relname = ANY(CAST(? AS text[]))
                AND a.attnum > 0 AND NOT a.attisdropped
            SQL, [$names])];
        // Keep bigint, timestamps and script JSON in PostgreSQL. Never rearm a ticket on return.
        $zone = $db->fetchOne('SHOW TIME ZONE');
        $db->executeStatement("SET LOCAL TIME ZONE 'UTC'");
        foreach (self::PROGRESS as $name => $where) {
            $row = $name === 'npc_errand'
                ? "CASE WHEN jsonb_exists(r.script, 'run') THEN jsonb_set(to_jsonb(r), '{script}',
                    (r.script - 'run') || jsonb_build_object('result', 'interrupted')) ELSE to_jsonb(r) END"
                : 'to_jsonb(r)';
            $sets[$name] = $this->progressRows("SELECT $row AS item FROM public.core_$name r WHERE $where", $source);
        }
        $sets['actors'] = $this->progressRows("SELECT jsonb_build_array(a.id, a.first_seen_at, a.full_form_id, a.origin_plugin) AS item
            FROM public.core_actor_identity a WHERE a.playthrough_id = ? AND a.game = 'fo4' AND (
                EXISTS (SELECT 1 FROM public.core_npc_task t WHERE t.playthrough_id = a.playthrough_id
                    AND upper(a.full_form_id) = upper(t.npc_form_id) AND lower(a.origin_plugin) = lower(t.npc_plugin))
                OR EXISTS (SELECT 1 FROM public.core_npc_schedule s WHERE s.playthrough_id = a.playthrough_id
                    AND upper(a.full_form_id) = upper(s.npc_form_id) AND lower(a.origin_plugin) = lower(s.npc_plugin)))", $source);
        $db->fetchOne("SELECT set_config('TimeZone', ?, true)", [$zone]);
        // Definitions remain authored globally. Bind each used revision to its original content.
        $sets['definitions'] = $this->progressRows("SELECT jsonb_build_array(d.quest_id, d.revision,
            encode(sha256(convert_to((to_jsonb(d) - 'created_at')::text, 'UTF8')), 'hex')) AS item
            FROM public.core_ai_quest_definition d JOIN public.core_ai_quest q USING (quest_id)
            WHERE q.playthrough_id = ? AND (EXISTS (SELECT 1 FROM public.core_ai_quest_activation a
                WHERE (a.quest_id,a.revision) = (d.quest_id,d.revision))
                OR EXISTS (SELECT 1 FROM public.core_ai_quest_progress p WHERE (p.quest_id,p.revision) = (d.quest_id,d.revision)))", $source);
        // A fork inherits published results only. Pending input stays with its owner and can be frozen
        // independently in the child. Parking an existing world retains its own unfinished work.
        $published = $fork ? ' AND EXISTS (SELECT 1 FROM public.core_memory_summary s WHERE s.batch_id = b.id)' : '';
        $sets['memory'] = $this->progressRows('SELECT jsonb_build_object(\'id\', id, \'actor\', actor_identity_id,
            \'hash\', source_hash) AS item FROM public.core_memory_batch b WHERE playthrough_id = ? AND NOT history_hidden' . $published, $source);
        return $sets;
    }

    /** Bound each set before sending it to PHP. Stable ordering makes review sensitive to same-count edits. */
    private function progressRows(string $query, string $source): string {
        $rows = $this->connection()->fetchOne("SELECT CASE WHEN count(*) <= 10000 AND
            COALESCE(sum(octet_length(item::text)), 0) <= 4194304 THEN COALESCE(jsonb_agg(item ORDER BY item), '[]')::text END
            FROM ($query LIMIT 10001) owned", [$source]);
        if (!is_string($rows)) {
            throw new \DomainException('World progress exceeds snapshot limits.');
        }
        return $rows;
    }

    /** Keep original IDs for foreign keys. A collision or missing definition aborts the entire switch. */
    private function restoreProgress(string $source, array $live, array $target): void {
        if (($target['layout'] ?? null) !== $live['layout'] || array_keys($live) !== array_keys($target)) {
            throw new \DomainException('Incompatible world progress layout.');
        }
        $db = $this->connection();
        foreach (array_reverse(self::PROGRESS) as $name => $where) {
            $db->executeStatement("DELETE FROM public.core_$name r WHERE $where", [$source]);
        }
        foreach (self::PROGRESS as $name => $where) {
            $db->executeStatement("INSERT INTO public.core_$name SELECT r.* FROM
                jsonb_populate_recordset(NULL::public.core_$name, CAST(? AS jsonb)) r WHERE $where",
                [$target[$name], $source]);
        }
        // Release outgoing hashes before activating identical input in the destination, regardless of row order.
        $db->executeStatement(<<<'SQL'
            UPDATE public.core_memory_batch b SET history_hidden = true
            WHERE playthrough_id = ? AND NOT history_hidden
                AND NOT EXISTS (SELECT 1 FROM jsonb_to_recordset(CAST(? AS jsonb)) AS m(id bigint) WHERE m.id = b.id)
            SQL, [$source, $target['memory']]);
        $db->executeStatement(<<<'SQL'
            UPDATE public.core_memory_batch b SET history_hidden = false
            FROM jsonb_to_recordset(CAST(? AS jsonb)) AS m(id bigint)
            WHERE b.id = m.id AND b.playthrough_id = ? AND b.history_hidden
            SQL, [$target['memory'], $source]);
    }
}

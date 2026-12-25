<?php

// Deletes the AI data of one inactive runtime playthrough (Control Panel > Playthroughs), the SYNTH port of chevo's
// PlaythroughDeleteDAO. Everything goes in one transaction, or nothing does:
// - Playthrough rows: every public core_* base table with a playthrough_id column, found from information_schema at run
//   time, minus KEPT_TABLES; only the rows with exactly this playthrough_id.
// - Dependants: rows of any table that reference one of those rows through a foreign key. Most SYNTH keys are NO ACTION,
//   not CASCADE, so pg_constraint is followed here until nothing new is reached. A dependant in KEPT_TABLES or outside
//   core_* (an extension table) refuses the whole delete instead of losing it, and so does a dependant tagged with another
//   playthrough (a runtime session that also holds another playthrough's contexts).
// - Kept rows are never changed. A playthrough row that a kept row references through an ON DELETE SET NULL or SET
//   DEFAULT key stays with it: an actor identity bound to a kept NPC registration is not deleted, so the registration keeps
//   its binding instead of becoming a legacy name-only row. Any other SET NULL or SET DEFAULT reference from a kept,
//   extension or other-playthrough row refuses the delete.
// - Rows tied to a session id without a foreign key (queues, receipts, legacy logs) stay: a session binding can change,
//   so ownership is never inferred from it, the same rule as the impact counts.
// - Playthrough-scoped sentiment tables (core_npc_sentiment_snapshot, core_npc_sentiment_recalculation) are swept
//   with their playthrough while core_npc stays in KEPT_TABLES and global tmp_sentiment_decision_cache stays intact.
// - Playthrough-scoped private narrator dynamic profile and diary tables (core_narrator_dynamic_setting,
//   core_narrator_dynamic_profile, core_narrator_diary_target, core_narrator_diary_setting, core_narrator_diary) are
//   swept with their playthrough while global library tables (core_narrator_definition, core_narrator_definition_revision) stay intact.
// - Playthrough-scoped Background Life combat encounter tables (core_bgl_combat_encounter,
//   core_bgl_combat_participant, core_bgl_combat_receipt, core_bgl_combat_loot, core_bgl_combat_transition)
//   are swept with their playthrough while public.core_bgl_encounter (social meetings) stays separate.
// - Server checkpoints and readable note grants are immutable by trigger. Their guards are disabled for the delete
//   statement only, inside the transaction, and enabled again before it commits.
// The transaction takes this playthrough's exclusive recent-history lock ('recent:save:<id>'; every runtime session,
// context and history write takes it shared) with a 5-second lock timeout, then checks again that the playthrough is
// inactive and that its impact counts still match the ones the player confirmed. SYNTH has no playthrough row: the runtime
// sessions are the playthrough and go in the same statement. Saved profiles (core_playthrough_profile) have other ids and
// stay. Extension tables (ext_*) are not scanned, and there is no extension event for a deleted playthrough yet. The
// caller makes the verified safety backup first.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use RuntimeException;

/** Deletes one inactive playthrough's rows and everything that references them. */
final class PlaythroughDeleteDao
{
    use UsesEntityManager;

    /**
     * Tables whose rows outlive a deleted playthrough: settings, profiles, connectors and keys, NPC registrations (scoped
     * profiles included), World Knowledge articles, the location catalog, prompts and extensions. A table with a
     * playthrough_id column listed here is skipped; a delete that would have to remove rows from one is refused.
     */
    public const KEPT_TABLES = [
        'core_config_setting', 'core_config_preset', 'core_chat_mode',
        'core_profiles', 'core_playthrough_profile',
        'core_llm_connector', 'core_tts_connector', 'core_stt_connector', 'core_itt_connector', 'core_music_connector', 'core_api_badge',
        'core_npc', 'core_npc_history', 'core_npc_actor', 'core_npc_profile_rule', 'core_npc_profile_revision',
        'core_npc_biography_template', 'core_npc_biography_template_actor', 'core_npc_biography_template_custom',
        'core_worldknowledge_article', 'core_worldknowledge_catalog', 'core_worldknowledge_custom',
        'core_worldknowledge_catalog_state', 'core_worldknowledge_subject', 'core_worldknowledge_reader_tags',
        'core_worldknowledge_update_rule',
        'core_location', 'core_location_marker', 'core_location_catalog_state', 'core_location_legacy', 'core_worldspace',
        'core_prompt',
        'core_plugins', 'core_extension_store', 'core_extension_migration',
    ];

    /** Immutability guards lifted for the delete statement only: table => trigger. */
    private const IMMUTABLE_GUARDS = [
        'core_context_checkpoint' => 'immutable_checkpoint',
        'core_note_read' => 'core_note_read_guard',
        'core_note_share' => 'core_note_share_guard',
    ];

    private const TABLE = '/\Acore_[a-z0-9_]+\z/';
    private const COLUMN = '/\A[a-z_][a-z0-9_]*\z/';

    /** Why a delete would be refused now ('active', 'not_found' or 'stale'), or null. No lock: delete() checks again. */
    public function refusal(string $id, string $digest): ?string
    {
        $impact = PlaythroughProfileDao::using($this->entityManager)->inactiveImpact($id, '');
        if ($impact === null) {
            $known = $this->connection()->fetchOne('SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = ? LIMIT 1', [$id]);

            return $known === false ? 'not_found' : 'active';
        }

        return hash_equals($impact['digest'], $digest) ? null : 'stale';
    }

    /**
     * Deletes the playthrough when it is still inactive and its counts match $digest. A refusal changes nothing; any
     * failure (a lock timeout, a foreign key or a row that moved) rolls the whole delete back.
     *
     * @return array{refused: string, table?: string}|array{deleted_rows_by_table: array<string, int>, total: int}
     */
    public function delete(string $id, string $digest): array
    {
        return $this->inTransaction(function () use ($id, $digest): array {
            $db = $this->connection();
            // The management transaction allows 2 seconds per statement; deleting a long playthrough can take longer.
            $db->executeStatement("SET LOCAL lock_timeout = '5s'");
            $db->executeStatement("SET LOCAL statement_timeout = '120s'");
            $db->fetchOne("SELECT pg_advisory_xact_lock(hashtextextended('recent:save:' || ?, 0))", [$id]);
            $db->fetchAllAssociative('SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = ? FOR UPDATE', [$id]);
            $refusal = $this->refusal($id, $digest);
            if ($refusal !== null) {
                return ['refused' => $refusal];
            }

            $db->executeStatement('CREATE TEMP TABLE synth_playthrough_doomed (tbl text NOT NULL, rid tid NOT NULL, PRIMARY KEY (tbl, rid)) ON COMMIT DROP');
            $db->executeStatement('CREATE TEMP TABLE synth_playthrough_pinned (tbl text NOT NULL, rid tid NOT NULL, PRIMARY KEY (tbl, rid)) ON COMMIT DROP');
            [$seeds, $tagged] = $this->markPlaythroughRows($id);
            $edges = $this->foreignKeys();
            $this->pinKeptReferences($seeds, $edges);
            $blocked = $this->markDependants($id, $tagged, $edges, $seeds);
            if ($blocked !== null) {
                return ['refused' => 'blocked', 'table' => $blocked];
            }

            $deleted = $this->deleteMarked();
            foreach ($seeds as $table) {
                if ($db->fetchOne('SELECT 1 FROM public.' . $table . ' t WHERE t.playthrough_id = ? AND NOT EXISTS (SELECT 1 FROM pg_temp.synth_playthrough_pinned k'
                    . ' WHERE k.tbl = ? AND k.rid = t.ctid) LIMIT 1', [$id, $table]) !== false) {
                    throw new RuntimeException($table . ' still holds rows of the playthrough; nothing was deleted.');
                }
            }
            // Clean up any matching inactive saved profile and per-save metadata so no orphaned profile remains.
            $profilesDeleted = (int) $db->executeStatement(
                'DELETE FROM public.core_playthrough_profile WHERE name = ? AND NOT is_active',
                [$id]
            );
            if ($profilesDeleted > 0) {
                $deleted['core_playthrough_profile'] = $profilesDeleted;
            }
            $settingsDeleted = (int) $db->executeStatement(
                "DELETE FROM public.core_config_setting WHERE scope IN ('save_name', 'save_rollback') AND config_key = ?",
                [$id]
            );
            if ($settingsDeleted > 0) {
                $deleted['core_config_setting'] = $settingsDeleted;
            }
            arsort($deleted);

            return ['deleted_rows_by_table' => $deleted, 'total' => array_sum($deleted)];
        });
    }

    /**
     * Marks this playthrough's rows in every playthrough_id table that is not kept. Returns those tables and every core_*
     * table with a playthrough_id column. @return array{0: list<string>, 1: array<string, true>}
     */
    private function markPlaythroughRows(string $id): array
    {
        $tagged = array_values(array_filter($this->connection()->fetchFirstColumn(
            "SELECT DISTINCT c.table_name FROM information_schema.columns c
               JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
              WHERE c.table_schema = 'public' AND c.column_name = 'playthrough_id' AND t.table_type = 'BASE TABLE'
              ORDER BY c.table_name"
        ), static fn ($name): bool => is_string($name) && preg_match(self::TABLE, $name) === 1));
        $tables = array_values(array_filter($tagged, static fn (string $name): bool => !in_array($name, self::KEPT_TABLES, true)));
        foreach ($tables as $table) {
            $this->connection()->executeStatement(
                'INSERT INTO pg_temp.synth_playthrough_doomed SELECT ?, ctid FROM public.' . $table . ' WHERE playthrough_id = ?',
                [$table, $id]
            );
        }

        return [$tables, array_fill_keys($tagged, true)];
    }

    /**
     * Every foreign key between public tables: child, parent, their column lists (checked names) and whether deleting the
     * parent sets the child's columns (ON DELETE SET NULL or SET DEFAULT) instead of deleting the child or blocking.
     *
     * @return list<array{child: string, parent: string, child_columns: list<string>, parent_columns: list<string>, sets: bool}>
     */
    private function foreignKeys(): array
    {
        $edges = [];
        foreach ($this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT child.relname AS child, parent.relname AS parent, (k.confdeltype IN ('n', 'd'))::int AS sets,
                   (SELECT array_to_json(array_agg(a.attname ORDER BY u.n)) FROM unnest(k.conkey) WITH ORDINALITY u(attnum, n)
                      JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = u.attnum) AS child_columns,
                   (SELECT array_to_json(array_agg(a.attname ORDER BY u.n)) FROM unnest(k.confkey) WITH ORDINALITY u(attnum, n)
                      JOIN pg_attribute a ON a.attrelid = k.confrelid AND a.attnum = u.attnum) AS parent_columns
              FROM pg_constraint k
              JOIN pg_class child ON child.oid = k.conrelid AND child.relnamespace = 'public'::regnamespace
              JOIN pg_class parent ON parent.oid = k.confrelid AND parent.relnamespace = 'public'::regnamespace
             WHERE k.contype = 'f'
             ORDER BY child.relname, k.conname
            SQL) as $row) {
            $childColumns = json_decode((string) $row['child_columns'], true, 4, JSON_THROW_ON_ERROR);
            $parentColumns = json_decode((string) $row['parent_columns'], true, 4, JSON_THROW_ON_ERROR);
            foreach ([...$childColumns, ...$parentColumns] as $column) {
                if (!is_string($column) || preg_match(self::COLUMN, $column) !== 1) {
                    throw new RuntimeException('Unexpected column name on a foreign key of ' . $row['child'] . '.');
                }
            }
            $edges[] = ['child' => (string) $row['child'], 'parent' => (string) $row['parent'], 'child_columns' => $childColumns,
                'parent_columns' => $parentColumns, 'sets' => (int) $row['sets'] === 1];
        }

        return $edges;
    }

    /**
     * Unmarks the playthrough rows that a kept row references through a SET NULL or SET DEFAULT key and records them as
     * pinned, so the delete leaves the kept row unchanged (an NPC registration keeps its actor identity).
     *
     * @param list<string> $seeds
     * @param list<array{child: string, parent: string, child_columns: list<string>, parent_columns: list<string>, sets: bool}> $edges
     */
    private function pinKeptReferences(array $seeds, array $edges): void
    {
        foreach ($edges as $edge) {
            if (!$edge['sets'] || !in_array($edge['parent'], $seeds, true) || !in_array($edge['child'], self::KEPT_TABLES, true)) {
                continue;
            }
            $this->connection()->executeStatement(
                'WITH pinned AS (DELETE FROM pg_temp.synth_playthrough_doomed d USING public.' . $edge['parent'] . ' p WHERE d.tbl = ? AND d.rid = p.ctid AND ('
                . implode(', ', array_map(static fn (string $column): string => 'p.' . $column, $edge['parent_columns'])) . ') IN (SELECT '
                . implode(', ', array_map(static fn (string $column): string => 'c.' . $column, $edge['child_columns'])) . ' FROM public.' . $edge['child'] . ' c)'
                . ' RETURNING d.tbl, d.rid) INSERT INTO pg_temp.synth_playthrough_pinned SELECT tbl, rid FROM pinned ON CONFLICT DO NOTHING',
                [$edge['parent']]
            );
        }
    }

    /**
     * Follows the foreign keys from marked rows to the rows that reference them until nothing new is marked. Rows of a
     * non-kept table reached through a SET NULL or SET DEFAULT key are left to PostgreSQL, which clears their column.
     * Returns the first table that refuses the delete, or null: a kept or extension table a marked row reaches, a table
     * whose reached row is tagged with another playthrough, or the table of a pinned row a marked row would delete.
     *
     * @param array<string, true> $tagged core_* tables with a playthrough_id column
     * @param list<array{child: string, parent: string, child_columns: list<string>, parent_columns: list<string>, sets: bool}> $edges
     * @param list<string> $seeds
     */
    private function markDependants(string $id, array $tagged, array $edges, array $seeds): ?string
    {
        $fresh = array_fill_keys($seeds, true);
        while ($fresh !== []) {
            $reached = [];
            foreach ($edges as $edge) {
                if (!isset($fresh[$edge['parent']])) {
                    continue;
                }
                $child = $edge['child'];
                $parent = $edge['parent'];
                // A NULL in any referencing column means the row references nothing, as PostgreSQL's own MATCH SIMPLE keys.
                $referencing = 'FROM public.' . $child . ' c WHERE (' . implode(', ', array_map(static fn (string $column): string => 'c.' . $column, $edge['child_columns']))
                    . ') IN (SELECT ' . implode(', ', array_map(static fn (string $column): string => 'p.' . $column, $edge['parent_columns']))
                    . ' FROM public.' . $parent . ' p WHERE p.ctid = ANY (ARRAY(SELECT rid FROM pg_temp.synth_playthrough_doomed WHERE tbl = ?)))';
                if (preg_match(self::TABLE, $child) !== 1 || in_array($child, self::KEPT_TABLES, true)) {
                    if ($this->connection()->fetchOne('SELECT 1 ' . $referencing . ' LIMIT 1', [$parent]) !== false) {
                        return $child;
                    }
                    continue;
                }
                if (isset($tagged[$child]) && $this->connection()->fetchOne('SELECT 1 ' . $referencing . ' AND c.playthrough_id <> ? LIMIT 1', [$parent, $id]) !== false) {
                    return $child;
                }
                if ($edge['sets']) {
                    continue;
                }
                if ($this->connection()->fetchOne('SELECT 1 ' . $referencing . ' AND c.ctid = ANY (ARRAY(SELECT rid FROM pg_temp.synth_playthrough_pinned WHERE tbl = ?)) LIMIT 1', [$parent, $child]) !== false) {
                    return $child;
                }
                if ($this->connection()->executeStatement(
                    'INSERT INTO pg_temp.synth_playthrough_doomed SELECT ?, c.ctid ' . $referencing . ' ON CONFLICT DO NOTHING',
                    [$child, $parent]
                ) > 0) {
                    $reached[$child] = true;
                }
            }
            $fresh = $reached;
        }

        return null;
    }

    /**
     * Deletes every marked row in one statement, so NO ACTION keys between marked rows are checked only once all are gone,
     * and returns the rows deleted per table. Throws when a table lost fewer rows than were marked (a row changed meanwhile).
     *
     * @return array<string, int>
     */
    private function deleteMarked(): array
    {
        $marked = [];
        foreach ($this->connection()->fetchAllAssociative('SELECT tbl, count(*) AS total FROM pg_temp.synth_playthrough_doomed GROUP BY tbl ORDER BY tbl') as $row) {
            $marked[(string) $row['tbl']] = (int) $row['total'];
        }
        if ($marked === []) {
            return [];
        }
        $guards = array_intersect_key(self::IMMUTABLE_GUARDS, $marked);
        foreach ($guards as $table => $trigger) {
            $this->connection()->executeStatement('ALTER TABLE public.' . $table . ' DISABLE TRIGGER ' . $trigger);
        }
        $deletes = [];
        $counts = [];
        foreach (array_keys($marked) as $n => $table) {
            if (preg_match(self::TABLE, $table) !== 1) {
                throw new RuntimeException('Unexpected table name ' . $table . '.');
            }
            $deletes[] = 'd' . $n . ' AS (DELETE FROM public.' . $table . " WHERE ctid = ANY (ARRAY(SELECT rid FROM pg_temp.synth_playthrough_doomed WHERE tbl = '"
                . $table . "')) RETURNING 1)";
            $counts[] = '(SELECT count(*) FROM d' . $n . ') AS ' . $table;
        }
        $deleted = array_map('intval', (array) $this->connection()->fetchAssociative('WITH ' . implode(', ', $deletes) . ' SELECT ' . implode(', ', $counts)));
        foreach ($guards as $table => $trigger) {
            $this->connection()->executeStatement('ALTER TABLE public.' . $table . ' ENABLE TRIGGER ' . $trigger);
        }
        if ($deleted !== $marked) {
            throw new RuntimeException('Rows of the playthrough changed during the delete; nothing was deleted.');
        }

        return $deleted;
    }
}

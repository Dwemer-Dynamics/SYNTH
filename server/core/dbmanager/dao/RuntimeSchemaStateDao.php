<?php

// The reads lib/runtime_bootstrap.php makes to decide whether the database needs its updates: the server encoding, the SYNTH
// relations that exist, the seeded defaults and the catalog versions. They run on the legacy session itself (fetchOne,
// fetchAll), so results and failures are unchanged. This file has no dependencies: runtime bootstrap requires it directly.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads the runtime schema state on one legacy session. */
final class RuntimeSchemaStateDao
{
    public function __construct(private readonly object $db) {}

    /** A DAO bound to this legacy session. */
    public static function current(object $db): self
    {
        return new self($db);
    }

    /** The server_encoding row, as fetchOne returns it. */
    public function serverEncodingRow(): mixed
    {
        return $this->db->fetchOne('SHOW server_encoding');
    }

    /** schema.name (relation_name) of every table, partitioned table and view in synth, synth_meta and public core_*. */
    public function relationRows(): mixed
    {
        return $this->db->fetchAll("
                SELECT n.nspname || '.' || c.relname AS relation_name
                  FROM pg_class c
                  JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relkind IN ('r', 'p', 'v')
                   AND (n.nspname IN ('synth', 'synth_meta') OR (n.nspname = 'public' AND c.relname LIKE 'core\_%'))
            ");
    }

    /**
     * Counts of the seeded defaults (prompt_defaults, npc_defaults, narrator_defaults, playthrough_functions) and of the named
     * general settings that exist (managed_general_settings), as fetchOne returns them.
     *
     * @param list<string> $managedGeneralSettingIds
     */
    public function seedStateRow(array $managedGeneralSettingIds): mixed
    {
        $db = $this->db;
        $managedGeneralSettingLiterals = implode(',', array_map(
                static fn(string $settingId): string => $db->escapeLiteral($settingId),
                $managedGeneralSettingIds
            ));
        return $this->db->fetchOne("
                SELECT
                    (SELECT COUNT(*)
                       FROM public.core_prompt
                      WHERE prompt_key IN (
                        'synth_system_prompt',
                        'synth_response_rules',
                        'synth_world_prompt',
                        'synth_scene_prompt',
                        'synth_memory_prompt'
                      )) AS prompt_defaults,
                    (SELECT COUNT(*) FROM public.core_profiles WHERE default_npc = '1') AS npc_defaults,
                    (SELECT COUNT(*) FROM public.core_profiles WHERE default_narrator = '1') AS narrator_defaults,
                    (SELECT COUNT(DISTINCT p.proname)
                       FROM pg_proc p
                       JOIN pg_namespace n ON n.oid = p.pronamespace
                      WHERE n.nspname = 'synth_meta'
                        AND p.proname IN ('clone_schema', 'drop_schema_safe', 'get_schema_size')) AS playthrough_functions,
                    (SELECT COUNT(DISTINCT config_key)
                       FROM public.core_config_setting
                      WHERE scope = 'general' AND config_key IN ({$managedGeneralSettingLiterals})) AS managed_general_settings
            ");
    }

    /**
     * catalog_key and version of the named core_catalog_version rows.
     *
     * @param list<string> $catalogKeys
     */
    public function catalogVersionRows(array $catalogKeys): mixed
    {
        $versionNames = implode(',', array_map(
                static fn(string $name): string => "'" . str_replace("'", "''", $name) . "'",
                $catalogKeys
            ));
        return $this->db->fetchAll(
                "SELECT catalog_key, version
                 FROM public.core_catalog_version
                WHERE catalog_key IN ({$versionNames})"
            );
    }
}

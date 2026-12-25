<?php

// The action catalog statements of managers/ActionsManager/Native/action_catalog.php: core_action, core_action_custom, the
// synth.combined_core_action view and core_action_issued. Each statement is the one that file ran, with the same literals, on
// the same legacy session, so results and failures (execQuery logs and returns false) are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes the action catalog rows on one legacy session. */
final class ActionCatalogDao
{
    /** The catalog columns the reads and upserts name, in this order. */
    private const COLUMNS = "
            code_name,
            action_name,
            description,
            return_message,
            available_to_npc,
            available_to_followers,
            available_to_narrator,
            is_activated,
            parameters_json,
            metadata,
            game_function,
            import_version,
            script_proxy_program";

    public function __construct(private readonly object $db) {}

    /** True when core_action, core_action_custom and the synth.combined_core_action view all exist. */
    public function tablesExist(): bool
    {
        $coreAction = $this->db->fetchOne("
        SELECT 1 AS exists
        FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'core_action'
    ");
        $coreActionCustom = $this->db->fetchOne("
        SELECT 1 AS exists
        FROM information_schema.tables
        WHERE table_schema = 'public' AND table_name = 'core_action_custom'
    ");
        $combinedView = $this->db->fetchOne("
        SELECT 1 AS exists
        FROM information_schema.views
        WHERE table_schema = 'synth' AND table_name = 'combined_core_action'
    ");

        return isset($coreAction["exists"]) && isset($coreActionCustom["exists"]) && isset($combinedView["exists"]);
    }

    /** The newest issued row per action for this actor name (or a list naming it, or '*'), newest first. */
    public function lastIssuedForActor(string $actorName): array
    {
        $escapedActorName = $this->db->escape($actorName);

        return $this->db->fetchAll(
            "SELECT * FROM (
            SELECT DISTINCT ON (action) *
            FROM core_action_issued
            WHERE (actorname = '$escapedActorName' or actorname like '%$escapedActorName,%' or actorname='*')
            ORDER BY action, gamets DESC, ts DESC
        ) AS sub
        ORDER BY gamets DESC, ts DESC"
        );
    }

    /** The custom row's import_version as fetchOne returns it ([] when there is none). */
    public function customImportVersion(string $codeName): array
    {
        return $this->db->fetchOne("
        SELECT import_version
        FROM public.core_action_custom
        WHERE LOWER(code_name) = LOWER(" . $this->text($codeName) . ")
        LIMIT 1
    ");
    }

    /** Deletes the base rows (and the custom rows when asked) whose code is not one of these. @param list<string> $codes */
    public function deleteExcept(array $codes, bool $custom): void
    {
        $inList = implode(',', array_map(fn($code) => $this->text($code), $codes));
        if ($custom) {
            $this->db->execQuery("DELETE FROM public.core_action_custom WHERE code_name NOT IN ({$inList})");
        }
        $this->db->execQuery("DELETE FROM public.core_action WHERE code_name NOT IN ({$inList})");
    }

    /**
     * Deletes the built-in (functions.php) base rows, and custom rows when asked, whose lower-case code is not one of these.
     *
     * @param list<string> $lowerCodes
     */
    public function deleteBuiltinsExcept(array $lowerCodes, bool $custom): void
    {
        $seedCodeList = implode(',', array_unique(array_map(fn($code) => $this->text($code), $lowerCodes)));
        $builtinFilter = "metadata @> '{\"source\":\"functions.php\",\"builtin\":true}'::jsonb";

        $this->db->execQuery("
        DELETE FROM public.core_action
        WHERE {$builtinFilter}
          AND LOWER(code_name) NOT IN ({$seedCodeList})
    ");

        if ($custom) {
            $this->db->execQuery("
            DELETE FROM public.core_action_custom
            WHERE {$builtinFilter}
              AND LOWER(code_name) NOT IN ({$seedCodeList})
        ");
        }
    }

    /** code_name and metadata of every custom row. */
    public function customMetadata(): array
    {
        return $this->db->fetchAll("
            SELECT code_name, metadata
            FROM public.core_action_custom
        ");
    }

    /**
     * Inserts or replaces one base row. $row holds already normalized values: the four texts, the five booleans, the
     * parameters, metadata and script proxy program (JSON values or JSON text) and import_version as an int.
     */
    public function upsertBase(array $row): void
    {
        $this->db->execQuery("
            INSERT INTO public.core_action (" . self::COLUMNS . "
            ) VALUES (
                " . $this->values($row) . "
            )
            ON CONFLICT (code_name) DO UPDATE SET
                action_name = EXCLUDED.action_name,
                description = EXCLUDED.description,
                return_message = EXCLUDED.return_message,
                available_to_npc = EXCLUDED.available_to_npc,
                available_to_followers = EXCLUDED.available_to_followers,
                available_to_narrator = EXCLUDED.available_to_narrator,
                is_activated = EXCLUDED.is_activated,
                parameters_json = EXCLUDED.parameters_json,
                metadata = EXCLUDED.metadata,
                game_function = EXCLUDED.game_function,
                import_version = EXCLUDED.import_version,
                script_proxy_program = EXCLUDED.script_proxy_program,
                updated_at = NOW()
        ");
    }

    /** Copies a base row's fields (all but is_activated, with the given metadata) onto its custom row, if there is one. */
    public function updateCustomFromBase(array $row): void
    {
        $this->db->execQuery("
                UPDATE public.core_action_custom
                SET
                    action_name = " . $this->text($row['action_name']) . ",
                    description = " . $this->text($row['description']) . ",
                    return_message = " . $this->text($row['return_message']) . ",
                    available_to_npc = " . $this->bool($row['available_to_npc']) . ",
                    available_to_followers = " . $this->bool($row['available_to_followers']) . ",
                    available_to_narrator = " . $this->bool($row['available_to_narrator']) . ",
                    parameters_json = " . $this->json($row['parameters_json']) . ",
                    metadata = " . $this->json($row['metadata']) . ",
                    game_function = " . $this->bool($row['game_function']) . ",
                    import_version = " . intval($row['import_version']) . ",
                    script_proxy_program = " . $this->json($row['script_proxy_program'], true) . ",
                    updated_at = NOW()
                WHERE LOWER(code_name) = LOWER(" . $this->text($row['code_name']) . ")
            ");
    }

    /** Every custom row's catalog columns. */
    public function customRows(): array
    {
        return $this->db->fetchAll("SELECT " . self::COLUMNS . " FROM public.core_action_custom");
    }

    /** Every base row's catalog columns. */
    public function baseRows(): array
    {
        return $this->db->fetchAll("SELECT " . self::COLUMNS . " FROM public.core_action");
    }

    /** True when core_action has at least one row. */
    public function hasBaseRow(): bool
    {
        $row = $this->db->fetchOne("
        SELECT 1 AS has_row
        FROM public.core_action
        LIMIT 1
    ");

        return is_array($row) && !empty($row['has_row']);
    }

    /** Runs the shipped base-row seed script (data/core_action_seed.sql); false when it failed. */
    public function runSeed(string $sql): mixed
    {
        return $this->db->execQuery($sql);
    }

    /** One hash per base row of the columns the seed refreshes, by code name. @return array<string, string> */
    public function baseRowFingerprints(): array
    {
        $fingerprints = [];
        foreach ($this->db->fetchAll("
            SELECT code_name, md5(ROW(action_name, description, return_message, parameters_json, metadata, game_function,
                import_version, script_proxy_program)::text) AS fingerprint
            FROM public.core_action
        ") as $row) {
            $fingerprints[strval($row['code_name'])] = strval($row['fingerprint']);
        }

        return $fingerprints;
    }

    /** One action's catalog columns from the combined view, as fetchOne returns them ([] when there is none). */
    public function combinedRow(string $codeName): array
    {
        $literalCode = $this->text($codeName);

        return $this->db->fetchOne("
        SELECT" . self::COLUMNS . "
        FROM synth.combined_core_action
        WHERE code_name = {$literalCode}
        LIMIT 1
    ");
    }

    /** Inserts or replaces one custom row; false when the statement failed. $row is shaped as for upsertBase(). */
    public function upsertCustom(array $row): bool
    {
        $result = $this->db->execQuery("
        INSERT INTO public.core_action_custom (" . self::COLUMNS . "
        ) VALUES (
            " . $this->values($row) . "
        )
        ON CONFLICT (code_name) DO UPDATE SET
            action_name = EXCLUDED.action_name,
            description = EXCLUDED.description,
            return_message = EXCLUDED.return_message,
            available_to_npc = EXCLUDED.available_to_npc,
            available_to_followers = EXCLUDED.available_to_followers,
            available_to_narrator = EXCLUDED.available_to_narrator,
            is_activated = EXCLUDED.is_activated,
            parameters_json = EXCLUDED.parameters_json,
            metadata = EXCLUDED.metadata,
            game_function = EXCLUDED.game_function,
            import_version = EXCLUDED.import_version,
            script_proxy_program = EXCLUDED.script_proxy_program,
            updated_at = NOW()
    ");

        return $result !== false;
    }

    /** One script proxy program database insert into the table it names. */
    public function insertRow(string $table, array $data): void
    {
        $this->db->insert($table, $data);
    }

    /** The VALUES list of one catalog row, in COLUMNS order. */
    private function values(array $row): string
    {
        return implode(",\n            ", [
            $this->text($row['code_name']),
            $this->text($row['action_name']),
            $this->text($row['description']),
            $this->text($row['return_message']),
            $this->bool($row['available_to_npc']),
            $this->bool($row['available_to_followers']),
            $this->bool($row['available_to_narrator']),
            $this->bool($row['is_activated']),
            $this->json($row['parameters_json']),
            $this->json($row['metadata']),
            $this->bool($row['game_function']),
            strval(intval($row['import_version'])),
            $this->json($row['script_proxy_program'], true),
        ]);
    }

    private function text(mixed $value): string
    {
        $text = strval($value);
        if ($text === '') {
            return "''";
        }

        return $this->db->escapeLiteral($text);
    }

    private function bool(mixed $value): string
    {
        return $value ? 'TRUE' : 'FALSE';
    }

    private function json(mixed $value, bool $allowNull = false): string
    {
        if ($value === null) {
            return $allowNull ? 'NULL' : "'{}'::jsonb";
        }

        if (is_string($value)) {
            $json = trim($value);
            if ($json === '') {
                return $allowNull ? 'NULL' : "'{}'::jsonb";
            }
        } else {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $json = is_string($json) ? $json : '';
            if ($json === '') {
                return $allowNull ? 'NULL' : "'{}'::jsonb";
            }
        }

        return $this->db->escapeLiteral($json) . '::jsonb';
    }
}

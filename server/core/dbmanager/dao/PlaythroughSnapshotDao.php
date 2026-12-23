<?php

// The read-only legacy playthrough snapshot checks (managers/SaveState/Native/playthrough_schema.php): the clone function and
// metadata readiness, schema existence, size and record counts. They run on the raw connection the snapshot code holds, with
// the same SQL and results as before. Snapshot create, restore and delete stay paused and never reach the database.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads legacy playthrough snapshot schemas. */
final class PlaythroughSnapshotDao
{
    /** The installed synth_meta.clone_schema definition (null when the row has none), or false when there is none. */
    public static function cloneFunctionDefinition($conn): mixed
    {
        $checkResult = @pg_query($conn, "
        SELECT pg_get_functiondef(p.oid) AS function_definition
          FROM pg_proc p
          JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname = 'synth_meta'
           AND p.proname = 'clone_schema'
         LIMIT 1
    ");
        $checkRow = $checkResult ? pg_fetch_assoc($checkResult) : false;

        return $checkRow ? ($checkRow['function_definition'] ?? null) : false;
    }

    /** True when the playthrough metadata tables and the three synth_meta functions exist. */
    public static function metadataSchemaReady($conn): bool
    {
        $tableResult = @pg_query($conn, "
        SELECT
            to_regclass('public.core_playthrough_profile') AS profiles_relation,
            to_regclass('public.core_config_setting') AS settings_relation
    ");
        $tableRow = $tableResult ? pg_fetch_assoc($tableResult) : false;
        if (!$tableRow || empty($tableRow['profiles_relation']) || empty($tableRow['settings_relation'])) {
            return false;
        }

        $functionResult = @pg_query($conn, "
        SELECT COUNT(DISTINCT p.proname) AS total
          FROM pg_proc p
          JOIN pg_namespace n ON n.oid = p.pronamespace
         WHERE n.nspname = 'synth_meta'
           AND p.proname IN ('clone_schema', 'drop_schema_safe', 'get_schema_size')
    ");
        $functionRow = $functionResult ? pg_fetch_assoc($functionResult) : false;

        return $functionRow && intval($functionRow['total'] ?? 0) === 3;
    }

    /** True when the schema exists (false when unreadable). */
    public static function schemaExists($conn, string $schemaName): bool
    {
        $result = @pg_query_params(
            $conn,
            "SELECT 1 FROM information_schema.schemata WHERE schema_name = $1",
            [$schemaName]
        );

        if (!$result) {
            return false;
        }

        return pg_num_rows($result) > 0;
    }

    /** The schema's size in bytes; null when the size function failed (the caller logs it), 0 when it returned none. */
    public static function schemaSize($conn, string $schemaName): ?int
    {
        $result = @pg_query(
            $conn,
            "SELECT synth_meta.get_schema_size('" . pg_escape_string($conn, $schemaName) . "'::text) as size"
        );

        if (!$result) {
            return null;
        }

        $row = pg_fetch_assoc($result);
        if ($row && isset($row['size'])) {
            return (int)$row['size'];
        }

        return 0;
    }

    /** The last error of the connection, for the size failure log line. */
    public static function lastError($conn): string
    {
        return pg_last_error($conn);
    }

    /** Eventlog and worldknowledge counts and the last gamets of an existing snapshot schema, over the given defaults. */
    public static function schemaMetadata($conn, string $schemaName, array $metadata): array
    {
        $result = @pg_query_params(
            $conn,
            "SELECT COUNT(*) as c FROM {$schemaName}.eventlog",
            []
        );
        if ($result && ($row = pg_fetch_assoc($result))) {
            $metadata['eventlog_count'] = (int)$row['c'];
        }

        $result = @pg_query_params(
            $conn,
            "SELECT 1 FROM information_schema.tables WHERE table_schema = $1 AND table_name = 'worldknowledge'",
            [$schemaName]
        );
        if ($result && pg_num_rows($result) > 0) {
            $result = @pg_query_params($conn, "SELECT COUNT(*) as c FROM {$schemaName}.worldknowledge", []);
            if ($result && ($row = pg_fetch_assoc($result))) {
                $metadata['worldknowledge_count'] = (int)$row['c'];
            }
        }

        $result = @pg_query_params(
            $conn,
            "SELECT MAX(gamets) as mx FROM {$schemaName}.eventlog",
            []
        );
        if ($result && ($row = pg_fetch_assoc($result)) && !is_null($row['mx'])) {
            $metadata['last_gamets'] = (int)$row['mx'];
        }

        return $metadata;
    }
}

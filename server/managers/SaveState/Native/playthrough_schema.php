<?php

/**
 * Legacy playthrough snapshot schemas: read-only readiness, listing and inspection helpers.
 */

require_once(dirname(__DIR__, 3).'/lib/legacy_logger.php');

// Snapshot create, restore and delete are paused. Snapshots copy the configured application schema but
// not its migration version, and the old restore dropped `public` and cleared public.core_catalog_version.
// These helpers keep their return shapes but never change the database. Existing snapshot schemas and
// profile rows are left as they are. Installing the clone functions belongs to the schema owner.
const PTS_SNAPSHOTS_UNAVAILABLE = 'Playthrough snapshots are unavailable.';

function pts_clone_function_is_current($definition): bool {
    return is_string($definition)
        && stripos($definition, 'OVERRIDING SYSTEM VALUE') !== false
        && stripos($definition, 'sync_schema_sequences(dest_schema)') !== false;
}

/**
 * Report whether the installed clone function is current. Read-only: it never installs functions.
 */
function pts_ensure_functions($conn): bool {
    $definition = \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::cloneFunctionDefinition($conn);
    return $definition !== false && pts_clone_function_is_current($definition);
}

/**
 * Verify the versioned playthrough metadata migration is available. Read-only: no DDL.
 */
function pts_metadata_schema_ready($conn): bool {
    return \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::metadataSchemaReady($conn);
}

/**
 * Sanitize a profile name to create a valid PostgreSQL schema name.
 * Rules: lowercase, alphanumeric + underscore only, max 63 chars
 */
function pts_sanitize_profile_name(string $name): string {
    // Convert to lowercase
    $name = strtolower($name);
    
    // Replace spaces and special chars with underscores
    $name = preg_replace('/[^a-z0-9_]/', '_', $name);
    
    // Remove consecutive underscores
    $name = preg_replace('/_+/', '_', $name);
    
    // Remove leading/trailing underscores
    $name = trim($name, '_');
    
    // Ensure it doesn't start with a number
    if (preg_match('/^[0-9]/', $name)) {
        $name = 'p_' . $name;
    }
    
    // Truncate to safe length (PostgreSQL allows 63, leave room for prefix)
    $name = substr($name, 0, 40);
    
    // Prefix with synth_profile_
    return 'synth_profile_' . $name;
}

/**
 * Check if a schema exists in the database.
 */
function pts_schema_exists($conn, string $schemaName): bool {
    return \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::schemaExists($conn, $schemaName);
}

/**
 * Clone a schema. Paused: always refuses without touching the database.
 * Returns ['success' => bool, 'error' => string]
 */
function pts_clone_schema($conn, string $sourceSchema, string $destSchema): array {
    return ['success' => false, 'error' => PTS_SNAPSHOTS_UNAVAILABLE];
}

/**
 * Drop a profile schema. Paused: always refuses without touching the database.
 * Returns ['success' => bool, 'error' => string]
 */
function pts_drop_schema($conn, string $schemaName): array {
    return ['success' => false, 'error' => PTS_SNAPSHOTS_UNAVAILABLE];
}

/**
 * Get the total size of a schema in bytes.
 * Returns 0 if schema doesn't exist or on error.
 */
function pts_get_schema_size($conn, string $schemaName): int {
    if (!pts_schema_exists($conn, $schemaName)) {
        return 0;
    }

    $size = \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::schemaSize($conn, $schemaName);
    if ($size === null) {
        Logger::warn("Failed to get schema size: " . \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::lastError($conn));
        return 0;
    }

    return $size;
}

/**
 * Recreate the public schema. Paused: always refuses without touching the database.
 */
function pts_recreate_public_schema($conn): bool {
    return false;
}

/**
 * Get metadata about a profile schema (table counts, record counts, etc.)
 * Returns array with stats or empty array on error.
 */
function pts_get_schema_metadata($conn, string $schemaName): array {
    if (!pts_schema_exists($conn, $schemaName)) {
        return [];
    }

    return \Synth\Core\DbManager\Dao\PlaythroughSnapshotDao::schemaMetadata($conn, $schemaName, [
        'player_name' => 'Unknown',
        'game' => 'Fallout',
        'eventlog_count' => 0,
        'worldknowledge_count' => 0,
        'last_gamets' => 0
    ]);
}

?>


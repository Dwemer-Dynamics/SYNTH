<?php

// The session audience statements of managers/ContextManager/Native/synth_audience_control.php and synth_control.php. They
// run on the caller's raw connection inside its READ COMMITTED transaction: nothing here connects, begins, commits or rolls
// back, and a failed statement still aborts the caller's transaction. Same SQL, parameters and failure messages as before.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Audience gate, session rows and the global mode on one connection. */
final class AudienceControlDao
{
    /**
     * Runs one statement inside the open transaction; throws 'audience_migration_missing' when its table or column is missing
     * and 'audience_query_failed' for any other failure.
     */
    public static function query(\PgSql\Connection $connection, string $sql, array $params): \PgSql\Result
    {
        if (pg_transaction_status($connection) !== PGSQL_TRANSACTION_INTRANS) {
            throw new \LogicException('audience_transaction_required');
        }
        if (!@pg_send_query_params($connection, $sql, $params) || !($result = pg_get_result($connection))) {
            throw new \RuntimeException('audience_query_failed');
        }
        while (pg_get_result($connection) !== false) {}
        $status = pg_result_status($result);
        if ($status === PGSQL_TUPLES_OK || $status === PGSQL_COMMAND_OK) return $result;
        // A missing column or table means the audience migration has not run; never create it here.
        $missing = in_array(pg_result_error_field($result, PGSQL_DIAG_SQLSTATE), ['42703', '42P01'], true);
        throw new \RuntimeException($missing ? 'audience_migration_missing' : 'audience_query_failed');
    }

    /** Which advisory locks this backend holds: the gate (gate), the gate exclusively (exclusive) and any other (other). */
    public static function heldLocks(\PgSql\Connection $connection, array $gateKeys): array|false
    {
        return pg_fetch_assoc(self::query($connection,
            "SELECT COALESCE(bool_or(gate), false) AS gate,
                COALESCE(bool_or(gate AND mode='ExclusiveLock'), false) AS exclusive,
                COALESCE(bool_or(NOT gate), false) AS other
           FROM (SELECT mode, classid=$1::oid AND objid=$2::oid AND objsubid=2 AS gate
                   FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid() AND granted) held",
            $gateKeys));
    }

    /** Takes the two-key audience gate for the rest of the transaction, shared or exclusive. */
    public static function lockGate(\PgSql\Connection $connection, array $gateKeys, bool $exclusive): void
    {
        $function = $exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
        self::query($connection, "SELECT {$function}($1::int4, $2::int4)", $gateKeys);
    }

    /** Takes the session advisory lock (hashtext(session_id)) for the rest of the transaction. */
    public static function lockSession(\PgSql\Connection $connection, string $sessionId): void
    {
        self::query($connection, 'SELECT pg_advisory_xact_lock(hashtext($1))', [$sessionId]);
    }

    /** The runtime session row with its audience fields, capability and stored mode, locked FOR UPDATE; or false. */
    public static function lockedSession(\PgSql\Connection $connection, string $sessionId): array|false
    {
        return pg_fetch_assoc(self::query($connection,
            "SELECT r.audience_intent, r.audience_reset_epoch, r.state, r.active_generation,
                r.capabilities ? 'dialogue.everyone' AS capable,
                (SELECT config_value AS value FROM public.core_config_setting WHERE scope = 'conf' AND config_key='synth_mode') AS mode
           FROM public.core_runtime_session r WHERE r.session_id=$1 FOR UPDATE OF r",
            [$sessionId]));
    }

    /** Stores the session generation's audience preference; the number of rows changed. */
    public static function setIntent(\PgSql\Connection $connection, string $sessionId, int $generation, string $intent): int
    {
        return pg_affected_rows(self::query($connection,
            "UPDATE public.core_runtime_session SET audience_intent=$3
              WHERE session_id=$1 AND active_generation=$2 AND state='active'",
            [$sessionId, $generation, $intent]));
    }

    /** Stores the global dialogue mode. */
    public static function storeMode(\PgSql\Connection $connection, string $mode): void
    {
        self::query($connection,
            "INSERT INTO public.core_config_setting (scope, config_key, config_value) VALUES ('conf', 'synth_mode', $1)
         ON CONFLICT (scope, config_key) DO UPDATE SET config_value=EXCLUDED.config_value",
            [$mode]);
    }

    /** Resets every active session to normal and advances its epoch; the number reset. */
    public static function resetActiveSessions(\PgSql\Connection $connection): int
    {
        return pg_affected_rows(self::query($connection,
            "UPDATE public.core_runtime_session
            SET audience_intent='normal', audience_reset_epoch=audience_reset_epoch+1
          WHERE state='active'",
            []));
    }
}

<?php

// Savepoints on the connection a caller holds inside its native request lock (rechat admission, selection, preparation,
// profile and receipt enrolment). Each method runs the same statement the callers ran and returns pg_query()'s result, so
// their checks and failure messages are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** SAVEPOINT, RELEASE SAVEPOINT and ROLLBACK TO SAVEPOINT on one connection. */
final class SavepointDao
{
    /** Opens a savepoint. */
    public static function open($connection, string $name): mixed
    {
        return @pg_query($connection, 'SAVEPOINT '.self::name($name));
    }

    /** Releases a savepoint. */
    public static function release($connection, string $name): mixed
    {
        return @pg_query($connection, 'RELEASE SAVEPOINT '.self::name($name));
    }

    /** Rolls back to a savepoint. */
    public static function rollbackTo($connection, string $name): mixed
    {
        return @pg_query($connection, 'ROLLBACK TO SAVEPOINT '.self::name($name));
    }

    // Savepoint names are fixed identifiers in the callers; anything else is a programming error.
    private static function name(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) !== 1) throw new \InvalidArgumentException('Invalid savepoint name');

        return $name;
    }
}

<?php

// Transaction control for code that owns a legacy-session transaction (installers, rollbacks, workers). Each call runs the
// same execQuery() statement the callers ran, so the result (false on failure, already logged) is unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** BEGIN, COMMIT and ROLLBACK on one legacy session. */
final class SessionTransactionDao
{
    public function __construct(private readonly object $db) {}

    /** Opens a transaction; false when the statement failed. */
    public function begin(): mixed
    {
        return $this->db->execQuery('BEGIN');
    }

    /** Commits the open transaction; false when the statement failed. */
    public function commit(): mixed
    {
        return $this->db->execQuery('COMMIT');
    }

    /**
     * Commits and confirms PostgreSQL reported COMMIT: on an aborted transaction COMMIT succeeds as a ROLLBACK. Engine-free
     * database doubles return a boolean, which counts as confirmed unless false.
     */
    public function commitAttested(): bool
    {
        $result = $this->db->execQuery('COMMIT');

        return !($result === false || ($result !== true && pg_result_status($result, PGSQL_STATUS_STRING) !== 'COMMIT'));
    }

    /** Rolls the open transaction back; false when the statement failed. */
    public function rollback(): mixed
    {
        return $this->db->execQuery('ROLLBACK');
    }

    /** Opens a savepoint of the open transaction (a fixed identifier). */
    public function savepoint(string $name): mixed
    {
        return $this->db->execQuery('SAVEPOINT '.self::name($name));
    }

    /** Releases a savepoint. */
    public function releaseSavepoint(string $name): mixed
    {
        return $this->db->execQuery('RELEASE SAVEPOINT '.self::name($name));
    }

    /** Rolls back to a savepoint. */
    public function rollbackToSavepoint(string $name): mixed
    {
        return $this->db->execQuery('ROLLBACK TO SAVEPOINT '.self::name($name));
    }

    // Savepoint names are fixed identifiers in the callers; anything else is a programming error.
    private static function name(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) !== 1) throw new \InvalidArgumentException('Invalid savepoint name');

        return $name;
    }
}

<?php

// Transaction control statements the workers and the local model setup run on the legacy session: the short dispatch
// reservations of workers/Memory and workers/Relationships, and the setup transaction of drivers/llm/Native/local_llm_setup.php.
// Each runs the statement text those files ran through the same session method, so results and failure logging are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Begins, bounds and ends transactions on one legacy session. */
final class SessionControlDao
{
    public function __construct(private readonly object $db) {}

    /** BEGIN; false when it failed. */
    public function begin(): bool
    {
        return $this->db->execQuery('BEGIN') !== false;
    }

    /** BEGIN ISOLATION LEVEL READ COMMITTED; false when it failed. */
    public function beginReadCommitted(): bool
    {
        return $this->db->execQuery('BEGIN ISOLATION LEVEL READ COMMITTED') !== false;
    }

    /** Bounds every statement of the open transaction to two seconds; false when it failed. */
    public function limitStatementTime(): bool
    {
        return $this->db->execQuery("SET LOCAL statement_timeout='2s'") !== false;
    }

    /** COMMIT; false when it failed. */
    public function commit(): bool
    {
        return $this->db->execQuery('COMMIT') !== false;
    }

    /** Rolls back whatever transaction is still open. */
    public function rollbackOpen(): void
    {
        if (!$this->db->isTransactionIdle()) $this->db->execQuery('ROLLBACK');
    }

    /** BEGIN through query(), as the local model setup ran it. */
    public function queryBegin(): mixed
    {
        return $this->db->query('BEGIN');
    }

    /** COMMIT through query(). */
    public function queryCommit(): mixed
    {
        return $this->db->query('COMMIT');
    }

    /** ROLLBACK through query(). */
    public function queryRollback(): mixed
    {
        return $this->db->query('ROLLBACK');
    }

    /** Tries the session advisory lock $lockId; the row fetchOne returns (column "locked"). */
    public function tryAdvisoryLock(int $lockId): mixed
    {
        return $this->db->fetchOne('SELECT pg_try_advisory_lock(' . $lockId . ') AS locked');
    }

    /** Releases the session advisory lock $lockId. */
    public function releaseAdvisoryLock(int $lockId): mixed
    {
        return $this->db->fetchOne('SELECT pg_advisory_unlock(' . $lockId . ') AS unlocked');
    }

    /** Tries the dynamic profile worker's queue lock; the rows fetchAll returns (column "acquired"). */
    public function tryDynamicProfileLock(): mixed
    {
        return $this->db->fetchAll("SELECT pg_try_advisory_lock(hashtext('synth_dynamic_profile_worker')) AS acquired");
    }

    /** Releases the dynamic profile worker's queue lock. */
    public function releaseDynamicProfileLock(): mixed
    {
        return $this->db->fetchAll("SELECT pg_advisory_unlock(hashtext('synth_dynamic_profile_worker')) AS released");
    }
}

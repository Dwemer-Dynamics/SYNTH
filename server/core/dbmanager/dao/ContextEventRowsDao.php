<?php

// core_context_event statements of the legacy lib/ files (the event logger and the relationship timeline stamp). They run on
// the legacy session itself (insert, fetchOne), so the native history lock, results and failures are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Writes and reads context events on one legacy session. */
final class ContextEventRowsDao
{
    public function __construct(private readonly object $db) {}

    /** A DAO bound to this legacy session. */
    public static function current(object $db): self
    {
        return new self($db);
    }

    /** Inserts one event row through the session's insert(), which serializes v2 native history; returns what insert() returns. */
    public function insert(array $row): mixed
    {
        return $this->db->insert('core_context_event', $row);
    }

    /** The newest infosave game time as a gamets row, as fetchOne returns it. */
    public function lastInfosaveRow(): mixed
    {
        return $this->db->fetchOne("SELECT MAX(gamets) AS gamets FROM core_context_event WHERE type = 'infosave'");
    }
}

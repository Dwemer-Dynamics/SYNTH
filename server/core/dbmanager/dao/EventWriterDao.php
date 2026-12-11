<?php

// The eventlog and director note rows the listener, context and memory managers write. Each goes through the legacy
// session's insert(), as before: a core_context_event row of a claimed native request is still published as native history
// under the request lock, and a failure still logs and returns false.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Writes event rows on one legacy session. */
final class EventWriterDao
{
    public function __construct(private readonly object $db) {}

    /** Writes one core_context_event row. */
    public function recordEvent(array $row): mixed
    {
        return $this->db->insert('core_context_event', $row);
    }

    /** Writes one native history row keyed by its utterance id once; false when the existing row was reused. */
    public function recordNativeHistoryOnce(array $row): bool
    {
        return $this->db->insertNativeHistoryOnce($row);
    }

    /** Writes one core_director_note row. */
    public function recordDirectorNote(array $row): mixed
    {
        return $this->db->insert('core_director_note', $row);
    }
}

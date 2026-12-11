<?php

// The rows ActionsManager writes for the game: queued plugin commands (core_response_log) and issued director actions
// (core_action_issued). Each goes through the legacy session's insert(), as before, so its logging and failure result
// (false) are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Writes action output rows on one legacy session. */
final class ActionOutputDao
{
    public function __construct(private readonly object $db) {}

    /** Queues one plugin command row in core_response_log. */
    public function queueResponse(array $row): mixed
    {
        return $this->db->insert('core_response_log', $row);
    }

    /** Records one issued action in core_action_issued. */
    public function recordIssued(array $row): mixed
    {
        return $this->db->insert('core_action_issued', $row);
    }
}

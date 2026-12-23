<?php

// The statements of the rolemaster processor (workers/Legacy/processors/rolemaster): the latest story recap, scene notes and
// the next game time. Each runs the statement those files ran through the same legacy session method, so results, logging
// and failures are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes rolemaster rows on one legacy session. */
final class RolemasterDao
{
    public function __construct(private readonly object $db) {}

    /** The newest story_summary director note, as fetchOne returns it. */
    public function latestStorySummary(): mixed
    {
        return $this->db->fetchOne("SELECT * FROM core_director_note where type='story_summary' ORDER BY rowid DESC LIMIT 1");
    }

    /** Adds one scenenote director note that lives $ttl seconds. */
    public function addSceneNote(int $ttl, mixed $data): mixed
    {
        return $this->db->insert(
            'core_director_note',
            array(
                'localts' => time(),
                'ttl' => $ttl,
                'type' => "scenenote",
                'data' => $data
            )
        );
    }

    /** One row: the highest gamets and ts of core_context_event plus one, as fetchAll returns it. */
    public function nextGameTime(): mixed
    {
        return $this->db->fetchAll("SELECT max(gamets)+1 as gamets, max(ts)+1 as ts FROM core_context_event "); // without order is faster, pgsql can use a better exec plan
    }

    /** The session's string escape, which the impersonation command applies to the speech it forwards. */
    public function escape(mixed $text): mixed
    {
        return $this->db->escape($text);
    }
}

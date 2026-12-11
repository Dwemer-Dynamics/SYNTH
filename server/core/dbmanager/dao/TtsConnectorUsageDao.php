<?php

// The two reads lib/settings.php uses to rank TTS connectors: how many profiles use each one and the player's chosen one. They
// run on the legacy session itself (fetchAll, fetchOne), so their results and failures are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads TTS connector usage on one legacy session. */
final class TtsConnectorUsageDao
{
    public function __construct(private readonly object $db) {}

    /** A DAO bound to this legacy session. */
    public static function current(object $db): self
    {
        return new self($db);
    }

    /** tts_connector_id and c (how many profiles use it) for every connector a profile uses. */
    public function profileCounts(): mixed
    {
        return $this->db->fetchAll(
                "SELECT tts_connector_id, COUNT(*) AS c
                 FROM core_profiles
                 WHERE tts_connector_id IS NOT NULL
                 GROUP BY tts_connector_id"
            );
    }

    /** The player's tts_connector_id setting row (value), as fetchOne returns it. */
    public function playerConnectorRow(): mixed
    {
        return $this->db->fetchOne("SELECT config_value AS value FROM public.core_config_setting WHERE scope = 'player' AND config_key = 'tts_connector_id' LIMIT 1");
    }
}

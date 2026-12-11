<?php

// The reads the LLM and TTS drivers make on the legacy session: the newer-player-input check of a streamed reply, TravelTo
// destination matching, the Quickstart local model connector and network settings, and the speaker voice lookups. Each is the
// statement those files ran, with the same literals and escaping, through the same session method, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads driver lookups on one legacy session. */
final class DriverLookupDao
{
    public function __construct(private readonly object $db) {}

    /** At most one user_input event newer than game timestamp $ts (rowid as N), as fetchAll returns it. */
    public function userInputAfter(mixed $ts): mixed
    {
        return $this->db->fetchAll("select rowid as N from core_context_event where type='user_input' and ts>$ts LIMIT 1"); // 2.1ms, faster than count(*)
    }

    /** The core_location_legacy row whose name is most similar to $name (name, sim, formid). */
    public function nearestLocation(mixed $name): mixed
    {
        $destinationName=$this->db->escape($name);
        return $this->db->fetchOne("SELECT name, similarity(name, '$destinationName') AS sim,formid FROM core_location_legacy ORDER BY sim DESC LIMIT 1");
    }

    /** The core_location_legacy row whose worldspace is most similar to $name (name, sim, formid). */
    public function nearestWorldspace(mixed $name): mixed
    {
        $destinationName=$this->db->escape($name);
        return $this->db->fetchOne("SELECT name, similarity(worldspace, '$destinationName') AS sim,formid FROM core_location_legacy ORDER BY sim DESC LIMIT 1");
    }

    /** The first connector Quickstart manages, as fetchOne returns it. */
    public function managedLocalConnector(): mixed
    {
        return $this->db->fetchOne("SELECT * FROM core_llm_connector WHERE metadata @> " .
            "'{\"quickstart_managed\":true}'::jsonb ORDER BY id LIMIT 1");
    }

    /** One conf-scope setting (column "value"), as fetchOne returns it. */
    public function confValue(mixed $key): mixed
    {
        return $this->db->fetchOne("SELECT config_value AS value FROM public.core_config_setting WHERE scope = 'conf' AND config_key=" . $this->db->escapeLiteral($key));
    }

    /** The voiceid of the NPC named $name (case-insensitive), as fetchOne returns it. */
    public function npcVoiceId(mixed $name): mixed
    {
        return $this->db->fetchOne(
            "SELECT voiceid FROM core_npc WHERE lower(npc_name) = lower('" . $this->db->escape($name) . "') LIMIT 1"
        );
    }

    /** The saved Voicetype/<codename> conf setting rows (column "value"), as fetchAll returns them. */
    public function voicetypeRows(mixed $codename): mixed
    {
        $cn=$this->db->escape("Voicetype/$codename");
        return $this->db->fetchAll("SELECT config_value AS value FROM public.core_config_setting WHERE scope = 'conf' AND config_key='$cn'");
    }
}

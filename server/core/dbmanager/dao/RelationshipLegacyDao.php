<?php

// The name-keyed reads and audit writes of the legacy relationship evaluator (managers/Relationships/Legacy): last listener,
// NPC by name, NPCs with relationship text and the relationship model's audit rows. Same SQL and literals on the same legacy
// session, so results are unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads NPC relationship sources and records relationship model calls on one legacy session. */
final class RelationshipLegacyDao
{
    public function __construct(private readonly object $db) {}

    /** The newest speech row of this speaker (its listener), as fetchOne returns it. */
    public function lastSpeechOf(mixed $speakerName): array
    {
        $escapedSpeaker = $this->db->escape($speakerName);

        return $this->db->fetchOne(
            "SELECT listener FROM core_speech WHERE speaker = '{$escapedSpeaker}' ORDER BY localts DESC LIMIT 1"
        );
    }

    /** The first NPC row with this exact name (its id), as fetchOne returns it. */
    public function npcIdByName(mixed $npcName): array
    {
        $escapedName = $this->db->escape($npcName);

        return $this->db->fetchOne(
            "SELECT id FROM core_npc WHERE npc_name = '" . $escapedName . "' LIMIT 1"
        );
    }

    /** The first NPC row with this exact name (id and extended_data), as fetchOne returns it. */
    public function npcExtendedByName(mixed $npcName): array
    {
        $escapedTarget = $this->db->escape($npcName);

        return $this->db->fetchOne(
            "SELECT id, extended_data FROM core_npc WHERE npc_name = '" . $escapedTarget . "' LIMIT 1"
        );
    }

    /** NPCs that have relationship text, by id. */
    public function npcsWithRelationshipText(int $limit): array
    {
        $query = "SELECT id, npc_name, relationships, extended_data
                  FROM core_npc
                  WHERE relationships IS NOT NULL AND relationships != ''
                  ORDER BY id
                  LIMIT " . $limit;

        return $this->db->fetchAll($query);
    }

    /** Records one relationship model call in core_audit_request. */
    public function recordAudit(array $row): mixed
    {
        return $this->db->insert('core_audit_request', $row);
    }
}

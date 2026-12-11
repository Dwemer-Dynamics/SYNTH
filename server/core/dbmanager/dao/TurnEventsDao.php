<?php

// The reads and rollback statements of managers/ListenerManager/TurnEvents.php: the last save marker, the rows removed when
// the player dies after it, and one bound NPC row. Same SQL and interpolation on the same legacy session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and rolls back turn event rows on one legacy session. */
final class TurnEventsDao
{
    public function __construct(private readonly object $db) {}

    /** The newest save marker row (its gamets). */
    public function lastSaveMarker(): array
    {
        return $this->db->fetchAll("select gamets from core_context_event where type='infosave' order by ts desc limit 1 offset 0");
    }

    /** Deletes the eventlog rows after the save. */
    public function deleteEventsAfter(mixed $lastSave): void
    {
        $this->db->delete("core_context_event", "gamets>$lastSave ");
    }

    /** Deletes the speech rows after the save. */
    public function deleteSpeechAfter(mixed $lastSave): void
    {
        $this->db->delete("core_speech", "gamets>$lastSave  ");
    }

    /** The summary memories after the save (gamets_truncated and uid), as fetchArray rows. */
    public function summaryMemoriesAfter(mixed $lastSave): array
    {
        $rows = [];
        $results = $this->db->query("select gamets_truncated,uid from core_memory where source_type='summary' AND gamets_truncated>$lastSave");
        while ($memoryRow = $this->db->fetchArray($results)) {
            $rows[] = $memoryRow;
        }

        return $rows;
    }

    /** Deletes the memories and memory log rows after the save. */
    public function deleteMemoriesAfter(mixed $lastSave): void
    {
        $this->db->delete("core_memory", "gamets_truncated>$lastSave  ");
        $this->db->delete("core_memory_log", "gamets>$lastSave  ");
    }

    /** Marks every sent dialogue response unsent again. */
    public function markDialogueResponsesUnsent(): void
    {
        $this->db->update("core_response_log", "sent=0", "sent=1 and (action='synth_dialogue_response')");
    }

    /** The session's escape() of a name, as the RenameNPC command payload has always carried it. */
    public function escapedName(mixed $name): mixed
    {
        return $this->db->escape($name);
    }

    /** The NPC row bound to this actor identity, as fetchOne returns it. */
    public function boundNpc(mixed $npcId, mixed $actorIdentityId): array
    {
        return $this->db->fetchOne('SELECT * FROM public.core_npc WHERE id=' . intval($npcId)
            . ' AND actor_identity_id=' . intval($actorIdentityId) . ' LIMIT 1');
    }
}

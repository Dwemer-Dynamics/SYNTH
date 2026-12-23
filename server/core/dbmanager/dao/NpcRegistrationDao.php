<?php

// The NPC registration write of managers/NpcRegistration/ActorProfileRegistration.php: the base form id the game reports.
// Same SQL and escaping on the same legacy session.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Writes registration fields of core_npc on one legacy session. */
final class NpcRegistrationDao
{
    public function __construct(private readonly object $db) {}

    /** Stores the reported base form id of one NPC. */
    public function setBase(int $npcId, string $base): void
    {
        $this->db->execQuery("
                UPDATE public.core_npc
                SET base = '" . $this->db->escape($base) . "'
                WHERE id = " . $npcId . "
            ");
    }
}

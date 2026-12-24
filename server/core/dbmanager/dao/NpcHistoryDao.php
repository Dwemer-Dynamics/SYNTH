<?php

// Reads core_npc_history. Writes stay with the statements that own them, so this DAO only reads and holds no lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNpcHistory;

/** Finds rows of core_npc_history. */
class NpcHistoryDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int $historyId): ?AbstractNpcHistory
    {
        return $this->fresh()->find(AbstractNpcHistory::class, $historyId);
    }

    /**
     * The SYNTH NPCs page's evolution report (R13d; formerly ui/core/npc_report.php): each distinct personality of one NPC
     * name, oldest first, with its backstory in front, at most $limit texts. @return list<string>
     */
    public function personalityEvolution(string $npcName, int $limit = 200): array
    {
        $texts = $this->connection()->fetchFirstColumn(
            "SELECT coalesce(npc_static_bio, '') || chr(10) || personality FROM (
                SELECT personality, npc_static_bio, created, ROW_NUMBER() OVER (PARTITION BY personality ORDER BY created) AS rn
                FROM public.core_npc_history WHERE npc_name = ?
            ) AS sub WHERE rn = 1 AND coalesce(personality, '') <> '' ORDER BY created LIMIT " . max(1, $limit),
            [$npcName]
        );

        return array_values(array_map('strval', $texts));
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractNpcHistory> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractNpcHistory::class)->findBy([], ['historyId' => 'ASC'], max(1, $limit)));
    }
}

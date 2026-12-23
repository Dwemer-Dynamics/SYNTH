<?php

// core_npc and core_npc_history statements of the legacy lib/ files (player-name sync and the relationship timeline stamp).
// Each statement is the one those files ran, on the same legacy session (fetchOne, execQuery), so results and failures are
// unchanged.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and stamps NPC rows on one legacy session. */
final class NpcRowsDao
{
    public function __construct(private readonly object $db) {}

    /** A DAO bound to this legacy session. */
    public static function current(object $db): self
    {
        return new self($db);
    }

    /** A row when some NPC carries this name (ignoring case), else what fetchOne returns for no row. */
    public function withName(string $name): mixed
    {
        $escaped = $this->db->escape($name);
        return $this->db->fetchOne(
                "SELECT 1 FROM core_npc WHERE LOWER(npc_name) = LOWER('{$escaped}') LIMIT 1"
            );
    }

    /** The NPC's actor_identity_id row, as fetchOne returns it. */
    public function actorIdentityRow(int $npcId): mixed
    {
        return $this->db->fetchOne('SELECT actor_identity_id FROM core_npc WHERE id='.$npcId);
    }

    /** Sets gamets_last_updated; false when the statement failed. */
    public function stampGamets(int $npcId, float $gamets): bool
    {
        return $this->db->execQuery(
                "UPDATE core_npc SET gamets_last_updated = {$gamets} WHERE id = {$npcId}"
            ) !== false;
    }

    /** The NPC's extended_data row, as fetchOne returns it. */
    public function extendedDataRow(int $npcId): mixed
    {
        return $this->db->fetchOne(
                "SELECT extended_data FROM core_npc WHERE id = {$npcId} LIMIT 1"
            );
    }

    /**
     * The newest core_npc_history extended_data row for this NPC (no newer than $gamets when it is above 0), preferring
     * relationship snapshots, then infosave ones, at the same game time; as fetchOne returns it.
     */
    public function latestHistoryRow(int $npcId, float $gamets): mixed
    {
        $eligibleClause = $gamets > 0
                ? "AND (gamets_last_updated <= {$gamets} OR gamets_last_updated IS NULL)"
                : '';
        $historyQuery = "SELECT extended_data
                FROM core_npc_history
                WHERE npc_id = {$npcId} {$eligibleClause}
                ORDER BY gamets_last_updated DESC NULLS LAST,
                    CASE
                        WHEN extended_data ->> '_synth_history_source' LIKE 'relationship%' THEN 2
                        WHEN extended_data ->> '_synth_history_source' = 'infosave' THEN 1
                        ELSE 0
                    END DESC,
                    created DESC, history_id DESC
                LIMIT 1";
        return $this->db->fetchOne($historyQuery);
    }
}

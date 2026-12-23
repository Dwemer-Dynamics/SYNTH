<?php

// Reads and writes core_npc_profile_refresh_request: the NPC editor's "Update now", one row per NPC, answered by the next
// game profile_refresh that includes the NPC. Each write is one statement, so none needs a transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractNpcProfileRefreshRequest;

/** "Update now" requests of NPC profiles. */
final class NpcProfileRefreshRequestDao
{
    use UsesEntityManager;

    // A request the game has not answered within this time is no longer sent.
    public const LIFETIME_MINUTES = 10;

    /** One row by its NPC id, or null. */
    public function find(int $npcId): ?AbstractNpcProfileRefreshRequest
    {
        return $this->fresh()->find(AbstractNpcProfileRefreshRequest::class, $npcId);
    }

    /** Stores a new request for the NPC, replacing an older one. */
    public function request(int $npcId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_npc_profile_refresh_request (npc_id, requested_at) VALUES (?, now()) '
            . 'ON CONFLICT (npc_id) DO UPDATE SET requested_at = now()',
            [$npcId]
        );
    }

    /** Whether the NPC's request was sent with this protocol request. */
    public function sentWith(int $npcId, string $requestId): bool
    {
        return (bool) $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_npc_profile_refresh_request WHERE npc_id = ? AND sent_request_id = ?',
            [$npcId, $requestId]
        );
    }

    /**
     * Marks the waiting requests of these NPCs as sent with this protocol request and returns their NPC ids. A request is
     * waiting when it is newer than its last answer and younger than LIFETIME_MINUTES; a retry of the request that
     * answered it claims it again.
     *
     * @param list<int> $npcIds
     * @return list<int>
     */
    public function claim(array $npcIds, string $requestId): array
    {
        if ($npcIds === []) {
            return [];
        }
        $rows = $this->connection()->fetchFirstColumn(
            'UPDATE public.core_npc_profile_refresh_request SET sent_at = now(), sent_request_id = ? '
            . 'WHERE npc_id = ANY(CAST(? AS integer[])) AND (sent_at IS NULL OR sent_at < requested_at OR sent_request_id = ?) '
            . "AND requested_at > now() - ? * INTERVAL '1 minute' RETURNING npc_id",
            [$requestId, '{' . implode(',', array_map('intval', $npcIds)) . '}', $requestId, self::LIFETIME_MINUTES]
        );

        return array_map('intval', $rows);
    }
}

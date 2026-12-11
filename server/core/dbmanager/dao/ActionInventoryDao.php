<?php

// The rechat ancestry read of the action inventory (managers/ActionsManager/Native/synth_action_inventory.php). It runs on
// the connection of the caller's native request lock, as before.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads the reserved rechat edge of an inventory request. */
final class ActionInventoryDao
{
    /** The reserved, prepared rechat edge of this request in its chain, or false when there is none; throws when unreadable. */
    public static function reservedRechatEdge($connection, array $event): array|false
    {
        $result = @pg_query_params($connection, "SELECT d.chain_id,d.parent_request_id,d.parent_line_id,d.parent_response_sha256
                FROM public.core_rechat_continuation d JOIN public.core_rechat_selection s USING(session_id,request_id)
                JOIN public.core_rechat_chain c ON c.id=d.chain_id AND c.session_id=d.session_id
                WHERE d.session_id=$1 AND d.request_id=$2 AND d.status='reserved'
                    AND s.prepared_at IS NOT NULL AND s.role IN ('npc','narrator')
                    AND c.generation=$3 AND c.context_sequence=$4 AND c.turn_id=$5 AND c.runtime_variant=$6",
            [$event['session_id'], $event['request_id'], $event['generation'], $event['context_sequence'], $event['turn_id'], $event['runtime_variant']]);
        if (!$result) throw new \RuntimeException('action_inventory_rechat_selection_query_failed');

        return pg_fetch_assoc($result);
    }
}

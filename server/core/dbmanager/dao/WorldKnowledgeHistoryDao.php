<?php

// The dialogue history reads of world knowledge retrieval (managers/WorldKnowledgeManager/TurnWorldKnowledge.php): the claimed
// request check and the saved native dialogue lines, both on the connection of the caller's native request lock, and the legacy
// event log lines on the legacy session. Statements, parameters and failure messages are the ones that class used.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads the recent dialogue lines world knowledge retrieval matches against. */
final class WorldKnowledgeHistoryDao
{
    /**
     * True when this exact request still owns its active turn and context snapshot. $canonical is the event's canonical JSON;
     * $ownsTurn also requires the session's active turn to be this one.
     */
    public static function requestOwnsTurn($connection, array $event, string $canonical, bool $ownsTurn): bool
    {
        $result = @pg_query_params($connection, "SELECT 1
                    FROM public.core_request_execution e JOIN public.core_protocol_event p USING(session_id,request_id)
                    JOIN public.core_runtime_session r ON r.session_id=e.session_id
                    JOIN public.core_runtime_context c ON c.session_id=e.session_id AND c.generation=e.generation
                        AND c.snapshot_sequence=$4
                    WHERE e.session_id=$1 AND e.request_id=$2 AND e.generation=$3 AND e.turn_id=$5
                        AND e.state IN ('claimed','streaming','complete') AND p.canonical_event=$6::jsonb
                        AND p.event_sha256=$7 AND e.request_sha256=p.event_sha256
                        AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type
                        AND r.active_generation=e.generation AND r.state='active' AND r.playthrough_id=c.playthrough_id
                        AND r.runtime_variant=$8
                        AND ($9::boolean=false OR (r.active_turn_id=e.turn_id AND r.active_turn_sequence=c.snapshot_sequence))",
            [$event['session_id'], $event['request_id'], $event['generation'], $event['context_sequence'],
                $event['turn_id'], $canonical, hash('sha256', $canonical), $event['runtime_variant'],
                $ownsTurn ? 't' : 'f']);
        if (!$result) throw new \RuntimeException('worldknowledge_history_owner_read_failed');

        return (bool) pg_fetch_assoc($result);
    }

    /**
     * The newest saved native dialogue rows (type, data) of this runtime variant, newest first. $scope is the native history CTE
     * (synth_protocol_history_cte); $chatOnly keeps only NPC lines.
     */
    public static function nativeDialogue($connection, string $scope, bool $chatOnly, int $limit, string $runtimeVariant): array
    {
        $types = $chatOnly ? "('chat')" : "('inputtext','inputtext_s','chat','rechat')";
        $result = @pg_query_params($connection, $scope . "SELECT n.type,n.data FROM native_history n
                    JOIN public.core_history_event h ON h.id=n.history_event_id
                    JOIN public.core_protocol_event p ON p.session_id=h.session_id AND p.request_id=h.request_id
                        AND p.generation=h.generation
                    WHERE n.type IN {$types} AND octet_length(n.data) BETWEEN 1 AND 16384
                        AND p.canonical_event->>'runtime_variant'=$1
                    ORDER BY n.history_event_id DESC LIMIT {$limit}", [$runtimeVariant]);
        if (!$result) throw new \RuntimeException('worldknowledge_history_read_failed');
        $rows = [];
        while ($row = pg_fetch_assoc($result)) $rows[] = $row;

        return $rows;
    }

    /** The newest six legacy dialogue rows matching $peopleWhere (ContextEventDao::peopleMatchSql), as fetchAll returns them. */
    public static function legacyDialogue(object $db, string $peopleWhere): mixed
    {
        return $db->fetchAll("SELECT type, data FROM core_context_event WHERE type IN ('inputtext','chat','rechat')"
            . " AND {$peopleWhere} ORDER BY rowid DESC LIMIT 6");
    }
}

<?php

// The relationship statements of workers/Relationships that read through a caller-built visibility CTE: dedicated response
// and interaction pair discovery, the evaluated-response checks and the evaluation rechecks. Each runs on the connection of
// the caller's native request lock with the statement, parameters and failure messages those files used; the CTE builders
// stay with their callers.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads relationship responses and results visible to one native request. */
final class RelationshipVisibilityDao
{
    /**
     * The oldest dedicated-mode response visible to the event that no locked actor, saved result, frozen evaluation or newer
     * result has taken, sampled by relationships.update_chance; null when there is none. $cte is the caller's relationship
     * visibility CTE; $playerOnly keeps only replies addressed by the current target to the player.
     */
    public static function nextDedicatedResponse($connection, string $cte, bool $playerOnly, array $event, mixed $updateChance): ?int
    {
        $responseScope=$playerOnly ? "AND response.response_payload->>'schema'='synth.relationship.response.v3'
                AND EXISTS(SELECT 1 FROM native_ancestry n JOIN public.core_runtime_context c ON c.session_id=n.session_id
                    AND c.generation=n.generation AND c.snapshot_sequence=n.snapshot_sequence,
                    jsonb_array_elements(CASE WHEN jsonb_typeof(response.response_payload->'entries')='array'
                        THEN response.response_payload->'entries' ELSE '[]'::jsonb END) WITH ORDINALITY entry(value,ordinality)
                    WHERE n.depth=1 AND entry.ordinality<=256 AND entry.value#>>'{routing,availability}'='addressed'
                        AND upper(entry.value#>>'{speaker,form_id}')=upper(c.context_payload#>>'{target,form_id}')
                        AND lower(entry.value#>>'{speaker,origin_plugin}')=lower(c.context_payload#>>'{target,origin_plugin}')
                        AND entry.value#>>'{speaker,playthrough_id}'=c.playthrough_id
                        AND upper(entry.value#>>'{routing,listener,form_id}')=upper(c.context_payload#>>'{player,form_id}')
                        AND lower(entry.value#>>'{routing,listener,origin_plugin}')=lower(c.context_payload#>>'{player,origin_plugin}')
                        AND entry.value#>>'{routing,listener,playthrough_id}'=c.playthrough_id)" : '';
        $result=@pg_query_params($connection,$cte."
                SELECT response.history_event_id FROM relationship_response_evidence response
                WHERE response.response_payload->>'evaluation_mode'='dedicated' $responseScope
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_actor_control control
                        JOIN public.core_protocol_event origin ON origin.session_id=response.session_id AND origin.request_id=response.request_id
                        WHERE control.actor_identity_id=response.actor_identity_id AND (control.locked OR origin.id<=control.barrier_event_id))
                    AND NOT EXISTS(SELECT 1 FROM native_relationship_results r WHERE r.response_history_event_id=response.history_event_id)
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_evaluation i
                        WHERE i.response_history_event_id=response.history_event_id AND i.session_id=$1 AND i.generation=$2 AND i.context_sequence::text=$3)
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_result r JOIN public.core_relationship_evaluation i ON i.id=r.evaluation_id
                        WHERE i.response_history_event_id=response.history_event_id AND i.session_id=$1 AND i.generation=$2
                            AND r.history_event_id>(SELECT history_event_id FROM public.core_runtime_context
                                WHERE session_id=$1 AND generation=$2 AND snapshot_sequence::text=$3))
                    -- relationships.update_chance: each reply is in or out once and for all, so a skipped one is never retried.
                    AND ($4::integer>=100 OR ((hashtext(response.history_event_id::text)::bigint%100)+100)%100<$4::integer)
                ORDER BY response.history_event_id LIMIT 1",[$event['session_id'],$event['generation'],strval($event['context_sequence']),
            $updateChance]);
        if (!$result) throw new \RuntimeException('Unable to discover dedicated relationship response');
        $row=pg_fetch_assoc($result);
        return $row ? intval($row['history_event_id']) : null;
    }

    /**
     * The first response of this request by the replying actor with an addressed, present listener whose pair is not locked
     * and not yet evaluated on a reachable timeline: history_event_id, listener_id and entry_index, or null. $cte is the
     * caller's protocol history CTE followed by its response evidence CTE.
     */
    public static function nextInteractionPair($connection, string $cte, array $event, mixed $responderId): ?array
    {
        $result=@pg_query_params($connection,$cte."
                SELECT response.history_event_id,listener.id AS listener_id,MIN(entry.ordinality-1) AS entry_index
                FROM relationship_response_evidence response
                JOIN native_ancestry current ON current.depth=1
                JOIN public.core_runtime_context c ON c.session_id=current.session_id AND c.generation=current.generation AND c.snapshot_sequence=current.snapshot_sequence
                JOIN public.core_protocol_event owner ON owner.session_id=$1 AND owner.request_id=$5 AND owner.generation=$2 AND owner.turn_id=$3
                JOIN public.core_protocol_event source ON source.session_id=response.session_id AND source.request_id=response.request_id
                JOIN public.core_actor_identity replying ON replying.id=$6::bigint AND replying.game='fo4' AND replying.playthrough_id=c.playthrough_id
                CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(response.response_payload->'entries')='array'
                    THEN response.response_payload->'entries' ELSE '[]'::jsonb END) WITH ORDINALITY entry(value,ordinality)
                JOIN public.core_actor_identity listener ON listener.game='fo4' AND listener.playthrough_id=c.playthrough_id
                    AND upper(listener.full_form_id)=upper(entry.value#>>'{routing,listener,form_id}')
                    AND lower(listener.origin_plugin)=lower(entry.value#>>'{routing,listener,origin_plugin}')
                LEFT JOIN public.core_relationship_actor_control speaker_control ON speaker_control.actor_identity_id=replying.id
                LEFT JOIN public.core_relationship_actor_control listener_control ON listener_control.actor_identity_id=listener.id
                WHERE response.response_payload->>'schema'='synth.relationship.response.v3' AND response.response_payload->>'evaluation_mode'='dedicated'
                    AND entry.ordinality<=256 AND entry.value#>>'{routing,availability}'='addressed'
                    AND response.actor_identity_id=replying.id
                    AND response.session_id=$1 AND response.request_id=$5
                    AND response.generation=$2 AND response.context_sequence::text=$4
                    AND upper(entry.value#>>'{speaker,form_id}')=upper(replying.full_form_id)
                    AND lower(entry.value#>>'{speaker,origin_plugin}')=lower(replying.origin_plugin)
                    AND entry.value#>>'{speaker,playthrough_id}'=c.playthrough_id AND entry.value#>>'{routing,listener,playthrough_id}'=c.playthrough_id
                    AND listener.id<>replying.id AND listener.id<>c.player_identity_id
                    AND (listener.id=c.target_identity_id OR c.audience_identity_ids @> jsonb_build_array(listener.id))
                    AND EXISTS(SELECT 1 FROM jsonb_array_elements(jsonb_build_array(c.context_payload->'target')
                        ||COALESCE(c.context_payload->'audience','[]'::jsonb)) actor
                        WHERE upper(actor->>'form_id')=upper(listener.full_form_id) AND lower(actor->>'origin_plugin')=lower(listener.origin_plugin)
                            AND actor->>'playthrough_id'=c.playthrough_id)
                    AND ((NOT COALESCE(speaker_control.locked,false) AND owner.id>COALESCE(speaker_control.barrier_event_id,0)
                            AND source.id>COALESCE(speaker_control.barrier_event_id,0))
                        OR (NOT COALESCE(listener_control.locked,false) AND owner.id>COALESCE(listener_control.barrier_event_id,0)
                            AND source.id>COALESCE(listener_control.barrier_event_id,0)))
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_interaction_evaluation i WHERE i.response_history_event_id=response.history_event_id
                        AND i.listener_identity_id=listener.id AND i.session_id=$1 AND i.generation=$2 AND i.context_sequence::text=$4)
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_interaction_result result
                        JOIN public.core_relationship_interaction_evaluation i ON i.id=result.interaction_id
                        JOIN public.core_history_event h ON h.id=result.history_event_id
                        WHERE i.response_history_event_id=response.history_event_id AND i.listener_identity_id=listener.id
                            AND ((h.session_id=$1 AND h.generation=$2) OR EXISTS(SELECT 1 FROM native_history_scopes scope
                                WHERE scope.session_id=h.session_id AND scope.generation=h.generation AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff)))
                    AND NOT EXISTS(SELECT 1 FROM public.core_relationship_result result JOIN public.core_relationship_evaluation i ON i.id=result.evaluation_id
                        JOIN public.core_history_event h ON h.id=result.history_event_id
                        WHERE i.response_history_event_id=response.history_event_id AND i.input_payload->'subjects' @> jsonb_build_array(jsonb_build_object('subject_id',listener.id))
                            AND ((h.session_id=$1 AND h.generation=$2) OR EXISTS(SELECT 1 FROM native_history_scopes scope
                                WHERE scope.session_id=h.session_id AND scope.generation=h.generation AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff)))
                GROUP BY response.history_event_id,listener.id ORDER BY response.history_event_id,listener.id LIMIT 1",
                [$event['session_id'],$event['generation'],$event['turn_id'],(string)$event['context_sequence'],$event['request_id'],$responderId]);
        if (!$result) throw new \RuntimeException('Unable to discover NPC interaction');
        return pg_fetch_assoc($result) ?: null;
    }

    /** True when an interaction result for the response and one of the listeners is on a reachable timeline of the event. */
    public static function pairedResponseConsumed($connection, string $cte, int $responseId, array $listenerIds, array $event): bool
    {
        $result=@pg_query_params($connection,$cte."
        SELECT 1 FROM public.core_relationship_interaction_result result
        JOIN public.core_relationship_interaction_evaluation i ON i.id=result.interaction_id
        JOIN public.core_history_event h ON h.id=result.history_event_id
        WHERE i.response_history_event_id=$1 AND i.listener_identity_id=ANY($2::bigint[])
            AND (EXISTS(SELECT 1 FROM native_history_scopes scope WHERE scope.session_id=h.session_id
                AND scope.generation=h.generation AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff)
                OR (h.session_id=$3 AND h.generation=$4)) LIMIT 1",
        [$responseId,'{'.implode(',',array_unique($listenerIds)).'}',$event['session_id'],$event['generation']]);
        if (!$result) throw new \RuntimeException('Unable to check paired response consumption');
        return pg_fetch_assoc($result)!==false;
    }

    /** True when the speaker's own evaluation of the response already covered the listener on a reachable timeline. */
    public static function speakerResponseConsumed($connection, string $cte, mixed $responseId, mixed $speakerId, mixed $listenerId, array $event): bool
    {
        $result=@pg_query_params($connection,$cte."
            SELECT 1 FROM public.core_relationship_result r JOIN public.core_relationship_evaluation i ON i.id=r.evaluation_id
            JOIN public.core_history_event h ON h.id=r.history_event_id
            WHERE i.response_history_event_id=$1 AND i.actor_identity_id=$2
                AND i.input_payload->'subjects' @> jsonb_build_array(jsonb_build_object('subject_id',$5::bigint)) AND (
                EXISTS(SELECT 1 FROM native_history_scopes scope WHERE scope.session_id=h.session_id AND scope.generation=h.generation
                    AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff) OR (h.session_id=$3 AND h.generation=$4)) LIMIT 1",
            [$responseId,$speakerId,$event['session_id'],$event['generation'],$listenerId]);
        if (!$result) throw new \RuntimeException('Unable to verify single-speaker response consumption');
        return pg_fetch_assoc($result)!==false;
    }

    /** Every column of one response in $view (relationship_response_candidates or _evidence), or null. */
    public static function response($connection, string $cte, string $view, int $responseId): ?array
    {
        $result=@pg_query_params($connection,$cte
            .'SELECT * FROM '.$view.' WHERE history_event_id=$1',[$responseId]);
        if (!$result) throw new \RuntimeException('Unable to resolve relationship evaluation response');
        return pg_fetch_assoc($result) ?: null;
    }

    /** True when a visible relationship result already consumed the response; $failure is the message thrown when the read fails. */
    public static function resultRecorded($connection, string $cte, mixed $responseId, string $failure): bool
    {
        $result=@pg_query_params($connection,$cte
            .'SELECT 1 FROM native_relationship_results WHERE response_history_event_id=$1',[$responseId]);
        if (!$result) throw new \RuntimeException($failure);
        return pg_fetch_assoc($result)!==false;
    }

    /** The payload and candidate hash of the actor's response in $view, or null. */
    public static function responseCandidate($connection, string $cte, string $view, mixed $responseId, mixed $actorId): ?array
    {
        $result=@pg_query_params($connection,$cte
            .'SELECT response_payload,candidate_sha256 FROM '.$view.' WHERE history_event_id=$1 AND actor_identity_id=$2',
            [$responseId,$actorId]);
        if (!$result) throw new \RuntimeException('Unable to recheck relationship evaluation response');
        return pg_fetch_assoc($result) ?: null;
    }

    /** The evaluation's source history ids that are still visible, in order. @return list<int> */
    public static function visibleSourceIds($connection, string $cte, int $evaluationId): array
    {
        $result=@pg_query_params($connection,$cte
            .'SELECT d.history_event_id FROM public.core_relationship_evaluation_source d
                JOIN relationship_visible_sources s USING(history_event_id) WHERE d.evaluation_id=$1 ORDER BY d.history_event_id',[$evaluationId]);
        if (!$result) throw new \RuntimeException('Unable to recheck relationship evaluation sources');
        return array_map('intval',array_column(pg_fetch_all($result),'history_event_id'));
    }
}

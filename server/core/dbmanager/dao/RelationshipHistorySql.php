<?php

// The relationship SQL text the native relationship readers share (managers/Relationships/Native): the graph scopes, the
// visible relationship CTE, response evidence and delivery proof, the responder joins, the pair evidence and the interaction,
// manual and result state CTEs. Moved verbatim; the Native functions stay as call-throughs and keep their input checks.
// The history CTE and history rows come from NativeHistorySql. Callers run the text through a DAO.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Builds the native relationship CTEs as SQL text. */
final class RelationshipHistorySql
{
    /** The relationship graph scopes over native_ancestry. */
    public static function graphScope(): string
    {
        return ", relationship_graph_readers(actor_identity_id) AS (
            SELECT reader_identity_id::bigint FROM native_ancestry WHERE depth=1
            UNION
            SELECT CASE WHEN i.speaker_identity_id=reader.actor_identity_id THEN i.listener_identity_id ELSE i.speaker_identity_id END
            FROM relationship_graph_readers reader JOIN public.core_relationship_interaction_evaluation i
                ON i.speaker_identity_id=reader.actor_identity_id OR i.listener_identity_id=reader.actor_identity_id
            JOIN public.core_relationship_interaction_result result ON result.interaction_id=i.id
            JOIN public.core_history_event h ON h.id=result.history_event_id
            JOIN native_history_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff
        ), relationship_graph_scopes AS MATERIALIZED (
            SELECT scope.session_id,scope.generation,scope.playthrough_id,reader.actor_identity_id AS reader_identity_id,
                scope.reader_player_id,scope.cutoff
            FROM native_history_scopes scope CROSS JOIN relationship_graph_readers reader
            JOIN public.core_actor_identity actor ON actor.id=reader.actor_identity_id AND actor.game='fo4'
            WHERE actor.playthrough_id=scope.playthrough_id
        ) ";
    }

    /** The relationship graph, revision candidates and result state after the reader's $historyCte; $sourceHistoryIds were checked by the caller. */
    public static function visible(object $db, array $event, string $historyCte, bool $admitCurrentResponse=false, ?array $sourceHistoryIds=null): string
    {
        // Validate existing relationship edges and explicitly requested sources without scanning all dialogue.
        // Keep the full history projection for callers that request raw sources.
        $dependencySources='';
        if ($sourceHistoryIds!==null) {
            $dependencySources=", relationship_graph_dependency_sources(history_event_id) AS MATERIALIZED (
                SELECT source_history_event_id FROM public.core_relationship_revision_source
                UNION SELECT history_event_id FROM public.core_relationship_evaluation_source
                UNION SELECT unnest(ARRAY[".implode(',',$sourceHistoryIds)."]::bigint[])
            ) ";
        }
        return $historyCte.self::graphScope()
            .$dependencySources.\Synth\Core\DbManager\Dao\NativeHistorySql::historyRows(true)
            .\Synth\Core\DbManager\Dao\NativeHistorySql::historyRows(true,false,true,true,limitRelationshipSources:$sourceHistoryIds!==null)
            .self::responseEvidence($db,$event,$admitCurrentResponse,true)
            .", relationship_response_evidence AS (
            SELECT * FROM relationship_graph_responses WHERE actor_identity_id IN (SELECT reader_identity_id FROM native_ancestry WHERE depth=1)
        ), relationship_response_candidates AS (
            SELECT * FROM relationship_graph_responses_candidates WHERE actor_identity_id IN (SELECT reader_identity_id FROM native_ancestry WHERE depth=1)
        ), relationship_graph_sources AS MATERIALIZED (
            SELECT DISTINCT history_event_id,reader_identity_id AS actor_identity_id FROM relationship_graph_source_history
            WHERE type IN ('inputtext','inputtext_s','chat','backgroundchat','narration')
                AND delivery_state IN ('received','emitted','spoken','presented')
            UNION SELECT history_event_id,actor_identity_id FROM relationship_graph_responses
        ), relationship_visible_sources AS MATERIALIZED (
            SELECT history_event_id FROM relationship_graph_sources WHERE actor_identity_id IN (SELECT reader_identity_id FROM native_ancestry WHERE depth=1)
        ), relationship_revision_history AS MATERIALIZED (
            SELECT h.* FROM public.core_history_event h
            JOIN public.core_relationship_revision revision ON revision.history_event_id=h.id
            WHERE EXISTS (SELECT 1 FROM relationship_graph_scopes scope
                WHERE scope.session_id=h.session_id AND scope.generation=h.generation
                    AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=revision.actor_identity_id
                    AND h.id<=scope.cutoff)
        ), relationship_candidates AS MATERIALIZED (
            SELECT r.*,h.playthrough_id FROM public.core_relationship_revision r
            JOIN relationship_revision_history h ON h.id=r.history_event_id
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND h.id<=scope.cutoff AND r.actor_identity_id=scope.reader_identity_id
            JOIN public.core_runtime_context origin ON origin.session_id=h.session_id
                AND origin.generation=h.generation AND origin.snapshot_sequence=h.context_sequence
                AND origin.playthrough_id=h.playthrough_id AND origin.target_identity_id=r.actor_identity_id
            WHERE h.event_payload->>'type'='relationship_state'
                AND r.affinity IS NOT NULL AND r.relationship_type IS NOT NULL
                AND r.interaction_result_history_event_id IS NULL
                AND r.details=COALESCE(h.event_payload->'relationship_details','{}'::jsonb)
                AND r.input_payload->'prior'=COALESCE(to_jsonb(r.prior_history_event_id),'null'::jsonb)
                AND COALESCE(r.input_payload->'evaluation_result','null'::jsonb)=COALESCE(to_jsonb(r.result_history_event_id),'null'::jsonb)
                AND jsonb_typeof(r.input_payload->'sources')='array'
                AND EXISTS (SELECT 1 FROM public.core_relationship_revision_source d WHERE d.relationship_history_event_id=r.history_event_id)
                AND (SELECT count(*) FROM public.core_relationship_revision_source d WHERE d.relationship_history_event_id=r.history_event_id)
                    =jsonb_array_length(CASE WHEN jsonb_typeof(r.input_payload->'sources')='array' THEN r.input_payload->'sources' ELSE '[]'::jsonb END)
                AND NOT EXISTS (SELECT 1 FROM public.core_relationship_revision_source d
                    WHERE d.relationship_history_event_id=r.history_event_id AND (
                        NOT (r.input_payload->'sources' @> jsonb_build_array(d.source_history_event_id)) OR NOT (
                        EXISTS(SELECT 1 FROM relationship_graph_sources s WHERE s.history_event_id=d.source_history_event_id AND s.actor_identity_id=r.actor_identity_id)
                        OR EXISTS(SELECT 1 FROM relationship_gift_fact_sources fact WHERE fact.history_event_id=d.source_history_event_id
                            AND fact.actor_identity_id=r.actor_identity_id AND fact.result_history_event_id=r.result_history_event_id))))
        ) ".self::resultState();
    }

    /** The relationship response evidence CTEs; $db escapes the current request when it is admitted. */
    public static function responseEvidence($db, array $event, bool $admitCurrentResponse=false, bool $relationshipGraph=false): string
    {
        $scopes=$relationshipGraph ? 'relationship_graph_scopes' : 'native_history_scopes';
        $evidence=$relationshipGraph ? 'relationship_graph_responses' : 'relationship_response_evidence';
        $candidates=$evidence.'_candidates';
        $current=$admitCurrentResponse ? '(h.session_id='.$db->escapeLiteral($event['session_id'])
            .' AND h.generation='.intval($event['generation']).' AND h.request_id='.$db->escapeLiteral($event['request_id'])
            .' AND h.context_sequence='.intval($event['context_sequence']).')' : 'FALSE';
        // Resolve retained response history once before expanding saved reader scopes.
        return ", {$evidence}_history AS MATERIALIZED (
            SELECT h.* FROM public.core_history_event h
            JOIN public.core_relationship_response_input input ON input.history_event_id=h.id
            WHERE EXISTS (SELECT 1 FROM $scopes scope
                WHERE scope.session_id=h.session_id AND scope.generation=h.generation
                    AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=input.actor_identity_id
                    AND (h.id<=scope.cutoff OR $current))
        ), $candidates AS MATERIALIZED (
            SELECT i.*,h.generation,h.context_sequence,h.playthrough_id,
                encode(sha256(convert_to(i.response_payload::text,'UTF8')),'hex') AS candidate_sha256,
                ".self::delivery('h','i.response_payload','scope.cutoff','i.actor_identity_id',$current)." AS delivery_eligible
            FROM public.core_relationship_response_input i
            JOIN {$evidence}_history h ON h.id=i.history_event_id AND h.session_id=i.session_id AND h.request_id=i.request_id
            JOIN $scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=i.actor_identity_id
                AND (h.id<=scope.cutoff OR $current)
            JOIN public.core_runtime_context c ON c.session_id=h.session_id AND c.generation=h.generation
                AND c.snapshot_sequence=h.context_sequence AND c.playthrough_id=h.playthrough_id
            JOIN public.core_request_execution e ON e.session_id=h.session_id AND e.request_id=h.request_id AND e.generation=h.generation
                AND ((e.state='complete' AND (encode(sha256(e.response_body),'hex')=i.response_sha256
                    OR (e.event_type IN ('input_text','input_audio') AND e.completed_at IS NOT NULL AND e.response_body IS NULL
                        AND e.error_code IN ('turn_cancelled','request_cancelled') AND h.id<=scope.cutoff)))
                    OR (e.event_type='action_result' AND e.state='cancelled' AND e.completed_at IS NOT NULL AND e.response_body IS NULL
                        AND e.error_code IN ('turn_cancelled','request_cancelled') AND h.id<=scope.cutoff
                        AND EXISTS(SELECT 1 FROM public.core_relationship_evaluation gift
                            JOIN public.core_relationship_result result ON result.evaluation_id=gift.id
                            JOIN public.core_worker_job job ON job.id=result.job_id AND job.relationship_evaluation_id=gift.id
                                AND job.job_type='relationship' AND job.state='ready' AND job.session_id=e.session_id
                                AND job.request_id=e.request_id AND job.generation=e.generation AND job.turn_id=e.turn_id
                                AND job.payload->>'schema'='synth.relationship.gift-job.v1'
                            JOIN public.core_history_event saved ON saved.id=result.history_event_id
                                AND saved.session_id=h.session_id AND saved.generation=h.generation AND saved.request_id=h.request_id
                                AND saved.context_sequence=h.context_sequence AND saved.playthrough_id=h.playthrough_id
                            WHERE gift.response_history_event_id=h.id AND gift.actor_identity_id=i.actor_identity_id
                                AND gift.session_id=h.session_id AND gift.request_id=h.request_id AND gift.generation=h.generation
                                AND gift.context_sequence=h.context_sequence
                                AND (gift.input_payload->'response'=i.response_payload OR (
                                    gift.input_payload->'gift_only'='true'::jsonb
                                    AND gift.input_payload->>'response_candidate_sha256'=encode(sha256(convert_to(i.response_payload::text,'UTF8')),'hex')
                                    AND gift.input_payload->'response'=(i.response_payload-'delivery_lines')||jsonb_build_object('entries','[]'::jsonb)
                                    AND gift.input_payload#>'{received_gift,fact}'=i.response_payload->'verified_gift'))
                                AND gift.input_payload->'owner'=i.response_payload->'request'
                                AND gift.input_payload#>>'{received_gift,fact,action_id}'=i.response_payload->>'verified_gift_action_id'
                                AND gift.input_payload#>>'{received_gift,fact,schema}' IN ('synth.player-gift.v1','synth.player-gift-batch.v1')
                                AND saved.event_payload->>'type'='relationship_result' AND saved.event_payload->>'delivery_state'='derived'
                                AND saved.event_payload->>'evaluation_sha256'=gift.input_sha256
                                AND gift.input_sha256=encode(sha256(convert_to(gift.input_payload::text,'UTF8')),'hex')
                                AND saved.event_payload->>'result_sha256'=encode(sha256(convert_to(result.result_payload::text,'UTF8')),'hex')
                                AND saved.id>h.id AND saved.id<=scope.cutoff)))
            JOIN public.core_protocol_event p ON p.session_id=e.session_id AND p.request_id=e.request_id
                AND p.generation=e.generation AND p.turn_id=e.turn_id AND p.event_type=e.event_type AND p.event_sha256=e.request_sha256
            WHERE h.event_payload->>'type'='relationship_response' AND h.event_payload->>'delivery_state'='derived'
                AND ".self::responder('p.canonical_event','i.actor_identity_id',self::responderContext('p.canonical_event'))."
                AND i.response_sha256=h.event_payload->>'response_sha256'
                AND encode(sha256(convert_to(i.response_payload::text,'UTF8')),'hex')=h.event_payload->>'response_payload_sha256'
                AND i.response_payload->>'schema' IN ('synth.relationship.response.v2','synth.relationship.response.v3')
                AND i.response_payload->'request'=p.canonical_event AND i.response_payload->>'request_sha256'=p.event_sha256
                AND p.canonical_event->>'session_id'=h.session_id AND p.canonical_event->>'request_id'=h.request_id
                AND p.canonical_event->>'generation'=h.generation::text AND p.canonical_event->>'turn_id'=e.turn_id
                AND p.canonical_event->>'type'=e.event_type
                AND p.canonical_event->>'context_sequence'=h.context_sequence::text
                AND p.canonical_event->>'runtime_variant'=".$db->escapeLiteral($event['runtime_variant'])."
                AND jsonb_typeof(i.response_payload->'input_events')='array'
                AND CASE WHEN jsonb_typeof(i.response_payload->'input_events')='array' THEN
                    jsonb_array_length(i.response_payload->'input_events')=CASE WHEN e.event_type IN ('input_text','input_audio') THEN 1 ELSE 0 END
                    AND jsonb_array_length(i.response_payload->'input_events')=(SELECT count(*) FROM public.core_relationship_response_source d
                        WHERE d.response_history_event_id=i.history_event_id)
                    AND NOT EXISTS (
                        SELECT 1 FROM jsonb_array_elements(i.response_payload->'input_events') item
                        WHERE NOT EXISTS (
                            SELECT 1 FROM public.core_relationship_response_source d JOIN public.core_history_event raw ON raw.id=d.source_history_event_id
                            WHERE d.response_history_event_id=i.history_event_id AND to_jsonb(raw.id)=item->'id' AND raw.id<h.id
                                AND raw.session_id=h.session_id AND raw.generation=h.generation AND raw.request_id=h.request_id
                                AND raw.context_sequence=h.context_sequence AND raw.playthrough_id=h.playthrough_id
                                AND raw.event_payload=item->'event' AND raw.event_payload->>'type' IN ('inputtext','inputtext_s')
                                AND (raw.event_payload->>'delivery_state' IS NULL OR raw.event_payload->>'delivery_state'='received')
                        )
                    ) ELSE FALSE END
        ), $evidence AS MATERIALIZED (
            SELECT * FROM $candidates WHERE delivery_eligible
        ) ";
    }

    /** The delivery proof predicate of one history row for a relationship reader. */
    public static function delivery(string $history, string $payload, string $cutoff, string $reader, string $current='FALSE'): string
    {
        $proof=\Synth\Core\DbManager\Dao\NativeHistorySql::receiptSpeechJoin('heard','heard_scene','heard_event','heard_proof');
        return "(NOT ($payload ? 'delivery_lines') OR CASE WHEN jsonb_typeof($payload->'delivery_lines')='array' THEN
            jsonb_array_length($payload->'delivery_lines') BETWEEN 1 AND 256 AND NOT EXISTS (
                SELECT 1 FROM jsonb_array_elements($payload->'delivery_lines') dependency(value)
                WHERE jsonb_typeof(dependency.value)<>'string' OR NOT EXISTS (
                    SELECT 1 FROM public.core_history_event heard
                    JOIN public.core_runtime_context heard_scene ON heard_scene.session_id=heard.session_id
                        AND heard_scene.generation=heard.generation
                        AND heard_scene.snapshot_sequence=COALESCE(heard.scene_context_sequence,heard.context_sequence)
                        AND heard_scene.playthrough_id=heard.playthrough_id
                    CROSS JOIN LATERAL jsonb_to_record(heard.event_payload) heard_event(type text,data text,utterance_id text,delivery_state text)
                    $proof
                    WHERE heard.session_id=$history.session_id AND heard.request_id=$history.request_id
                        AND heard.generation=$history.generation AND heard.context_sequence=$history.context_sequence
                        AND heard.playthrough_id=$history.playthrough_id AND (heard.id<=$cutoff OR $current)
                        AND heard_proof.proof->>'line_id'=dependency.value#>>'{}'
                        AND ($reader=heard_scene.player_identity_id OR $reader=heard_scene.target_identity_id
                            OR heard_scene.audience_identity_ids @> jsonb_build_array($reader))
                        AND (NOT (heard.event_payload ? 'synth_dialogue_hearer_ids')
                            OR (jsonb_typeof(heard.event_payload->'synth_dialogue_hearer_ids')='array'
                                AND heard.event_payload->'synth_dialogue_hearer_ids' @> jsonb_build_array($reader)))
                )
            ) ELSE FALSE END)";
    }

    /** The saved context row a relationship responder is checked against. */
    public static function responderContext(string $event): string
    {
        return "(SELECT captured.context_payload FROM public.core_protocol_event context_owner
            JOIN public.core_runtime_context captured ON captured.session_id=context_owner.session_id
                AND captured.generation=context_owner.generation
                AND captured.snapshot_sequence=CASE WHEN jsonb_exists(($event)->'capabilities','dialogue.rechat.scene')
                    AND ($event)->>'type'='trigger' AND ($event)#>>'{payload,kind}'='rechat'
                    THEN CASE WHEN jsonb_typeof(($event)#>'{payload,scene_context_sequence}')='number'
                        AND ($event)#>>'{payload,scene_context_sequence}' ~ '^[1-9][0-9]{0,15}$'
                        THEN (($event)#>>'{payload,scene_context_sequence}')::bigint ELSE NULL END
                    ELSE CASE WHEN ($event)->>'context_sequence' ~ '^[1-9][0-9]{0,15}$'
                        THEN (($event)->>'context_sequence')::bigint ELSE NULL END END
            WHERE context_owner.session_id=($event)->>'session_id' AND context_owner.request_id=($event)->>'request_id'
                AND context_owner.generation::text=($event)->>'generation' AND context_owner.turn_id=($event)->>'turn_id'
                AND context_owner.event_type=($event)->>'type' AND context_owner.canonical_event=($event))";
    }

    /** The verified responder join of a relationship response. */
    public static function responder(string $event, string $actorId, string $context): string
    {
        return "EXISTS (SELECT 1 FROM public.core_protocol_event responder_owner
            JOIN public.core_request_execution responder_execution ON responder_execution.session_id=responder_owner.session_id
                AND responder_execution.request_id=responder_owner.request_id AND responder_execution.generation=responder_owner.generation
                AND responder_execution.turn_id=responder_owner.turn_id AND responder_execution.event_type=responder_owner.event_type
                AND responder_execution.request_sha256=responder_owner.event_sha256
            JOIN public.core_runtime_session responder_runtime ON responder_runtime.session_id=responder_owner.session_id
                AND responder_runtime.runtime_variant=responder_owner.canonical_event->>'runtime_variant' AND responder_runtime.game='fo4'
            JOIN public.core_runtime_context responder_root ON responder_root.session_id=responder_owner.session_id
                AND responder_root.generation=responder_owner.generation AND responder_root.playthrough_id=responder_runtime.playthrough_id
                AND responder_root.snapshot_sequence=CASE WHEN ($event)->>'context_sequence' ~ '^[1-9][0-9]{0,15}$'
                    THEN (($event)->>'context_sequence')::bigint ELSE NULL END
            JOIN public.core_actor_identity responder_actor ON responder_actor.id=($actorId) AND responder_actor.game='fo4'
                AND responder_actor.playthrough_id=responder_root.playthrough_id AND responder_actor.id<>responder_root.player_identity_id
            LEFT JOIN public.core_rechat_selection responder_selection ON responder_selection.session_id=responder_owner.session_id
                AND responder_selection.request_id=responder_owner.request_id
            LEFT JOIN public.core_rechat_continuation responder_continuation ON responder_continuation.session_id=responder_owner.session_id
                AND responder_continuation.request_id=responder_owner.request_id
            LEFT JOIN public.core_rechat_chain responder_chain ON responder_chain.id=responder_continuation.chain_id
                AND responder_chain.session_id=responder_owner.session_id
            WHERE responder_owner.session_id=($event)->>'session_id' AND responder_owner.request_id=($event)->>'request_id'
                AND responder_owner.generation::text=($event)->>'generation' AND responder_owner.turn_id=($event)->>'turn_id'
                AND responder_owner.event_type=($event)->>'type' AND responder_owner.canonical_event=($event)
                AND ($event)->>'protocol_version'='2'
                AND ($event)->>'session_id'=responder_owner.session_id AND ($event)->>'request_id'=responder_owner.request_id
                AND ($event)->>'generation'=responder_owner.generation::text AND ($event)->>'turn_id'=responder_owner.turn_id
                AND ($context)=".self::responderContext($event)."
                AND ($context)->>'playthrough_id'=responder_actor.playthrough_id
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(jsonb_build_array(($context)->'target')
                    ||CASE WHEN jsonb_typeof(($context)->'audience')='array' THEN ($context)->'audience' ELSE '[]'::jsonb END) captured_actor
                    WHERE upper(captured_actor->>'form_id')=upper(responder_actor.full_form_id)
                        AND lower(captured_actor->>'origin_plugin')=lower(responder_actor.origin_plugin)
                        AND captured_actor->>'playthrough_id'=responder_actor.playthrough_id)
                AND ((NOT (COALESCE(($event)->>'type','')='trigger' AND COALESCE(($event)#>>'{payload,kind}','')='rechat')
                        AND responder_actor.id=responder_root.target_identity_id
                        AND upper(($context)#>>'{target,form_id}')=upper(responder_actor.full_form_id)
                        AND lower(($context)#>>'{target,origin_plugin}')=lower(responder_actor.origin_plugin))
                    OR (($event)->>'type'='trigger' AND ($event)#>>'{payload,kind}'='rechat'
                        AND ($event)->'capabilities' @> '[\"dialogue.turn_ownership\",\"dialogue.rechat.ownership\"]'::jsonb
                        AND responder_selection.role='npc' AND responder_selection.prepared_at IS NOT NULL
                        AND responder_selection.actor_identity_id=responder_actor.id
                        AND upper(responder_selection.identity->>'form_id')=upper(responder_actor.full_form_id)
                        AND lower(responder_selection.identity->>'origin_plugin')=lower(responder_actor.origin_plugin)
                        AND responder_selection.identity->>'playthrough_id'=responder_actor.playthrough_id
                        AND responder_continuation.status='reserved'
                        AND responder_continuation.parent_request_id=($event)#>>'{payload,reply_to_request_id}'
                        AND responder_continuation.parent_line_id=($event)#>>'{payload,reply_to_line_id}'
                        AND responder_chain.generation=responder_owner.generation AND responder_chain.turn_id=responder_owner.turn_id
                        AND responder_chain.context_sequence=responder_root.snapshot_sequence
                        AND responder_chain.runtime_variant=responder_runtime.runtime_variant AND responder_chain.policy->'private'='false'::jsonb
                        AND responder_chain.policy->>'source_profile_id' ~ '^[1-9][0-9]*$'
                        AND responder_chain.policy->>'source_actor_identity_id' ~ '^[1-9][0-9]*$'
                        AND CASE WHEN jsonb_exists(($event)->'capabilities','dialogue.rechat.scene') THEN
                            jsonb_typeof(($context)->'snapshot_sequence')='number'
                            AND CASE WHEN ($context)->>'snapshot_sequence' ~ '^[1-9][0-9]{0,15}$'
                                THEN (($context)->>'snapshot_sequence')::bigint ELSE NULL END>responder_root.snapshot_sequence
                            AND EXISTS(SELECT 1 FROM public.core_runtime_context fresh
                                WHERE fresh.session_id=responder_owner.session_id AND fresh.generation=responder_owner.generation
                                    AND fresh.playthrough_id=responder_root.playthrough_id AND fresh.context_payload=($context)
                                    AND fresh.player_identity_id=responder_root.player_identity_id
                                    AND fresh.received_at BETWEEN responder_execution.claimed_at-interval '10 seconds' AND responder_execution.claimed_at)
                            ELSE NOT jsonb_exists(($event)->'payload','scene_context_sequence') END))
        )";
    }

    /** The pair evidence CTEs behind interaction results. */
    public static function pairEvidence(): string
    {
        return ", interaction_result_owners AS MATERIALIZED (
            SELECT i.*,owner.state AS owner_state,owner.error_code AS owner_error,owner.response_body AS owner_body,
                owner.claimed_at AS owner_claimed_at,protocol.canonical_event AS owner_event,
                c.context_payload AS owner_context,c.player_identity_id AS owner_player_identity_id,
                c.target_identity_id AS owner_target_identity_id,c.audience_identity_ids AS owner_audience_identity_ids
            FROM interaction_result_base i
            JOIN public.core_worker_job j ON j.id=i.job_id AND j.relationship_interaction_id=i.interaction_id AND j.state='ready'
                AND j.job_type='relationship' AND j.relationship_evaluation_id IS NULL AND j.memory_batch_id IS NULL
                AND j.session_id=i.session_id AND j.request_id=i.request_id AND j.generation=i.generation
                AND j.actor_identity_id=i.speaker_identity_id AND j.payload->>'context_sequence'=i.context_sequence::text
            JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                AND c.snapshot_sequence=i.context_sequence AND c.playthrough_id=i.playthrough_id
            JOIN public.core_request_execution owner ON owner.session_id=i.session_id AND owner.request_id=i.request_id
                AND owner.generation=i.generation AND owner.turn_id=j.turn_id
            JOIN public.core_protocol_event protocol ON protocol.session_id=i.session_id AND protocol.request_id=i.request_id
                AND protocol.generation=i.generation AND protocol.turn_id=j.turn_id AND protocol.event_type=owner.event_type
                AND protocol.event_sha256=owner.request_sha256 AND protocol.canonical_event=i.input_payload->'owner'
                AND ".self::responder('protocol.canonical_event','i.speaker_identity_id',"i.input_payload->'context'")."
        ), interaction_rechat_response AS MATERIALIZED (
            SELECT i.*,receipt.response_payload AS pair_response_payload,receipt.history_event_id AS owner_response_history_event_id
            FROM interaction_result_owners i
            JOIN public.core_runtime_session runtime ON runtime.session_id=i.session_id AND runtime.playthrough_id=i.playthrough_id
                AND runtime.game='fo4' AND runtime.runtime_variant=i.owner_event->>'runtime_variant'
            JOIN public.core_relationship_response_input receipt ON receipt.session_id=i.session_id
                AND receipt.request_id=i.request_id AND receipt.actor_identity_id=i.speaker_identity_id
            JOIN public.core_history_event speech ON speech.id=receipt.history_event_id AND speech.session_id=i.session_id
                AND speech.generation=i.generation AND speech.context_sequence=i.context_sequence AND speech.request_id=i.request_id
                AND speech.playthrough_id=i.playthrough_id AND speech.id<i.history_event_id
            WHERE i.owner_event->>'protocol_version'='2' AND i.owner_event->>'type'='trigger'
                AND i.owner_event#>>'{payload,kind}'='rechat' AND i.owner_event->>'runtime_variant'='flat'
                AND i.owner_event->'capabilities' @> '[\"dialogue.turn_ownership\",\"dialogue.rechat.ownership\"]'::jsonb
                AND i.owner_event->>'session_id'=i.session_id AND i.owner_event->>'request_id'=i.request_id
                AND i.owner_event->>'generation'=i.generation::text AND i.owner_event->>'context_sequence'=i.context_sequence::text
                AND speech.event_payload->>'type'='relationship_response' AND speech.event_payload->>'delivery_state'='derived'
                AND speech.event_payload->>'response_sha256'=receipt.response_sha256
                AND speech.event_payload->>'response_payload_sha256'=encode(sha256(convert_to(receipt.response_payload::text,'UTF8')),'hex')
                AND receipt.response_payload->>'schema'='synth.relationship.response.v3'
                AND EXISTS(SELECT 1 FROM relationship_graph_scopes delivery_scope
                    WHERE delivery_scope.session_id=i.session_id AND delivery_scope.generation=i.generation
                        AND delivery_scope.playthrough_id=i.playthrough_id AND delivery_scope.reader_identity_id=i.speaker_identity_id
                        AND ".self::delivery('speech','receipt.response_payload','delivery_scope.cutoff','i.speaker_identity_id').")
                AND receipt.response_payload->'request'=i.owner_event
                AND receipt.response_payload->>'request_sha256'=(SELECT p.event_sha256 FROM public.core_protocol_event p
                    WHERE p.session_id=i.session_id AND p.request_id=i.request_id)
                AND receipt.response_payload->'input_events'='[]'::jsonb
                AND NOT EXISTS(SELECT 1 FROM public.core_relationship_response_source source WHERE source.response_history_event_id=receipt.history_event_id)
                AND ((i.owner_state='complete' AND encode(sha256(i.owner_body),'hex')=receipt.response_sha256)
                    OR (i.owner_state='cancelled' AND i.owner_body IS NULL AND i.owner_error IN ('turn_cancelled','request_cancelled')))
        ), interaction_rechat_prepared AS MATERIALIZED (
            SELECT i.*,selection.identity AS reply_identity,continuation.parent_request_id AS proven_parent_request_id,
                continuation.parent_line_id AS proven_parent_line_id,continuation.parent_response_sha256 AS proven_parent_response_sha256
            FROM interaction_rechat_response i
            JOIN public.core_rechat_selection selection ON selection.session_id=i.session_id AND selection.request_id=i.request_id
                AND selection.role='npc' AND selection.prepared_at IS NOT NULL AND selection.actor_identity_id=i.speaker_identity_id
            JOIN public.core_rechat_continuation continuation ON continuation.session_id=selection.session_id
                AND continuation.request_id=selection.request_id AND continuation.status='reserved'
                AND continuation.parent_request_id=i.owner_event#>>'{payload,reply_to_request_id}'
                AND continuation.parent_line_id=i.owner_event#>>'{payload,reply_to_line_id}'
            JOIN public.core_rechat_chain chain ON chain.id=continuation.chain_id AND chain.session_id=i.session_id
                AND chain.generation=i.generation AND chain.context_sequence=i.context_sequence
                AND chain.turn_id=i.owner_event->>'turn_id' AND chain.runtime_variant=i.owner_event->>'runtime_variant'
                -- A later round may close the chain; the original reserved/public proof remains historical.
            WHERE chain.policy->'private'='false'::jsonb
                AND chain.policy->>'source_profile_id' ~ '^[1-9][0-9]*$'
                AND chain.policy->>'source_actor_identity_id' ~ '^[1-9][0-9]*$'
                AND selection.identity=i.input_payload#>'{interaction,participants,speaker}'
                AND selection.identity->>'playthrough_id'=i.playthrough_id
        ), interaction_rechat_parent AS MATERIALIZED (
            SELECT i.*,parent.canonical_event AS parent_event,parent.event_sha256 AS parent_event_sha256,
                parent_owner.state AS parent_execution_state,parent_owner.error_code AS parent_execution_error,
                parent_owner.response_body AS parent_execution_body,parent_owner.event_type AS parent_execution_type
            FROM interaction_rechat_prepared i
            JOIN public.core_actor_identity speaker ON speaker.id=i.speaker_identity_id AND speaker.game='fo4'
                AND speaker.playthrough_id=i.playthrough_id AND upper(speaker.full_form_id)=upper(i.reply_identity->>'form_id')
                AND lower(speaker.origin_plugin)=lower(i.reply_identity->>'origin_plugin')
                AND speaker.playthrough_id=i.reply_identity->>'playthrough_id'
            JOIN public.core_actor_identity player ON player.id=i.owner_player_identity_id AND player.game='fo4'
                AND player.playthrough_id=i.playthrough_id AND upper(player.full_form_id)=upper(i.owner_context#>>'{player,form_id}')
                AND lower(player.origin_plugin)=lower(i.owner_context#>>'{player,origin_plugin}')
                AND player.playthrough_id=i.owner_context#>>'{player,playthrough_id}'
            JOIN public.core_request_execution parent_owner ON parent_owner.session_id=i.session_id
                AND parent_owner.request_id=i.proven_parent_request_id AND parent_owner.generation=i.generation
                AND parent_owner.turn_id=i.owner_event->>'turn_id'
            JOIN public.core_protocol_event parent ON parent.session_id=parent_owner.session_id AND parent.request_id=parent_owner.request_id
                AND parent.generation=parent_owner.generation AND parent.turn_id=parent_owner.turn_id
                AND parent.event_type=parent_owner.event_type AND parent.event_sha256=parent_owner.request_sha256
            WHERE parent.canonical_event->>'protocol_version'='2'
                AND parent.canonical_event->>'session_id'=i.session_id AND parent.canonical_event->>'request_id'=parent.request_id
                AND parent.canonical_event->>'generation'=i.generation::text
                AND parent.canonical_event->>'turn_id'=i.owner_event->>'turn_id'
                AND parent.canonical_event->>'context_sequence'=i.context_sequence::text
                AND parent.canonical_event->>'runtime_variant'=i.owner_event->>'runtime_variant'
                AND parent.canonical_event->>'type'=parent_owner.event_type AND parent_owner.event_type IN ('input_text','input_audio','trigger','activate')
                AND (parent_owner.event_type<>'activate' OR parent.canonical_event#>>'{payload,source}'='manual')
                AND parent.canonical_event->'capabilities' @> '[\"dialogue.turn_ownership\"]'::jsonb
        ), interaction_rechat_provenance AS MATERIALIZED (
            SELECT i.* FROM interaction_rechat_parent i
            JOIN public.core_relationship_response_input parent_receipt ON parent_receipt.session_id=i.session_id
                AND parent_receipt.request_id=i.proven_parent_request_id AND parent_receipt.response_sha256=i.proven_parent_response_sha256
            JOIN public.core_actor_identity parent_actor ON parent_actor.id=parent_receipt.actor_identity_id
                AND parent_actor.game='fo4' AND parent_actor.playthrough_id=i.playthrough_id
            JOIN public.core_history_event parent_speech ON parent_speech.id=parent_receipt.history_event_id
                AND parent_speech.session_id=i.session_id AND parent_speech.generation=i.generation
                AND parent_speech.context_sequence=i.context_sequence AND parent_speech.request_id=i.proven_parent_request_id
                AND parent_speech.playthrough_id=i.playthrough_id AND parent_speech.id<i.owner_response_history_event_id
            JOIN public.core_dialogue_route route ON route.session_id=i.session_id AND route.request_id=i.proven_parent_request_id
                AND route.generation=i.generation AND route.context_sequence=i.context_sequence AND route.line_id=i.proven_parent_line_id
            WHERE parent_speech.event_payload->>'type'='relationship_response' AND parent_speech.event_payload->>'delivery_state'='derived'
                AND ".self::responder('i.parent_event','parent_receipt.actor_identity_id',self::responderContext('i.parent_event'))."
                AND parent_speech.event_payload->>'response_sha256'=parent_receipt.response_sha256
                AND parent_speech.event_payload->>'response_payload_sha256'=encode(sha256(convert_to(parent_receipt.response_payload::text,'UTF8')),'hex')
                AND parent_receipt.response_payload->'request'=i.parent_event
                AND parent_receipt.response_payload->>'request_sha256'=i.parent_event_sha256
                AND parent_receipt.response_payload->>'schema' IN ('synth.relationship.response.v2','synth.relationship.response.v3')
                AND EXISTS(SELECT 1 FROM relationship_graph_scopes delivery_scope
                    WHERE delivery_scope.session_id=i.session_id AND delivery_scope.generation=i.generation
                        AND delivery_scope.playthrough_id=i.playthrough_id AND delivery_scope.reader_identity_id=i.speaker_identity_id
                        AND ".self::delivery('parent_speech','parent_receipt.response_payload','delivery_scope.cutoff','i.speaker_identity_id').")
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(parent_receipt.response_payload->'entries')='array'
                    THEN parent_receipt.response_payload->'entries' ELSE '[]'::jsonb END) entry
                    WHERE upper(entry#>>'{speaker,form_id}')=upper(route.speaker->>'form_id')
                        AND lower(entry#>>'{speaker,origin_plugin}')=lower(route.speaker->>'origin_plugin')
                        AND entry#>>'{speaker,playthrough_id}'=i.playthrough_id)
                AND CASE WHEN jsonb_typeof(parent_receipt.response_payload->'input_events')='array' THEN
                    jsonb_array_length(parent_receipt.response_payload->'input_events')=CASE WHEN i.parent_execution_type IN ('input_text','input_audio') THEN 1 ELSE 0 END
                    AND jsonb_array_length(parent_receipt.response_payload->'input_events')=(SELECT count(*) FROM public.core_relationship_response_source source
                        WHERE source.response_history_event_id=parent_receipt.history_event_id)
                    AND NOT EXISTS(SELECT 1 FROM jsonb_array_elements(parent_receipt.response_payload->'input_events') item WHERE NOT EXISTS(
                        SELECT 1 FROM public.core_relationship_response_source source JOIN public.core_history_event raw ON raw.id=source.source_history_event_id
                        WHERE source.response_history_event_id=parent_receipt.history_event_id AND to_jsonb(raw.id)=item->'id' AND raw.id<parent_speech.id
                            AND raw.session_id=i.session_id AND raw.generation=i.generation AND raw.request_id=i.proven_parent_request_id
                            AND raw.context_sequence=i.context_sequence AND raw.playthrough_id=i.playthrough_id
                            AND raw.event_payload=item->'event' AND raw.event_payload->>'type' IN ('inputtext','inputtext_s')
                            AND (raw.event_payload->>'delivery_state' IS NULL OR raw.event_payload->>'delivery_state'='received')))
                    ELSE FALSE END
                AND ((i.parent_execution_state='complete' AND encode(sha256(i.parent_execution_body),'hex')=parent_receipt.response_sha256)
                    OR (i.parent_execution_state IN ('complete','cancelled') AND i.parent_execution_body IS NULL
                        AND i.parent_execution_error IN ('turn_cancelled','request_cancelled')))
                AND upper(route.speaker->>'form_id')=upper(i.owner_event#>>'{payload,actor,form_id}')
                AND lower(route.speaker->>'origin_plugin')=lower(i.owner_event#>>'{payload,actor,origin_plugin}')
                AND route.speaker->>'playthrough_id'=i.playthrough_id
                AND upper(route.speaker->>'form_id')=upper(parent_actor.full_form_id)
                AND lower(route.speaker->>'origin_plugin')=lower(parent_actor.origin_plugin)
        ), interaction_result_execution AS MATERIALIZED (
            SELECT i.*,c.context_payload AS original_context,c.player_identity_id,c.target_identity_id,c.audience_identity_ids,
                CASE WHEN rechat.history_event_id IS NOT NULL THEN rechat.reply_identity ELSE c.context_payload->'target' END AS effective_speaker_identity,
                -- Legacy deferred evaluations may refer to older speech. Prove the evaluator's
                -- own prepared response independently, then require the older source's saved proof.
                CASE WHEN rechat.history_event_id IS NOT NULL THEN
                    CASE WHEN i.response_history_event_id=rechat.owner_response_history_event_id
                        THEN rechat.pair_response_payload ELSE response.response_payload END
                    WHEN i.owner_state='complete' AND response.history_event_id IS NOT NULL
                        AND i.input_payload->'context'=i.owner_context THEN response.response_payload END AS pair_response_payload
            FROM interaction_result_owners i
            LEFT JOIN interaction_rechat_provenance rechat ON rechat.history_event_id=i.history_event_id
            LEFT JOIN relationship_graph_responses response ON response.history_event_id=i.response_history_event_id
                AND response.actor_identity_id=i.speaker_identity_id
            JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                AND c.playthrough_id=i.playthrough_id AND c.player_identity_id=i.owner_player_identity_id
                AND c.snapshot_sequence=CASE WHEN i.owner_state='complete' AND response.history_event_id IS NOT NULL
                    AND i.input_payload->'context'=i.owner_context THEN i.context_sequence ELSE CASE WHEN rechat.history_event_id IS NOT NULL
                    AND i.owner_event->'capabilities' @> '[\"dialogue.rechat.scene\"]'::jsonb THEN
                    CASE WHEN jsonb_typeof(i.owner_event#>'{payload,scene_context_sequence}')='number'
                        AND i.owner_event#>>'{payload,scene_context_sequence}' ~ '^[1-9][0-9]{0,15}$'
                        THEN (i.owner_event#>>'{payload,scene_context_sequence}')::bigint ELSE NULL END
                    ELSE i.context_sequence END END
            LEFT JOIN public.core_runtime_context previous ON previous.session_id=c.session_id AND previous.generation=c.generation
                AND previous.playthrough_id=c.playthrough_id AND previous.player_identity_id=c.player_identity_id
                AND previous.snapshot_sequence=CASE WHEN rechat.parent_event->'payload' ? 'scene_context_sequence' THEN
                    CASE WHEN jsonb_typeof(rechat.parent_event#>'{payload,scene_context_sequence}')='number'
                        AND rechat.parent_event#>>'{payload,scene_context_sequence}' ~ '^[1-9][0-9]{0,15}$'
                        THEN (rechat.parent_event#>>'{payload,scene_context_sequence}')::bigint ELSE NULL END ELSE i.context_sequence END
            WHERE i.input_payload->'context'=c.context_payload
                AND ((i.owner_state='complete' AND response.history_event_id IS NOT NULL
                    AND c.snapshot_sequence=i.context_sequence
                    AND c.target_identity_id=i.speaker_identity_id)
                    OR (rechat.history_event_id IS NOT NULL AND c.history_event_id IS NOT NULL AND c.history_event_id<i.history_event_id
                        AND c.context_payload->>'playthrough_id'=i.playthrough_id
                        AND c.context_payload->'snapshot_sequence'=to_jsonb(c.snapshot_sequence)
                        AND jsonb_typeof(c.context_payload->'audience')='array'
                        AND jsonb_typeof(c.context_payload->'player')='object' AND jsonb_typeof(c.context_payload->'target')='object'
                        AND upper(c.context_payload#>>'{player,form_id}')=upper(i.owner_context#>>'{player,form_id}')
                        AND lower(c.context_payload#>>'{player,origin_plugin}')=lower(i.owner_context#>>'{player,origin_plugin}')
                        AND c.context_payload#>>'{player,playthrough_id}'=i.playthrough_id
                        AND CASE WHEN i.owner_event->'capabilities' @> '[\"dialogue.rechat.scene\"]'::jsonb THEN
                    c.snapshot_sequence>i.context_sequence AND c.snapshot_sequence>previous.snapshot_sequence
                    AND c.received_at BETWEEN i.owner_claimed_at-interval '10 seconds' AND i.owner_claimed_at
                    AND c.context_payload->>'audience_observation' IN ('complete','partial')
                    AND upper(c.context_payload#>>'{target,form_id}')=upper(i.owner_event#>>'{payload,actor,form_id}')
                    AND lower(c.context_payload#>>'{target,origin_plugin}')=lower(i.owner_event#>>'{payload,actor,origin_plugin}')
                    AND c.context_payload#>>'{target,playthrough_id}'=i.playthrough_id
                    AND upper(c.context_payload#>>'{player,form_id}')=upper(previous.context_payload#>>'{player,form_id}')
                    AND lower(c.context_payload#>>'{player,origin_plugin}')=lower(previous.context_payload#>>'{player,origin_plugin}')
                    AND c.context_payload#>>'{player,playthrough_id}'=previous.context_payload#>>'{player,playthrough_id}'
                    AND jsonb_typeof(c.context_payload#>'{world,interior}')='boolean'
                    AND c.context_payload#>'{world,interior}'=previous.context_payload#>'{world,interior}'
                    AND jsonb_typeof(c.context_payload#>'{world,scene,cell,form_id}')='string'
                    AND jsonb_typeof(c.context_payload#>'{world,scene,cell,origin_plugin}')='string'
                    AND jsonb_typeof(previous.context_payload#>'{world,scene,cell,form_id}')='string'
                    AND jsonb_typeof(previous.context_payload#>'{world,scene,cell,origin_plugin}')='string'
                    AND c.context_payload#>>'{world,scene,cell,form_id}'<>'0x00000000'
                    AND c.context_payload#>>'{world,scene,cell,origin_plugin}'<>''
                    AND upper(c.context_payload#>>'{world,scene,cell,form_id}')=upper(previous.context_payload#>>'{world,scene,cell,form_id}')
                    AND lower(c.context_payload#>>'{world,scene,cell,origin_plugin}')=lower(previous.context_payload#>>'{world,scene,cell,origin_plugin}')
                    AND CASE WHEN c.context_payload#>'{world,interior}'='true'::jsonb THEN
                        c.context_payload#>'{world,scene,worldspace}'='null'::jsonb AND previous.context_payload#>'{world,scene,worldspace}'='null'::jsonb
                        ELSE jsonb_typeof(c.context_payload#>'{world,scene,worldspace,form_id}')='string'
                            AND jsonb_typeof(c.context_payload#>'{world,scene,worldspace,origin_plugin}')='string'
                            AND jsonb_typeof(previous.context_payload#>'{world,scene,worldspace,form_id}')='string'
                            AND jsonb_typeof(previous.context_payload#>'{world,scene,worldspace,origin_plugin}')='string'
                            AND c.context_payload#>>'{world,scene,worldspace,form_id}'<>'0x00000000'
                            AND c.context_payload#>>'{world,scene,worldspace,origin_plugin}'<>''
                            AND upper(c.context_payload#>>'{world,scene,worldspace,form_id}')=upper(previous.context_payload#>>'{world,scene,worldspace,form_id}')
                            AND lower(c.context_payload#>>'{world,scene,worldspace,origin_plugin}')=lower(previous.context_payload#>>'{world,scene,worldspace,origin_plugin}') END
                    ELSE NOT (i.owner_event->'payload' ? 'scene_context_sequence') END))
        ) ";
    }

    /** The interaction result CTEs over the pair evidence. */
    public static function interactionState(): string
    {
        return ", interaction_result_base AS MATERIALIZED (
            SELECT result.*,i.speaker_identity_id,i.listener_identity_id,i.response_history_event_id,i.input_payload,i.input_sha256,
                h.playthrough_id,h.session_id,h.generation,h.context_sequence,h.request_id,h.event_payload
            FROM public.core_relationship_interaction_result result
            JOIN public.core_relationship_interaction_evaluation i ON i.id=result.interaction_id
            JOIN public.core_history_event h ON h.id=result.history_event_id AND h.session_id=i.session_id AND h.request_id=i.request_id
                AND h.generation=i.generation AND h.context_sequence=i.context_sequence
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=i.speaker_identity_id AND h.id<=scope.cutoff
            WHERE h.event_payload->>'type'='relationship_interaction_result' AND h.event_payload->>'delivery_state'='derived'
                AND h.event_payload->>'evaluation_sha256'=i.input_sha256
                AND i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
                AND h.event_payload->>'result_sha256'=encode(sha256(convert_to(result.result_payload::text,'UTF8')),'hex')
        ) ".self::pairEvidence().", interaction_result_origins AS MATERIALIZED (
            SELECT i.* FROM interaction_result_execution i
            JOIN public.core_actor_identity listener ON listener.id=i.listener_identity_id AND listener.game='fo4'
                AND listener.playthrough_id=i.playthrough_id AND listener.id<>i.player_identity_id AND listener.id<>i.speaker_identity_id
            CROSS JOIN LATERAL (
                SELECT jsonb_agg(jsonb_build_object('entry_index',entry.ordinality-1,'entry',entry.value) ORDER BY entry.ordinality) AS lines
                FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.pair_response_payload->'entries')='array'
                    THEN i.pair_response_payload->'entries' ELSE '[]'::jsonb END) WITH ORDINALITY entry(value,ordinality)
                WHERE entry.value#>>'{routing,availability}'='addressed'
                    AND upper(entry.value#>>'{speaker,form_id}')=upper(i.effective_speaker_identity->>'form_id')
                    AND lower(entry.value#>>'{speaker,origin_plugin}')=lower(i.effective_speaker_identity->>'origin_plugin')
                    AND entry.value#>>'{speaker,playthrough_id}'=i.playthrough_id
                    AND upper(entry.value#>>'{routing,listener,form_id}')=upper(listener.full_form_id)
                    AND lower(entry.value#>>'{routing,listener,origin_plugin}')=lower(listener.origin_plugin)
                    AND entry.value#>>'{routing,listener,playthrough_id}'=i.playthrough_id
            ) grouped
            WHERE i.input_payload->>'schema'='synth.relationship.interaction.input.v1'
                AND i.input_payload->>'evaluation_policy'='synth.relationship.policy.v2'
                AND i.input_payload->'response'=i.pair_response_payload
                AND i.pair_response_payload->>'schema'='synth.relationship.response.v3'
                AND i.pair_response_payload->>'evaluation_mode'='dedicated'
                AND i.input_payload#>'{interaction,actor_ids}'=jsonb_build_object('speaker',i.speaker_identity_id,'listener',i.listener_identity_id)
                AND i.input_payload#>'{interaction,response_id}'=to_jsonb(i.response_history_event_id)
                AND i.input_payload#>'{interaction,participants,speaker}'=i.effective_speaker_identity
                AND (i.target_identity_id=i.listener_identity_id OR i.audience_identity_ids @> jsonb_build_array(i.listener_identity_id))
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(jsonb_build_array(i.original_context->'target')
                    ||COALESCE(i.original_context->'audience','[]'::jsonb)) actor
                    WHERE actor=i.input_payload#>'{interaction,participants,listener}' AND actor->>'playthrough_id'=i.playthrough_id
                        AND upper(actor->>'form_id')=upper(listener.full_form_id) AND lower(actor->>'origin_plugin')=lower(listener.origin_plugin))
                AND grouped.lines=i.input_payload->'lines'
                AND grouped.lines @> jsonb_build_array(jsonb_build_object('entry_index',i.input_payload#>'{interaction,entry_index}'))
                AND jsonb_typeof(i.input_payload#>'{interaction,relationships}')='object'
                AND i.input_payload#>'{interaction,relationships}' ?& ARRAY['speaker','listener']
                AND (CASE WHEN jsonb_typeof(i.input_payload#>'{interaction,relationships}')='object'
                    THEN i.input_payload#>'{interaction,relationships}' ELSE '{}'::jsonb END)-'speaker'-'listener'='{}'::jsonb
                AND jsonb_typeof(i.input_payload#>'{writable,speaker}')='boolean' AND jsonb_typeof(i.input_payload#>'{writable,listener}')='boolean'
                AND i.result_payload->>'schema'='synth.relationship.interaction.result.v1'
                AND i.result_payload-'schema'-'changes'='{}'::jsonb
                AND jsonb_typeof(i.result_payload->'changes')='array'
                AND jsonb_array_length(CASE WHEN jsonb_typeof(i.result_payload->'changes')='array' THEN i.result_payload->'changes' ELSE '[]'::jsonb END)<=2
                AND (SELECT count(DISTINCT change->>'role') FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.result_payload->'changes')='array'
                    THEN i.result_payload->'changes' ELSE '[]'::jsonb END) change)=jsonb_array_length(CASE WHEN jsonb_typeof(i.result_payload->'changes')='array'
                        THEN i.result_payload->'changes' ELSE '[]'::jsonb END)
                AND NOT EXISTS(SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.result_payload->'changes')='array'
                    THEN i.result_payload->'changes' ELSE '[]'::jsonb END) change
                    WHERE change->>'role' NOT IN ('speaker','listener') OR i.input_payload#>>ARRAY['writable',change->>'role'] IS DISTINCT FROM 'true')
        ), interaction_result_prior_candidates AS MATERIALIZED (
            SELECT i.* FROM interaction_result_origins i
            WHERE (SELECT count(*) FROM public.core_relationship_interaction_prior d WHERE d.interaction_id=i.interaction_id)
                    =(SELECT count(*) FROM jsonb_each(i.input_payload#>'{interaction,relationships}') prior WHERE prior.value<>'null'::jsonb)
                AND (SELECT count(*) FROM public.core_relationship_interaction_result_prior d WHERE d.result_history_event_id=i.history_event_id)
                    =(SELECT count(*) FROM jsonb_each(i.input_payload#>'{interaction,relationships}') prior WHERE prior.value<>'null'::jsonb)
                AND NOT EXISTS(SELECT 1 FROM jsonb_each(i.input_payload#>'{interaction,relationships}') prior WHERE prior.value<>'null'::jsonb AND NOT EXISTS(
                    SELECT 1 FROM public.core_relationship_interaction_prior frozen
                    JOIN public.core_relationship_interaction_result_prior edge ON edge.result_history_event_id=i.history_event_id
                        AND edge.actor_identity_id=frozen.actor_identity_id AND edge.prior_history_event_id=frozen.prior_history_event_id
                    JOIN public.core_relationship_revision p ON p.history_event_id=edge.prior_history_event_id AND p.actor_identity_id=edge.actor_identity_id
                    WHERE frozen.interaction_id=i.interaction_id AND to_jsonb(p.actor_identity_id)=i.input_payload#>ARRAY['interaction','actor_ids',prior.key]
                        AND p.subject_identity_id=CASE WHEN prior.key='speaker' THEN i.listener_identity_id ELSE i.speaker_identity_id END
                        AND to_jsonb(p.history_event_id)=prior.value->'revision' AND COALESCE(to_jsonb(p.affinity),'null'::jsonb)=prior.value->'aff'
                        AND p.relationship_type IS NOT DISTINCT FROM prior.value->>'type' AND p.details=prior.value-'revision'-'aff'-'type'))
        ), interaction_revision_candidates AS MATERIALIZED (
            SELECT r.*,h.playthrough_id FROM public.core_relationship_revision r
            JOIN interaction_result_prior_candidates i ON i.history_event_id=r.interaction_result_history_event_id
            JOIN public.core_history_event h ON h.id=r.history_event_id AND h.session_id=i.session_id AND h.request_id=i.request_id
                AND h.generation=i.generation AND h.context_sequence=i.context_sequence AND h.playthrough_id=i.playthrough_id AND h.id>i.history_event_id
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=r.actor_identity_id AND h.id<=scope.cutoff
            CROSS JOIN LATERAL jsonb_array_elements(i.result_payload->'changes') change
            WHERE r.result_history_event_id IS NULL AND h.event_payload->>'type'='relationship_state' AND h.event_payload->>'delivery_state'='derived'
                AND r.affinity IS NOT NULL AND r.relationship_type IS NOT NULL
                AND change->>'role' IN ('speaker','listener')
                AND r.actor_identity_id=CASE WHEN change->>'role'='speaker' THEN i.speaker_identity_id ELSE i.listener_identity_id END
                AND r.subject_identity_id=CASE WHEN change->>'role'='speaker' THEN i.listener_identity_id ELSE i.speaker_identity_id END
                AND change=jsonb_build_object('role',change->>'role','actor_id',r.actor_identity_id,'subject_id',r.subject_identity_id,
                    'prior_revision',r.prior_history_event_id,'state',jsonb_build_object('aff',r.affinity,'type',r.relationship_type)||r.details)
                AND COALESCE(to_jsonb(r.prior_history_event_id),'null'::jsonb)=COALESCE(i.input_payload#>ARRAY['interaction','relationships',change->>'role','revision'],'null'::jsonb)
                AND r.details=h.event_payload->'relationship_details' AND to_jsonb(i.history_event_id)=h.event_payload->'interaction_result'
                AND r.input_payload=jsonb_build_object('schema','synth.relationship.interaction.revision.v1','interaction_result',i.history_event_id,
                    'role',change->>'role','prior',r.prior_history_event_id,'state',change->'state','sources',jsonb_build_array(i.response_history_event_id))
                AND r.input_hash=encode(sha256(convert_to(r.input_payload::text,'UTF8')),'hex') AND r.input_hash=h.event_payload->>'relationship_input_sha256'
                AND (SELECT count(*) FROM public.core_relationship_revision_source d WHERE d.relationship_history_event_id=r.history_event_id)=1
                AND EXISTS(SELECT 1 FROM public.core_relationship_revision_source d WHERE d.relationship_history_event_id=r.history_event_id AND d.source_history_event_id=i.response_history_event_id)
        ), interaction_result_candidates AS MATERIALIZED (
            SELECT i.* FROM interaction_result_prior_candidates i
            WHERE (SELECT count(*) FROM public.core_relationship_revision r WHERE r.interaction_result_history_event_id=i.history_event_id)=jsonb_array_length(i.result_payload->'changes')
                AND (SELECT count(*) FROM interaction_revision_candidates r WHERE r.interaction_result_history_event_id=i.history_event_id)=jsonb_array_length(i.result_payload->'changes')
                AND (SELECT count(DISTINCT r.actor_identity_id) FROM interaction_revision_candidates r WHERE r.interaction_result_history_event_id=i.history_event_id)=jsonb_array_length(i.result_payload->'changes')
        ) ";
    }

    /** The manual relationship control CTEs. */
    public static function manualState(): string
    {
        return ", manual_relationship_candidates AS MATERIALIZED (
            SELECT r.*,h.playthrough_id FROM public.core_relationship_revision r
            JOIN public.core_history_event h ON h.id=r.history_event_id
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=r.actor_identity_id AND h.id<=scope.cutoff
            JOIN public.core_runtime_context c ON c.session_id=h.session_id AND c.generation=h.generation
                AND c.snapshot_sequence=h.context_sequence AND c.target_identity_id=r.actor_identity_id AND c.playthrough_id=h.playthrough_id
            JOIN public.core_actor_identity actor ON actor.id=r.actor_identity_id AND actor.playthrough_id=c.playthrough_id AND actor.game='fo4'
                AND upper(actor.full_form_id)=upper(c.context_payload#>>'{target,form_id}')
                AND lower(actor.origin_plugin)=lower(c.context_payload#>>'{target,origin_plugin}')
                AND actor.playthrough_id=c.context_payload#>>'{target,playthrough_id}'
            JOIN public.core_actor_identity subject ON subject.id=r.subject_identity_id AND subject.game='fo4' AND subject.playthrough_id=c.playthrough_id
            WHERE h.request_id IS NULL AND h.event_payload->>'type'='relationship_manual' AND h.event_payload->>'delivery_state'='derived'
                AND c.history_event_id<h.id AND r.prior_history_event_id IS NULL AND r.result_history_event_id IS NULL
                AND r.interaction_result_history_event_id IS NULL AND r.actor_identity_id<>r.subject_identity_id
                AND (subject.id=c.player_identity_id OR c.audience_identity_ids @> jsonb_build_array(subject.id))
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(jsonb_build_array(c.context_payload->'player')
                    ||COALESCE(c.context_payload->'audience','[]'::jsonb)) identity
                    WHERE upper(identity->>'form_id')=upper(subject.full_form_id) AND lower(identity->>'origin_plugin')=lower(subject.origin_plugin)
                        AND identity->>'playthrough_id'=subject.playthrough_id)
                AND r.input_payload=jsonb_build_object('schema',CASE WHEN r.affinity IS NULL THEN 'synth.relationship.manual.v2' ELSE 'synth.relationship.manual.v1' END,'actor_id',r.actor_identity_id,
                    'subject_id',r.subject_identity_id,'replaces',r.input_payload->'replaces','control_revision',r.input_payload->'control_revision',
                    'state',CASE WHEN r.affinity IS NULL THEN 'null'::jsonb ELSE jsonb_build_object('aff',r.affinity,'type',r.relationship_type)||r.details END)
                AND (r.input_payload->'replaces'='null'::jsonb OR
                    (jsonb_typeof(r.input_payload->'replaces')='number' AND r.input_payload->>'replaces' ~ '^[1-9][0-9]{0,17}$'))
                AND jsonb_typeof(r.input_payload->'control_revision')='number' AND r.input_payload->>'control_revision' ~ '^(0|[1-9][0-9]{0,17})$'
                AND h.event_payload->'manual_correction'=r.input_payload
                AND r.input_hash=encode(sha256(convert_to(r.input_payload::text,'UTF8')),'hex')
                AND h.event_payload->>'relationship_input_sha256'=r.input_hash
                AND NOT EXISTS(SELECT 1 FROM public.core_relationship_revision_source d WHERE d.relationship_history_event_id=r.history_event_id)
        ), relationship_reset_history AS MATERIALIZED (
            SELECT r.history_event_id,r.actor_identity_id,r.subject_identity_id,h.session_id,h.generation,h.context_sequence,h.playthrough_id
            FROM public.core_relationship_revision r
            JOIN public.core_history_event h ON h.id=r.history_event_id
            WHERE h.request_id IS NULL AND h.event_payload->>'type'='relationship_manual'
                AND h.event_payload#>>'{manual_correction,schema}'='synth.relationship.manual.v2'
                AND h.event_payload#>'{manual_correction,state}'='null'::jsonb
                AND h.event_payload#>'{manual_correction,actor_id}'=to_jsonb(r.actor_identity_id)
                AND h.event_payload#>'{manual_correction,subject_id}'=to_jsonb(r.subject_identity_id)
        ), manual_relationship_reset_barriers AS MATERIALIZED (
            SELECT h.history_event_id,h.actor_identity_id,h.subject_identity_id FROM relationship_reset_history h
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=h.actor_identity_id AND h.history_event_id<=scope.cutoff
            JOIN public.core_runtime_context origin ON origin.session_id=h.session_id AND origin.generation=h.generation
                AND origin.snapshot_sequence=h.context_sequence AND origin.target_identity_id=h.actor_identity_id AND origin.playthrough_id=h.playthrough_id
        ) ";
    }

    /** The relationship result state CTEs (evaluation, interaction and manual results). */
    public static function resultState(): string
    {
        return ", relationship_result_origins AS MATERIALIZED (
            SELECT result.*,i.actor_identity_id,h.playthrough_id,i.response_history_event_id,i.input_payload,i.input_sha256,
                h.session_id,h.generation,h.context_sequence,h.request_id,h.event_payload,j.turn_id
            FROM public.core_relationship_result result JOIN public.core_relationship_evaluation i ON i.id=result.evaluation_id
            JOIN public.core_history_event h ON h.id=result.history_event_id AND h.session_id=i.session_id
                AND h.generation=i.generation AND h.context_sequence=i.context_sequence AND h.request_id=i.request_id
            JOIN relationship_graph_scopes scope ON scope.session_id=h.session_id AND scope.generation=h.generation
                AND scope.playthrough_id=h.playthrough_id AND scope.reader_identity_id=i.actor_identity_id AND h.id<=scope.cutoff
            JOIN public.core_worker_job j ON j.id=result.job_id AND j.relationship_evaluation_id=i.id AND j.state='ready'
                AND j.job_type='relationship' AND j.session_id=i.session_id AND j.request_id=i.request_id AND j.generation=i.generation
                AND j.payload->>'context_sequence'=i.context_sequence::text
            WHERE h.event_payload->>'type'='relationship_result' AND h.event_payload->>'delivery_state'='derived'
                AND i.input_sha256=h.event_payload->>'evaluation_sha256'
                AND i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
                AND encode(sha256(convert_to(result.result_payload::text,'UTF8')),'hex')=h.event_payload->>'result_sha256'
        ), relationship_result_candidates AS MATERIALIZED (
            SELECT i.* FROM relationship_result_origins i
            JOIN public.core_runtime_context c ON c.session_id=i.session_id AND c.generation=i.generation
                AND c.snapshot_sequence=i.context_sequence AND c.target_identity_id=i.actor_identity_id AND c.playthrough_id=i.playthrough_id
            JOIN public.core_request_execution owner ON owner.session_id=i.session_id AND owner.request_id=i.request_id
                AND owner.generation=i.generation AND owner.turn_id=i.turn_id
            JOIN public.core_protocol_event protocol ON protocol.session_id=i.session_id AND protocol.request_id=i.request_id
                AND protocol.event_sha256=owner.request_sha256 AND protocol.canonical_event=i.input_payload->'owner'
            JOIN relationship_graph_responses_candidates response ON response.history_event_id=i.response_history_event_id AND response.actor_identity_id=i.actor_identity_id
            LEFT JOIN relationship_graph_responses speech_response ON speech_response.history_event_id=response.history_event_id
                AND speech_response.actor_identity_id=response.actor_identity_id
            WHERE ((NOT (i.input_payload ? 'gift_only') AND speech_response.history_event_id IS NOT NULL
                    AND i.input_payload->'response'=response.response_payload)
                OR (i.input_payload->'gift_only'='true'::jsonb AND i.input_payload->>'schema'='synth.relationship.evaluation.v2'
                    AND jsonb_typeof(response.response_payload->'delivery_lines')='array'
                    AND i.input_payload->>'response_candidate_sha256'=response.candidate_sha256
                    AND i.input_payload->'response'=(response.response_payload-'delivery_lines')||jsonb_build_object('entries','[]'::jsonb)
                    AND i.input_payload#>'{received_gift,fact}'=response.response_payload->'verified_gift'
                    AND response.response_payload#>>'{verified_gift,meaning}'='gift'
                    AND upper(response.response_payload#>>'{verified_gift,donor,form_id}')=upper(c.context_payload#>>'{player,form_id}')
                    AND lower(response.response_payload#>>'{verified_gift,donor,origin_plugin}')=lower(c.context_payload#>>'{player,origin_plugin}')
                    AND response.response_payload#>>'{verified_gift,donor,playthrough_id}'=c.playthrough_id
                    AND upper(response.response_payload#>>'{verified_gift,recipient,form_id}')=upper(c.context_payload#>>'{target,form_id}')
                    AND lower(response.response_payload#>>'{verified_gift,recipient,origin_plugin}')=lower(c.context_payload#>>'{target,origin_plugin}')
                    AND response.response_payload#>>'{verified_gift,recipient,playthrough_id}'=c.playthrough_id
                    AND EXISTS(SELECT 1 FROM public.core_action_intent action
                        JOIN public.core_action_result transfer ON transfer.action_id=action.action_id
                            AND transfer.idempotency_key=action.idempotency_key AND transfer.status='succeeded'
                            AND transfer.result=protocol.canonical_event#>'{payload,result}'
                        WHERE owner.event_type='action_result' AND action.session_id=i.session_id AND action.generation=i.generation
                            AND action.turn_id=i.turn_id AND action.state='complete' AND action.actor_identity_id=i.actor_identity_id
                            AND action.target_identity_id=c.player_identity_id
                            AND action.action_id=response.response_payload->>'verified_gift_action_id'
                            AND action.action_id=i.input_payload#>>'{received_gift,fact,action_id}'
                            AND (action.action_name,action.capability,response.response_payload#>>'{verified_gift,schema}') IN
                                (('OpenInventory','action.open_inventory','synth.player-gift-batch.v1'),
                                 ('TakeItemFromPlayer','action.take_item_from_player','synth.player-gift.v1'))
                            AND transfer.result->>'schema'='synth.action.transfer-result.v2')))
                AND (owner.state='complete' OR (owner.state='cancelled' AND owner.event_type='action_result'
                    AND i.input_payload#>>'{received_gift,fact,action_id}'=response.response_payload->>'verified_gift_action_id'))
                AND (i.input_payload->'context'=c.context_payload OR EXISTS (
                    SELECT 1 FROM public.core_action_intent action
                    JOIN public.core_action_result receipt ON receipt.action_id=action.action_id
                        AND receipt.idempotency_key=action.idempotency_key AND receipt.status='succeeded'
                        AND receipt.result=protocol.canonical_event#>'{payload,result}'
                    CROSS JOIN LATERAL (
                        SELECT jsonb_agg(CASE WHEN observed.value IS NULL THEN actor.value ELSE actor.value||
                            jsonb_build_object('inventory',observed.value->'items','inventory_observation',observed.value->'observation') END
                            ORDER BY actor.ordinality) AS states
                        FROM jsonb_array_elements(CASE WHEN jsonb_typeof(c.context_payload->'actor_states')='array'
                            THEN c.context_payload->'actor_states' ELSE '[]'::jsonb END) WITH ORDINALITY actor
                        LEFT JOIN jsonb_array_elements(jsonb_build_array(receipt.result->'inventory',receipt.result->'recipient_inventory')) observed(value)
                            ON upper(observed.value#>>'{actor,form_id}')=upper(actor.value#>>'{actor,form_id}')
                            AND lower(observed.value#>>'{actor,origin_plugin}')=lower(actor.value#>>'{actor,origin_plugin}')
                            AND observed.value#>>'{actor,playthrough_id}'=actor.value#>>'{actor,playthrough_id}'
                        HAVING count(observed.value)=2
                    ) overlay
                    WHERE owner.event_type='action_result' AND action.session_id=i.session_id AND action.generation=i.generation
                        AND action.turn_id=i.turn_id AND action.state='complete'
                        AND action.actor_identity_id=i.actor_identity_id AND action.target_identity_id=c.player_identity_id
                        AND action.action_id=response.response_payload->>'verified_gift_action_id'
                        AND action.action_id=i.input_payload#>>'{received_gift,fact,action_id}'
                        AND (action.action_name,action.capability,i.input_payload#>>'{received_gift,fact,schema}') IN
                            (('OpenInventory','action.open_inventory','synth.player-gift-batch.v1'),
                             ('TakeItemFromPlayer','action.take_item_from_player','synth.player-gift.v1'))
                        AND receipt.result->>'schema'='synth.action.transfer-result.v2'
                        AND receipt.result#>>'{inventory,observation}'='complete'
                        AND receipt.result#>>'{recipient_inventory,observation}'='complete'
                        AND i.input_payload->'context'=jsonb_set(c.context_payload,'{actor_states}',overlay.states)
                ))
                AND ((i.input_payload->>'schema'='synth.relationship.evaluation.v1' AND NOT i.input_payload ? 'player_lines')
                    OR (i.input_payload->>'schema'='synth.relationship.evaluation.v2'
                        AND i.input_payload->>'evaluation_policy'='synth.relationship.policy.v2'
                        AND i.input_payload->'recent_events'='[]'::jsonb
                        AND i.input_payload->'source_ids'=jsonb_build_array(i.response_history_event_id)
                        AND jsonb_array_length(CASE WHEN jsonb_typeof(i.input_payload->'subjects')='array' THEN i.input_payload->'subjects' ELSE '[]'::jsonb END)=1
                        AND i.input_payload#>'{subjects,0,subject_id}'=to_jsonb(c.player_identity_id)
                        AND i.input_payload#>>'{subjects,0,label}'='Player'
                        AND response.response_payload->>'schema'='synth.relationship.response.v3'
                        AND response.response_payload->>'evaluation_mode'='dedicated'
                        AND ((i.input_payload->'gift_only'='true'::jsonb AND i.input_payload->'player_lines'='[]'::jsonb)
                            OR (NOT (i.input_payload ? 'gift_only') AND i.input_payload->'player_lines'<> '[]'::jsonb
                        AND i.input_payload->'player_lines'=(SELECT jsonb_agg(jsonb_build_object('index',entry.ordinality-1,'entry',entry.value) ORDER BY entry.ordinality)
                            FROM jsonb_array_elements(CASE WHEN jsonb_typeof(response.response_payload->'entries')='array'
                                THEN response.response_payload->'entries' ELSE '[]'::jsonb END) WITH ORDINALITY entry(value,ordinality)
                            WHERE entry.ordinality<=256 AND entry.value#>>'{routing,availability}'='addressed'
                                AND upper(entry.value#>>'{speaker,form_id}')=upper(c.context_payload#>>'{target,form_id}')
                                AND lower(entry.value#>>'{speaker,origin_plugin}')=lower(c.context_payload#>>'{target,origin_plugin}')
                                AND entry.value#>>'{speaker,playthrough_id}'=c.context_payload#>>'{target,playthrough_id}'
                                AND upper(entry.value#>>'{routing,listener,form_id}')=upper(c.context_payload#>>'{player,form_id}')
                                AND lower(entry.value#>>'{routing,listener,origin_plugin}')=lower(c.context_payload#>>'{player,origin_plugin}')
                                AND entry.value#>>'{routing,listener,playthrough_id}'=c.context_payload#>>'{player,playthrough_id}')))
                        AND i.result_payload->>'schema'='synth.relationship.result.v2' AND jsonb_typeof(i.result_payload->'changes')='array'
                        AND NOT EXISTS(SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.result_payload->'changes')='array'
                            THEN i.result_payload->'changes' ELSE '[]'::jsonb END) change
                            WHERE change->'subject_id' IS DISTINCT FROM to_jsonb(c.player_identity_id) OR change->>'label' IS DISTINCT FROM 'Player')
                        AND NOT EXISTS(SELECT 1 FROM public.core_relationship_revision revision WHERE revision.result_history_event_id=i.history_event_id
                            AND (revision.actor_identity_id<>i.actor_identity_id OR revision.subject_identity_id<>c.player_identity_id))))
                AND jsonb_typeof(i.input_payload->'source_ids')='array' AND jsonb_typeof(i.input_payload->'subjects')='array'
                AND (SELECT count(*) FROM public.core_relationship_evaluation_source d WHERE d.evaluation_id=i.evaluation_id)
                    =jsonb_array_length(CASE WHEN jsonb_typeof(i.input_payload->'source_ids')='array' THEN i.input_payload->'source_ids' ELSE '[]'::jsonb END)
                AND NOT EXISTS(SELECT 1 FROM public.core_relationship_evaluation_source d WHERE d.evaluation_id=i.evaluation_id AND (
                    NOT (i.input_payload->'source_ids' @> jsonb_build_array(d.history_event_id)) OR NOT (
                        EXISTS(SELECT 1 FROM relationship_graph_sources s WHERE s.history_event_id=d.history_event_id AND s.actor_identity_id=i.actor_identity_id)
                        OR (i.input_payload->'gift_only'='true'::jsonb AND d.history_event_id=i.response_history_event_id))))
                AND NOT EXISTS(SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.input_payload->'recent_events')='array'
                    THEN i.input_payload->'recent_events' ELSE '[]'::jsonb END) item WHERE NOT EXISTS(
                        SELECT 1 FROM relationship_graph_history raw WHERE to_jsonb(raw.history_event_id)=item->'history_event_id' AND raw.reader_identity_id=i.actor_identity_id
                            AND raw.type=item->>'type' AND raw.data=item->>'data'))
                AND (SELECT count(*) FROM public.core_relationship_result_prior d WHERE d.result_history_event_id=i.history_event_id)
                    =(SELECT count(*) FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.input_payload->'subjects')='array'
                        THEN i.input_payload->'subjects' ELSE '[]'::jsonb END) subject WHERE subject->'relationship' IS DISTINCT FROM 'null'::jsonb)
                AND NOT EXISTS(SELECT 1 FROM jsonb_array_elements(CASE WHEN jsonb_typeof(i.input_payload->'subjects')='array'
                    THEN i.input_payload->'subjects' ELSE '[]'::jsonb END) subject WHERE subject->'relationship' IS DISTINCT FROM 'null'::jsonb
                        AND NOT EXISTS(SELECT 1 FROM public.core_relationship_result_prior d JOIN public.core_relationship_revision prior
                            ON prior.history_event_id=d.prior_history_event_id
                            WHERE d.result_history_event_id=i.history_event_id AND to_jsonb(prior.subject_identity_id)=subject->'subject_id'
                                AND to_jsonb(prior.history_event_id)=subject->'relationship'->'revision' AND prior.actor_identity_id=i.actor_identity_id
                                AND COALESCE(to_jsonb(prior.affinity),'null'::jsonb)=subject->'relationship'->'aff'
                                AND prior.relationship_type IS NOT DISTINCT FROM subject->'relationship'->>'type'
                                AND prior.details=(subject->'relationship')-'revision'-'aff'-'type'))
        ), relationship_gift_fact_sources AS MATERIALIZED (
            SELECT response_history_event_id AS history_event_id,actor_identity_id,history_event_id AS result_history_event_id
            FROM relationship_result_candidates WHERE input_payload->'gift_only'='true'::jsonb
        ) ".self::interactionState().self::manualState().", all_relationship_candidates AS MATERIALIZED (
            SELECT * FROM relationship_candidates UNION ALL SELECT * FROM interaction_revision_candidates
            UNION ALL SELECT * FROM manual_relationship_candidates
        ), relationship_nodes AS MATERIALIZED (
            SELECT history_event_id,actor_identity_id,subject_identity_id,playthrough_id FROM all_relationship_candidates
            UNION ALL SELECT history_event_id,actor_identity_id,NULL::bigint,playthrough_id FROM relationship_result_candidates
            UNION ALL SELECT history_event_id,speaker_identity_id,NULL::bigint,playthrough_id FROM interaction_result_candidates
        ), relationship_edges AS MATERIALIZED (
            SELECT history_event_id AS child,prior_history_event_id AS parent,true AS same_pair,actor_identity_id AS parent_actor
                FROM all_relationship_candidates WHERE prior_history_event_id IS NOT NULL
            UNION ALL SELECT history_event_id,result_history_event_id,false,actor_identity_id FROM relationship_candidates WHERE result_history_event_id IS NOT NULL
            UNION ALL SELECT d.result_history_event_id,d.prior_history_event_id,false,r.actor_identity_id FROM public.core_relationship_result_prior d
                JOIN relationship_result_candidates r ON r.history_event_id=d.result_history_event_id
            UNION ALL SELECT r.history_event_id,r.interaction_result_history_event_id,false,i.speaker_identity_id
                FROM interaction_revision_candidates r JOIN public.core_relationship_interaction_result result ON result.history_event_id=r.interaction_result_history_event_id
                JOIN public.core_relationship_interaction_evaluation i ON i.id=result.interaction_id
            UNION ALL SELECT d.result_history_event_id,d.prior_history_event_id,false,d.actor_identity_id
                FROM public.core_relationship_interaction_result_prior d JOIN interaction_result_candidates r ON r.history_event_id=d.result_history_event_id
        ), relationship_invalid(history_event_id) AS (
            SELECT DISTINCT e.child FROM relationship_edges e JOIN relationship_nodes child ON child.history_event_id=e.child
            LEFT JOIN relationship_nodes parent ON parent.history_event_id=e.parent
            WHERE parent.history_event_id IS NULL OR parent.actor_identity_id<>e.parent_actor
                OR parent.playthrough_id<>child.playthrough_id OR e.parent>=e.child
                OR (e.same_pair AND parent.subject_identity_id IS DISTINCT FROM child.subject_identity_id)
            UNION
            SELECT e.child FROM relationship_invalid bad JOIN relationship_edges e ON e.parent=bad.history_event_id
        ), native_relationships AS (
            SELECT r.* FROM all_relationship_candidates r WHERE r.actor_identity_id IN (SELECT reader_identity_id FROM native_ancestry WHERE depth=1)
                AND NOT EXISTS(SELECT 1 FROM relationship_invalid bad WHERE bad.history_event_id=r.history_event_id)
                AND NOT EXISTS(SELECT 1 FROM manual_relationship_reset_barriers reset WHERE reset.actor_identity_id=r.actor_identity_id
                    AND reset.subject_identity_id=r.subject_identity_id AND reset.history_event_id>r.history_event_id)
        ), native_relationship_results AS (
            SELECT r.* FROM relationship_result_candidates r WHERE r.actor_identity_id IN (SELECT reader_identity_id FROM native_ancestry WHERE depth=1)
                AND NOT EXISTS(SELECT 1 FROM relationship_invalid bad WHERE bad.history_event_id=r.history_event_id)
        ), native_relationship_interaction_results AS (
            SELECT r.* FROM interaction_result_candidates r WHERE EXISTS(SELECT 1 FROM native_ancestry n WHERE n.depth=1
                AND n.reader_identity_id IN (r.speaker_identity_id,r.listener_identity_id))
                AND NOT EXISTS(SELECT 1 FROM relationship_invalid bad WHERE bad.history_event_id=r.history_event_id)
        ) ";
    }
}

<?php

// The saved-memory SQL text the native memory readers share (managers/MemoryManager/Native): the derived memory batch
// visibility CTE, the narrative (middleterm) approval, publication and recall chains, the diary chain and the recall
// statements. Each builder takes the upstream CTE text (NativeHistorySql, built by synth_protocol_history_cte) and appends
// its own CTEs; the Native functions keep the reader checks and pass validated values. Callers run the text through a DAO.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Builds the native memory, narrative and diary CTEs as SQL text. */
final class MemoryHistorySql
{
    /** The regeneration_receipts CTE of validated regeneration approvals; $prefix starts it (WITH, or a CTE list and a comma). */
    public static function middletermApprovals(string $prefix='WITH',bool $savedScope=false): string
    {
        // Bound the history reader's planner at saved approvals; management lookups retain predicate pushdown by exact ID/token.
        return $prefix.' regeneration_receipts AS '.($savedScope?'MATERIALIZED ':'')."(
            SELECT q.* FROM public.core_middleterm_regeneration_approval q
            JOIN public.core_history_event h ON h.id=q.history_event_id AND h.session_id=q.session_id
                AND h.generation=q.generation AND h.context_sequence=q.context_sequence AND h.playthrough_id=q.playthrough_id
            JOIN public.core_runtime_context origin ON origin.session_id=q.session_id AND origin.generation=q.generation
                AND origin.snapshot_sequence=q.context_sequence AND origin.playthrough_id=q.playthrough_id
            JOIN public.core_middleterm_result result ON result.history_event_id=q.narrative_id
            JOIN public.core_middleterm_input target ON target.id=result.input_id
                AND target.actor_identity_id=q.actor_identity_id AND target.playthrough_id=q.playthrough_id
            JOIN public.core_actor_identity actor ON actor.id=q.actor_identity_id AND actor.playthrough_id=q.playthrough_id AND actor.game='fo4'
            WHERE h.request_id IS NULL AND h.event_payload->>'type'='middleterm_regeneration'
                AND h.event_payload->>'delivery_state'='derived' AND origin.player_identity_id IS NOT NULL
                AND origin.player_identity_id<>q.actor_identity_id
                AND h.event_payload->'middleterm_regeneration'=q.approval_payload
                AND h.event_payload->>'middleterm_regeneration_sha256'=q.approval_sha256
                AND q.approval_sha256=encode(sha256(convert_to(q.approval_payload::text,'UTF8')),'hex')
                AND q.approval_payload->>'schema'='synth.middleterm.regeneration.v1'
                AND q.approval_payload#>>'{scope,session_id}'=q.session_id
                AND q.approval_payload#>>'{scope,generation}'=q.generation::text
                AND q.approval_payload#>>'{scope,context_sequence}'=q.context_sequence::text
                AND q.approval_payload#>>'{scope,actor_identity_id}'=q.actor_identity_id::text
                AND q.approval_payload#>>'{scope,narrative_id}'=q.narrative_id::text
                AND q.approval_payload#>>'{scope,approval_token}'=q.approval_token
                AND q.approval_payload#>>'{scope,expected_revision}'=q.approval_payload#>>'{plan,target,control_revision}'
                AND q.approval_payload#>>'{scope,expected_plan_sha256}'=q.approval_payload#>>'{plan,plan_sha256}'
                AND q.approval_payload#>>'{plan,plan_sha256}'=encode(sha256(convert_to(((q.approval_payload->'plan')-'plan_sha256')::text,'UTF8')),'hex')
                AND q.approval_payload#>>'{plan,target,narrative_id}'=q.narrative_id::text
                AND q.approval_payload#>>'{plan,target,actor_identity_id}'=q.actor_identity_id::text
                AND q.approval_payload#>>'{plan,target,input_sha256}'=target.input_sha256
                AND q.approval_payload#>>'{plan,status}'='ready'".($savedScope?"
                AND EXISTS(SELECT 1 FROM native_history_scopes s WHERE s.session_id=q.session_id AND s.generation=q.generation
                    AND s.playthrough_id=q.playthrough_id AND s.reader_identity_id=q.actor_identity_id AND s.cutoff>=q.history_event_id)":"")."
        ) ";
    }

    /** The saved narrative publications, replacement fences and resolved replacements after $historyCte. */
    public static function middletermOwned(string $historyCte): string
    {
        return self::middletermApprovals($historyCte.',',true).", middleterm_publications AS (
            SELECT i.id AS input_id,i.actor_identity_id,i.playthrough_id,i.prior_history_event_id,
                i.session_id,i.generation,i.context_sequence,i.request_id,i.input_sha256,i.regeneration_approval_id,
                i.input_payload,r.history_event_id,r.narrative,r.result_sha256
            FROM public.core_middleterm_input i JOIN public.core_middleterm_result r ON r.input_id=i.id
            JOIN public.core_history_event h ON h.id=r.history_event_id AND h.session_id=i.session_id
                AND h.generation=i.generation AND h.context_sequence=i.context_sequence
                AND h.request_id=i.request_id AND h.playthrough_id=i.playthrough_id
            JOIN public.core_actor_identity a ON a.id=i.actor_identity_id AND a.playthrough_id=i.playthrough_id AND a.game='fo4'
            WHERE EXISTS(SELECT 1 FROM native_history_scopes scope WHERE scope.session_id=i.session_id
                AND scope.generation=i.generation AND scope.playthrough_id=i.playthrough_id
                AND scope.reader_identity_id=i.actor_identity_id AND scope.cutoff>=h.id)
            AND EXISTS(SELECT 1 FROM public.core_request_execution e JOIN public.core_protocol_event p
                ON p.session_id=e.session_id AND p.request_id=e.request_id AND p.generation=e.generation
                    AND p.turn_id=e.turn_id AND p.event_type=e.event_type AND p.event_sha256=e.request_sha256
                WHERE e.session_id=i.session_id AND e.request_id=i.request_id AND e.generation=i.generation
                    AND e.state='complete' AND p.canonical_event=i.input_payload->'owner'
                    AND p.canonical_event->>'protocol_version'='2'
                    AND p.canonical_event->>'context_sequence'=i.context_sequence::text)
            AND i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
            AND ((i.input_payload->>'schema'='synth.middleterm.input.v1' AND i.regeneration_approval_id IS NULL
                AND NOT jsonb_exists(i.input_payload,'regeneration'))
                OR (i.input_payload->>'schema'='synth.middleterm.input.v2' AND i.regeneration_approval_id IS NOT NULL))
            AND i.input_payload->>'actor_identity_id'=i.actor_identity_id::text
            AND i.input_payload#>>'{identity,playthrough_id}'=a.playthrough_id
            AND upper(i.input_payload#>>'{identity,form_id}')=upper(a.full_form_id)
            AND lower(i.input_payload#>>'{identity,origin_plugin}')=lower(a.origin_plugin)
            AND h.event_payload->>'type'='middleterm_result' AND h.event_payload->>'delivery_state'='derived'
            AND h.event_payload->>'middleterm_input_sha256'=i.input_sha256
            AND h.event_payload->>'middleterm_narrative'=r.narrative
            AND h.event_payload->>'middleterm_result_sha256'=r.result_sha256
            AND r.result_sha256=encode(sha256(convert_to(r.narrative,'UTF8')),'hex')
            AND jsonb_array_length(i.input_payload->'sources') BETWEEN
                CASE WHEN i.prior_history_event_id IS NULL THEN 5 ELSE 10 END AND 100
            AND (SELECT count(*) FROM public.core_middleterm_source d WHERE d.input_id=i.id)=jsonb_array_length(i.input_payload->'sources')
        ), middleterm_replacement_candidates AS (
            SELECT replacement.history_event_id,replacement.target_history_event_id,replacement.approval_id
            FROM public.core_middleterm_replacement replacement JOIN middleterm_publications fresh
                ON fresh.history_event_id=replacement.history_event_id AND fresh.regeneration_approval_id=replacement.approval_id
                    AND fresh.session_id=replacement.session_id AND fresh.generation=replacement.generation
            JOIN regeneration_receipts approval ON approval.history_event_id=replacement.approval_id
                AND approval.narrative_id=replacement.target_history_event_id AND approval.actor_identity_id=fresh.actor_identity_id
                AND approval.playthrough_id=fresh.playthrough_id AND approval.session_id=fresh.session_id AND approval.generation=fresh.generation
            WHERE fresh.input_payload->'regeneration'=jsonb_build_object('approval_id',approval.history_event_id,
                    'target_narrative_id',approval.narrative_id,'plan_sha256',approval.approval_payload#>>'{plan,plan_sha256}')
                AND fresh.input_payload->'sources'=approval.approval_payload#>'{plan,sources}'
                AND fresh.input_payload->'prior'=approval.approval_payload#>'{plan,prior}'
                AND fresh.context_sequence>approval.context_sequence
        ), middleterm_owned AS (
            SELECT p.* FROM middleterm_publications p WHERE p.regeneration_approval_id IS NULL
            UNION ALL SELECT p.* FROM middleterm_publications p JOIN middleterm_replacement_candidates link
                ON link.history_event_id=p.history_event_id JOIN middleterm_owned target ON target.history_event_id=link.target_history_event_id
                    AND target.actor_identity_id=p.actor_identity_id AND target.playthrough_id=p.playthrough_id
                    AND p.history_event_id>target.history_event_id
        ), middleterm_replaced AS (
            SELECT link.* FROM middleterm_replacement_candidates link JOIN middleterm_owned p ON p.history_event_id=link.history_event_id
        ), middleterm_replacement_fences AS MATERIALIZED (
            SELECT DISTINCT replacement.target_history_event_id FROM public.core_middleterm_replacement replacement
            JOIN middleterm_owned target ON target.history_event_id=replacement.target_history_event_id
            JOIN public.core_middleterm_result fresh ON fresh.history_event_id=replacement.history_event_id
            JOIN public.core_middleterm_input input ON input.id=fresh.input_id AND input.regeneration_approval_id=replacement.approval_id
                AND input.actor_identity_id=target.actor_identity_id AND input.playthrough_id=target.playthrough_id
            JOIN public.core_history_event h ON h.id=fresh.history_event_id AND h.session_id=input.session_id AND h.generation=input.generation
                AND h.context_sequence=input.context_sequence AND h.request_id=input.request_id AND h.playthrough_id=input.playthrough_id
            JOIN public.core_middleterm_regeneration_approval approval ON approval.history_event_id=replacement.approval_id
                AND approval.narrative_id=target.history_event_id AND approval.actor_identity_id=target.actor_identity_id
                AND approval.session_id=input.session_id AND approval.generation=input.generation AND approval.playthrough_id=input.playthrough_id
            WHERE replacement.session_id=h.session_id AND replacement.generation=h.generation
                AND h.event_payload->>'type'='middleterm_result' AND h.event_payload->>'delivery_state'='derived'
                AND EXISTS(SELECT 1 FROM native_history_scopes s WHERE s.session_id=h.session_id AND s.generation=h.generation
                    AND s.playthrough_id=h.playthrough_id AND s.reader_identity_id=target.actor_identity_id AND s.cutoff>=h.id)
        ), middleterm_replacement_paths(original_id,current_id) AS (
            SELECT history_event_id,history_event_id FROM middleterm_owned
            UNION ALL SELECT path.original_id,replacement.history_event_id FROM middleterm_replacement_paths path
                JOIN middleterm_replaced replacement ON replacement.target_history_event_id=path.current_id
        ), middleterm_resolved_replacements AS (
            SELECT original_id,MAX(current_id) AS current_id FROM middleterm_replacement_paths GROUP BY original_id
        ) ";
    }

    /** The recallable narrative chain (native_middleterms, middleterm_covered) after the visible batch CTE. */
    public static function middletermHistory(string $visibleBatchCte): string
    {
        return self::middletermOwned($visibleBatchCte).",
        middleterm_scoped_controls AS MATERIALIZED (
            SELECT c.*,h.event_payload,h.session_id,h.generation,h.context_sequence,h.playthrough_id,h.request_id,i.actor_identity_id
            FROM native_history_scopes scope JOIN public.core_history_event h
                ON h.session_id=scope.session_id AND h.generation=scope.generation
                    AND h.playthrough_id=scope.playthrough_id AND h.id<=scope.cutoff
            JOIN public.core_middleterm_control_revision c ON c.history_event_id=h.id
            JOIN middleterm_owned i ON i.history_event_id=c.narrative_id AND i.actor_identity_id=scope.reader_identity_id
        ), middleterm_control_candidates AS (
            SELECT c.* FROM middleterm_scoped_controls c JOIN public.core_runtime_context origin
                ON origin.session_id=c.session_id AND origin.generation=c.generation
                    AND origin.snapshot_sequence=c.context_sequence AND origin.playthrough_id=c.playthrough_id
            WHERE c.request_id IS NULL AND c.event_payload->>'type'='middleterm_control'
                AND c.event_payload->>'delivery_state'='derived' AND origin.player_identity_id IS NOT NULL
                AND c.actor_identity_id<>origin.player_identity_id
                AND c.control_sha256=encode(sha256(convert_to(c.control_payload::text,'UTF8')),'hex')
                AND c.event_payload->'middleterm_control'=c.control_payload
                AND c.event_payload->>'middleterm_control_sha256'=c.control_sha256
                AND c.control_payload->>'actor_id'=c.actor_identity_id::text
                AND c.control_payload->>'narrative_id'=c.narrative_id::text
                AND c.control_payload->'prior_revision'=COALESCE(to_jsonb(c.prior_revision_id),'null'::jsonb)
                AND ((c.control_payload->>'schema'='synth.middleterm.control.v1' AND c.control_payload->>'action'='edit'
                    AND c.control_payload-ARRAY['schema','action','actor_id','narrative_id','prior_revision','narrative']='{}'::jsonb
                    AND jsonb_typeof(c.control_payload->'narrative')='string'
                    AND octet_length(c.control_payload->>'narrative') BETWEEN 1 AND 65536
                    AND c.control_payload->>'narrative' ~ '[^[:space:]]')
                OR (c.control_payload->>'schema'='synth.middleterm.control.v2' AND c.control_payload->>'action' IN ('archive','restore')
                    AND c.control_payload-ARRAY['schema','action','actor_id','narrative_id','prior_revision']='{}'::jsonb))
        ), middleterm_valid_controls AS (
            SELECT * FROM middleterm_control_candidates WHERE prior_revision_id IS NULL
            UNION ALL SELECT c.* FROM middleterm_control_candidates c JOIN middleterm_valid_controls prior
                ON c.prior_revision_id=prior.history_event_id AND c.narrative_id=prior.narrative_id
                    AND c.actor_identity_id=prior.actor_identity_id AND c.history_event_id>prior.history_event_id
        ), middleterm_effective AS (
            SELECT i.*,COALESCE(latest.history_event_id,0) AS control_revision,
                COALESCE(latest.control_payload->>'action'='archive',false) AS archived,
                COALESCE(edited.history_event_id,0) AS content_revision,
                COALESCE(edited.control_payload->>'narrative',i.narrative) AS effective_narrative,
                EXISTS(SELECT 1 FROM middleterm_scoped_controls raw WHERE raw.narrative_id=i.history_event_id
                    AND NOT EXISTS(SELECT 1 FROM middleterm_valid_controls valid WHERE valid.history_event_id=raw.history_event_id)) AS control_unavailable
            FROM middleterm_owned i LEFT JOIN LATERAL (SELECT * FROM middleterm_valid_controls c
                WHERE c.narrative_id=i.history_event_id ORDER BY c.history_event_id DESC LIMIT 1) latest ON true
            LEFT JOIN LATERAL (SELECT * FROM middleterm_valid_controls c WHERE c.narrative_id=i.history_event_id
                AND c.control_payload->>'action'='edit' ORDER BY c.history_event_id DESC LIMIT 1) edited ON true
        ), middleterm_archived_lineage(history_event_id) AS (
            SELECT history_event_id FROM middleterm_effective WHERE archived OR control_unavailable
            UNION SELECT child.history_event_id FROM middleterm_archived_lineage parent JOIN middleterm_owned child
                ON child.prior_history_event_id=parent.history_event_id AND child.history_event_id>parent.history_event_id
        ), middleterm_suppressed(history_event_id) AS (
            SELECT history_event_id FROM middleterm_archived_lineage
            UNION SELECT target_history_event_id FROM middleterm_replacement_fences
            UNION SELECT child.history_event_id FROM middleterm_suppressed parent JOIN middleterm_owned child
                ON child.prior_history_event_id=parent.history_event_id AND child.history_event_id>parent.history_event_id
        ), middleterm_suppressed_families AS (
            SELECT DISTINCT family.root_id,summary.conversation_no FROM middleterm_suppressed blocked
            JOIN middleterm_owned i ON i.history_event_id=blocked.history_event_id
            JOIN public.core_middleterm_source source ON source.input_id=i.input_id
            JOIN native_memory_conversations summary ON summary.id=source.summary_id
            JOIN native_memory_batch_families family ON family.id=summary.batch_id
        ), middleterm_direct AS (
            SELECT i.* FROM middleterm_effective i WHERE NOT EXISTS(
                SELECT 1 FROM middleterm_suppressed blocked WHERE blocked.history_event_id=i.history_event_id) AND NOT EXISTS(
                SELECT 1 FROM public.core_middleterm_source d WHERE d.input_id=i.input_id AND NOT EXISTS(
                SELECT 1 FROM native_memory_effective_summaries s JOIN native_memory_batches b ON b.id=s.batch_id
                WHERE s.id=d.summary_id AND b.actor_identity_id=i.actor_identity_id AND b.playthrough_id=i.playthrough_id
                    AND s.summary_revision=d.summary_revision
                    AND d.source_sha256=encode(sha256(convert_to(s.summary,'UTF8')),'hex')
                    AND i.input_payload->'sources'->d.position->>'id'=s.id::text
                    AND i.input_payload->'sources'->d.position->>'revision'=s.summary_revision::text
                    AND i.input_payload->'sources'->d.position->>'summary'=s.summary
                    AND i.input_payload->'sources'->d.position->>'gamets'=b.last_gamets::text))
        ), native_middleterms AS (
            SELECT d.* FROM middleterm_direct d WHERE d.prior_history_event_id IS NULL AND d.input_payload->'prior'='null'::jsonb
            UNION ALL SELECT d.* FROM middleterm_direct d JOIN native_middleterms prior
                ON d.prior_history_event_id=prior.history_event_id AND d.history_event_id>prior.history_event_id
                    AND d.actor_identity_id=prior.actor_identity_id AND d.playthrough_id=prior.playthrough_id
                    AND d.input_payload#>>'{prior,history_event_id}'=prior.history_event_id::text
                    AND d.input_payload#>>'{prior,narrative}'=prior.effective_narrative
                    AND COALESCE(d.input_payload#>>'{prior,content_revision}','0')=prior.content_revision::text
        ), middleterm_latest AS (
            SELECT * FROM native_middleterms ORDER BY history_event_id DESC LIMIT 1
        ), middleterm_ancestry AS (
            SELECT * FROM middleterm_latest
            UNION ALL SELECT prior.* FROM native_middleterms prior JOIN middleterm_ancestry child
                ON child.prior_history_event_id=prior.history_event_id
        ), middleterm_covered AS (
            SELECT DISTINCT s.summary_id FROM middleterm_ancestry a JOIN public.core_middleterm_source s ON s.input_id=a.input_id
            UNION SELECT s.id FROM native_memory_conversations s JOIN native_memory_batch_families family ON family.id=s.batch_id
                JOIN middleterm_suppressed_families blocked ON blocked.root_id=family.root_id AND blocked.conversation_no=s.conversation_no
        ) ";
    }

    /** The derived memory batches whose every source is visible in $historyCte (native_memory_batches and its helpers). */
    public static function visibleBatches(string $historyCte): string
    {
        return self::batchDependencies($historyCte.", native_memory_visible_sources AS MATERIALIZED (
            SELECT DISTINCT history_event_id,gamets,type,data FROM native_history
            WHERE COALESCE(delivery_state,'spoken') IN ('emitted','spoken','presented')
        ), native_memory_owned_batches AS MATERIALIZED (
            SELECT b.id FROM public.core_memory_batch b
            WHERE NOT b.history_hidden AND EXISTS (SELECT 1 FROM native_history_scopes s
                WHERE s.reader_identity_id=b.actor_identity_id AND s.playthrough_id=b.playthrough_id)
        ), native_memory_source_counts AS MATERIALIZED (
            SELECT d.batch_id,count(*) AS source_count,count(h.history_event_id) AS visible_count,
                count(*) FILTER (WHERE h.gamets IS NOT NULL AND h.gamets=frozen.gamets
                    AND b.input_payload->'events'->(d.position-1)->>'type'=h.type
                    AND b.input_payload->'events'->(d.position-1)->>'data'=btrim(h.data,E' \t\n\r'||chr(11))
                    AND b.input_payload->'events'->(d.position-1)->'history_event_id'=to_jsonb(d.history_event_id)) AS matched_count,
                min(h.gamets) AS first_gamets,max(h.gamets) AS last_gamets
            FROM native_memory_owned_batches owned JOIN public.core_memory_batch_source d ON d.batch_id=owned.id
            JOIN public.core_memory_batch b ON b.id=owned.id
            LEFT JOIN native_memory_visible_sources h ON h.history_event_id=d.history_event_id
            LEFT JOIN LATERAL (
                SELECT CASE WHEN jsonb_typeof(b.input_payload->'events'->(d.position-1)->'gamets')='number'
                    AND (b.input_payload->'events'->(d.position-1)->>'gamets') ~ '^[1-9][0-9]{0,15}$'
                    THEN CASE WHEN (b.input_payload->'events'->(d.position-1)->>'gamets')::bigint<=9007199254740991
                        THEN (b.input_payload->'events'->(d.position-1)->>'gamets')::bigint END END AS gamets
            ) frozen ON TRUE
            GROUP BY d.batch_id
        ), native_memory_direct_batches AS MATERIALIZED (
            SELECT b.* FROM public.core_memory_batch b JOIN native_memory_source_counts sources ON sources.batch_id=b.id
            WHERE sources.visible_count=sources.source_count AND sources.matched_count=sources.source_count
                AND sources.source_count=jsonb_array_length(b.input_payload->'events')
                AND b.first_gamets=sources.first_gamets AND b.last_gamets=sources.last_gamets
        ) ");
    }

    /** Check each batch against its own saved reader, then check inherited evidence against the pending save. */
    public static function embeddingBatches(string $pendingCte): string
    {
        return self::batchDependencies($pendingCte.", embedding_lineage(source_id) AS (
            -- Visit a shared ancestor once, regardless of how many pending summaries need it.
            SELECT batch_id FROM pending
            UNION
            SELECT prior.batch_id FROM embedding_lineage chain
            JOIN public.core_memory_batch_summary_source d ON d.batch_id=chain.source_id
            JOIN public.core_memory_summary prior ON prior.id=d.summary_id
            JOIN public.core_memory_batch parent ON parent.id=prior.batch_id
            JOIN public.core_memory_batch owner ON owner.id=chain.source_id
                AND parent.actor_identity_id=owner.actor_identity_id AND parent.playthrough_id=owner.playthrough_id
        ), embedding_roots AS (
            -- Include all replacements of each required source so an older version cannot become latest by omission.
            SELECT DISTINCT COALESCE(r.root_batch_id,chain.source_id) AS id FROM embedding_lineage chain
            LEFT JOIN public.core_memory_batch_rebuild r ON r.batch_id=chain.source_id
        ), embedding_family AS (
            SELECT id FROM embedding_roots
            UNION SELECT r.batch_id FROM public.core_memory_batch_rebuild r JOIN embedding_roots root ON root.id=r.root_batch_id
        ), embedding_batches AS MATERIALIZED (
            SELECT b.*,r.runtime_variant FROM embedding_family f JOIN public.core_memory_batch b ON b.id=f.id AND NOT b.history_hidden
            JOIN public.core_runtime_session r ON r.session_id=b.session_id AND r.playthrough_id=b.playthrough_id
            WHERE b.input_payload->>'schema'='synth.memory.input.v1'
        ) ".NativeHistorySql::embeddingSources().", embedding_evidence AS MATERIALIZED (
            -- Keep missing and invisible links in the denominator. A later cutoff cannot authorize a different batch.
            SELECT d.batch_id,h.session_id,h.generation,h.reader_player_id,max(h.history_event_id) AS last_event,
                min(h.gamets) AS first_gamets,max(h.gamets) AS last_gamets,count(*) AS sources,
                count(*) FILTER (WHERE frozen.event->'history_event_id'=to_jsonb(h.history_event_id)
                    AND frozen.event->'type'=to_jsonb(h.type)
                    AND COALESCE(h.delivery_state,'spoken') IN ('emitted','spoken','presented')
                    AND frozen.event->>'data'=btrim(h.data,E' \\t\\n\\r'||chr(11))
                    AND jsonb_typeof(frozen.event->'gamets')='number'
                    AND frozen.event->>'gamets'=h.gamets::text) AS matched
            FROM embedding_batches b JOIN public.core_memory_batch_source d ON d.batch_id=b.id
            LEFT JOIN native_history h ON h.batch_id=d.batch_id AND h.history_event_id=d.history_event_id
            CROSS JOIN LATERAL (SELECT b.input_payload->'events'->(d.position-1) AS event) frozen
            GROUP BY d.batch_id,h.session_id,h.generation,h.reader_player_id
        ), native_memory_direct_batches AS MATERIALIZED (
            SELECT b.* FROM embedding_batches b JOIN (
                SELECT batch_id,sum(sources) AS sources,min(first_gamets) AS first_gamets,max(last_gamets) AS last_gamets
                FROM embedding_evidence GROUP BY batch_id HAVING bool_and(sources=matched)
            ) evidence ON evidence.batch_id=b.id
            WHERE evidence.sources=CASE WHEN jsonb_typeof(b.input_payload->'events')='array'
                THEN jsonb_array_length(b.input_payload->'events') END
                AND evidence.first_gamets=b.first_gamets AND evidence.last_gamets=b.last_gamets
        ) ", true).", embedding_requirements AS MATERIALIZED (
            -- A batch has at most one prior. Keep the highest required event per saved scope,
            -- even if a later conversation draws from an earlier event on the same timeline.
            SELECT b.id,edge.parent_id,jsonb_object_agg(
                jsonb_build_array(e.session_id,e.generation,e.reader_player_id)::text,e.last_event) AS events
            FROM native_memory_batches b JOIN embedding_evidence e ON e.batch_id=b.id
            LEFT JOIN native_memory_summary_edges edge ON edge.id=b.id
            GROUP BY b.id,edge.parent_id
        ), embedding_history(id,events) AS (
            SELECT id,events FROM embedding_requirements WHERE parent_id IS NULL
            UNION ALL
            SELECT child.id,merged.events FROM embedding_history parent
            JOIN embedding_requirements child ON child.parent_id=parent.id
            CROSS JOIN LATERAL (
                SELECT jsonb_object_agg(key,last_event) AS events FROM (
                    SELECT key,max(value::bigint) AS last_event FROM (
                        SELECT * FROM jsonb_each_text(parent.events)
                        UNION ALL SELECT * FROM jsonb_each_text(child.events)
                    ) combined GROUP BY key
                ) required
                -- Native ancestry stops at 64 snapshots. No descendant can cover more scopes.
                HAVING count(*)<=64
            ) merged
        ), eligible AS (
            -- Check the pending save itself. An intermediate save may have a different cutoff.
            SELECT p.id FROM pending p JOIN embedding_history h ON h.id=p.batch_id
            WHERE NOT EXISTS (
                SELECT 1 FROM jsonb_each_text(h.events) required WHERE NOT EXISTS (
                    SELECT 1 FROM embedding_scopes s WHERE s.batch_id=h.id
                        AND jsonb_build_array(s.session_id,s.generation,s.reader_player_id)::text=required.key
                        AND s.cutoff>=required.value::bigint))
        ) ";
    }

    // Historical readers retain forgotten evidence. A new vector also requires active priors in the same lane.
    private static function batchDependencies(string $directBatches, bool $embedding=false): string
    {
        $sameLane=$embedding ? ' AND original.runtime_variant=b.runtime_variant' : '';
        $activePrior=$embedding ? " AND s.status='active' AND parent.runtime_variant=b.runtime_variant" : '';
        return $directBatches.", native_memory_batch_families AS MATERIALIZED (
            SELECT b.id,b.id AS root_id FROM native_memory_direct_batches b
            WHERE NOT EXISTS (SELECT 1 FROM public.core_memory_batch_rebuild rebuild WHERE rebuild.batch_id=b.id)
            UNION ALL
            SELECT b.id,rebuild.root_batch_id FROM public.core_memory_batch_rebuild rebuild
            JOIN native_memory_direct_batches b ON b.id=rebuild.batch_id
            JOIN native_memory_direct_batches original ON original.id=rebuild.root_batch_id
            WHERE original.actor_identity_id=b.actor_identity_id{$sameLane}
                AND original.playthrough_id=b.playthrough_id AND original.first_gamets=b.first_gamets
                AND original.last_gamets=b.last_gamets AND original.packed_message=b.packed_message
                AND original.input_payload->'events'=b.input_payload->'events'
                AND NOT EXISTS (SELECT 1 FROM public.core_memory_batch_rebuild nested WHERE nested.batch_id=original.id)
                AND NOT EXISTS (SELECT history_event_id,position FROM public.core_memory_batch_source WHERE batch_id=b.id
                    EXCEPT SELECT history_event_id,position FROM public.core_memory_batch_source WHERE batch_id=original.id)
        ), native_memory_latest_batches AS MATERIALIZED (
            SELECT root_id,max(id) AS id FROM native_memory_batch_families GROUP BY root_id
        ), native_memory_effective_summaries AS (
            SELECT s.id,s.batch_id,s.job_id,s.created_at,s.status,s.summary AS original_summary,
                COALESCE(edit.revision,0) AS summary_revision,COALESCE(edit.summary,s.summary) AS summary,
                CASE WHEN edit.revision IS NULL THEN s.embedding ELSE NULL::public.vector END AS embedding,
                COALESCE(edit.native_vec,s.native_vec) AS native_vec
            FROM public.core_memory_summary s JOIN native_memory_batch_families b ON b.id=s.batch_id
            LEFT JOIN LATERAL (SELECT revision,summary,native_vec FROM public.core_memory_summary_revision
                WHERE summary_id=s.id ORDER BY revision DESC LIMIT 1) edit ON TRUE
        ), native_memory_conversations AS NOT MATERIALIZED (
            -- Rebuilds match the same conversation within a batch family. Legacy jobs and the owner are slot one.
            SELECT s.*,CASE WHEN j.payload->>'schema'='synth.memory.result.v1'
                THEN (j.payload->>'conversation')::integer ELSE 1 END AS conversation_no
            FROM native_memory_effective_summaries s JOIN public.core_worker_job j ON j.id=s.job_id
        ), native_memory_summary_edges AS MATERIALIZED (
            SELECT b.id,s.batch_id AS parent_id,
                d.summary_revision=current.summary_revision AND latest.id=s.batch_id AS current_reference
            FROM native_memory_direct_batches b
            JOIN native_memory_batch_families child_family ON child_family.id=b.id
            JOIN public.core_memory_batch_summary_source d ON d.batch_id=b.id
            JOIN public.core_memory_summary s ON s.id=d.summary_id
            JOIN native_memory_effective_summaries current ON current.id=s.id
            JOIN native_memory_batch_families family ON family.id=s.batch_id
            JOIN native_memory_latest_batches latest ON latest.root_id=family.root_id
            LEFT JOIN public.core_memory_summary_revision frozen ON frozen.summary_id=s.id AND frozen.revision=d.summary_revision
            JOIN native_memory_direct_batches parent ON parent.id=s.batch_id
            WHERE parent.actor_identity_id=b.actor_identity_id AND parent.playthrough_id=b.playthrough_id{$activePrior}
                AND parent.last_gamets<b.first_gamets
                AND b.input_payload->'previous_summary'->>'id'=s.id::text
                AND ((NOT jsonb_exists(b.input_payload->'previous_summary','revision') AND d.summary_revision=0)
                    OR (jsonb_typeof(b.input_payload->'previous_summary'->'revision')='number'
                        AND b.input_payload->'previous_summary'->>'revision'=d.summary_revision::text))
                AND b.input_payload->'previous_summary'->>'summary'=CASE WHEN d.summary_revision=0 THEN s.summary ELSE frozen.summary END
        ), native_memory_valid_batches(id) AS (
            SELECT b.id FROM native_memory_direct_batches b JOIN native_memory_batch_families family ON family.id=b.id
            WHERE NOT jsonb_exists(b.input_payload,'previous_summary')
                AND NOT EXISTS (SELECT 1 FROM public.core_memory_batch_summary_source d WHERE d.batch_id=b.id)
            UNION
            SELECT edge.id FROM native_memory_valid_batches valid
                JOIN native_memory_summary_edges edge ON edge.parent_id=valid.id
        ), native_memory_evidence_batches AS MATERIALIZED (
            SELECT b.* FROM native_memory_direct_batches b JOIN native_memory_valid_batches valid USING (id)
        ), native_memory_unarchived AS MATERIALIZED (
            SELECT b.* FROM native_memory_evidence_batches b
            JOIN native_memory_latest_batches latest ON latest.id=b.id
            LEFT JOIN public.core_memory_batch_control control ON control.batch_id=latest.root_id
            WHERE NOT COALESCE(control.archived,FALSE)
        ), native_memory_recallable(id) AS (
            SELECT b.id FROM native_memory_unarchived b WHERE NOT jsonb_exists(b.input_payload,'previous_summary')
            UNION
            SELECT edge.id FROM native_memory_recallable parent
                JOIN native_memory_summary_edges edge ON edge.parent_id=parent.id
                JOIN native_memory_unarchived child ON child.id=edge.id
                WHERE edge.current_reference
        ), native_memory_batches AS MATERIALIZED (
            SELECT b.* FROM native_memory_unarchived b JOIN native_memory_recallable valid USING(id)
        ), native_memory_forgotten_families AS (
            SELECT DISTINCT f.root_id FROM native_memory_batch_families f
            JOIN public.core_memory_summary s ON s.batch_id=f.id WHERE s.status='forgotten'
        ), native_memory_generation_batches AS (
            -- Preserve published descendants and coverage. New work rechecks its exact prior, and a
            -- whole-window rebuild cannot recreate a forgotten result, even after enqueue.
            SELECT b.* FROM native_memory_batches b JOIN native_memory_batch_families f ON f.id=b.id
            WHERE NOT EXISTS (SELECT 1 FROM native_memory_forgotten_families blocked WHERE blocked.root_id=f.root_id)
                AND NOT EXISTS (SELECT 1 FROM public.core_memory_batch_summary_source d
                    JOIN public.core_memory_summary prior ON prior.id=d.summary_id
                    WHERE d.batch_id=b.id AND prior.status<>'active')
        ) ";
    }

    /** An empty native_profiles CTE, for the player diary role that has no saved profile revisions. */
    public static function noProfiles(): string
    {
        return ', native_profiles AS (SELECT NULL::bigint AS history_event_id, NULL::bigint AS actor_identity_id WHERE false)';
    }

    /** The integrity-checked diary chain (native_diaries) of one reader role after $cte (history and profile CTEs). */
    public static function diaryHistory(string $cte,int $actorId,string $role): string
    {
        $playerOwned=$role!=='npc';
        $selection=$playerOwned
            ? "origin.player_identity_id=a.id AND p.canonical_event#>>'{payload,include_$role}'='true'
                AND p.canonical_event->'capabilities' @> '[\"diary.manual.$role\"]'::jsonb
                AND upper(origin.context_payload#>>'{player,form_id}')=upper(a.full_form_id)
                AND lower(origin.context_payload#>>'{player,origin_plugin}')=lower(a.origin_plugin)
                AND origin.context_payload#>>'{player,playthrough_id}'=a.playthrough_id
                AND i.input_payload#>'{binding,identity}'=origin.context_payload->'player'
                AND i.input_payload#>>'{binding,$role}'='true'
                AND i.input_payload#>>'{binding,name}'=".($role==='narrator' ? "'The Narrator'" : "origin.context_payload#>>'{player,display_name}'")
            : "p.canonical_event->'capabilities' @> '[\"diary.manual.npc\"]'::jsonb
                AND (origin.target_identity_id=a.id OR origin.audience_identity_ids @> jsonb_build_array(a.id))
                AND EXISTS(SELECT 1 FROM jsonb_array_elements(p.canonical_event#>'{payload,actors}') actor
                    WHERE upper(actor->>'form_id')=upper(a.full_form_id) AND lower(actor->>'origin_plugin')=lower(a.origin_plugin)
                        AND actor->>'playthrough_id'=h.playthrough_id)";
        // Freeze scoped inputs and check each referenced source once, not once for every journal using it.
        return $cte.", diary_scoped_inputs AS MATERIALIZED (
            SELECT i.*,scope.cutoff,scope.playthrough_id AS saved_playthrough_id
            FROM native_history_scopes scope JOIN public.core_diary_input i
                ON i.session_id=scope.session_id AND i.generation=scope.generation AND i.actor_identity_id=scope.reader_identity_id
                    AND ($actorId=0 OR i.actor_identity_id=$actorId) AND i.diary_role='$role'
            WHERE EXISTS(SELECT 1 FROM public.core_diary_result accepted WHERE accepted.input_id=i.id AND accepted.history_event_id<=scope.cutoff)
        ), diary_visible_sources AS MATERIALIZED (
            SELECT visible.history_event_id,visible.reader_identity_id FROM native_history visible
            WHERE EXISTS(SELECT 1 FROM public.core_diary_input_source source JOIN diary_scoped_inputs input ON input.id=source.input_id
                WHERE source.history_event_id=visible.history_event_id AND input.actor_identity_id=visible.reader_identity_id)
        ), diary_valid_inputs AS MATERIALIZED (
            SELECT i.* FROM diary_scoped_inputs i
            WHERE i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
                AND ('$role'<>'player' OR i.profile_revision_id IS NULL)
                AND i.input_payload->>'actor_identity_id'=i.actor_identity_id::text AND i.input_payload->>'diary_role'=i.diary_role
                AND i.input_payload->'prior_revision'=COALESCE(to_jsonb(i.prior_history_event_id),'null'::jsonb)
                AND i.input_payload->'profile_revision'=COALESCE(to_jsonb(i.profile_revision_id),'null'::jsonb)
                AND (i.profile_revision_id IS NULL OR EXISTS(SELECT 1 FROM native_profiles profile WHERE profile.history_event_id=i.profile_revision_id AND profile.actor_identity_id=i.actor_identity_id))
                AND (SELECT count(*) FROM public.core_diary_input_source s WHERE s.input_id=i.id)=jsonb_array_length(i.input_payload->'history')
                AND NOT EXISTS(SELECT 1 FROM public.core_diary_input_source s LEFT JOIN diary_visible_sources visible ON visible.history_event_id=s.history_event_id AND visible.reader_identity_id=i.actor_identity_id
                    LEFT JOIN public.core_history_event original ON original.id=s.history_event_id
                    WHERE s.input_id=i.id AND (visible.history_event_id IS NULL
                        OR s.source_sha256<>encode(sha256(convert_to(original.event_payload::text,'UTF8')),'hex')
                        OR NOT EXISTS(SELECT 1 FROM jsonb_array_elements(i.input_payload->'history') evidence
                            WHERE evidence->>'history_event_id'=s.history_event_id::text AND evidence->>'source_sha256'=s.source_sha256)))
        ), diary_candidates AS (
            SELECT r.history_event_id,r.result_payload,i.prior_history_event_id,i.actor_identity_id,
                COALESCE(i.input_payload#>>'{prior_diary,content_revision}','0') AS prior_content_revision,
                i.input_payload->'prior_diary' AS prior_content,
                p.canonical_event#>>'{payload,reason}' AS reason,h.event_payload->>'ts' AS published_at,
                h.event_payload->>'gamets' AS gamets,
                CASE WHEN r.embedding_sha256=encode(sha256(convert_to(r.embedding::text,'UTF8')),'hex')
                    AND r.embedding_text_sha256=encode(sha256(convert_to(r.result_payload->>'content','UTF8')),'hex')
                    THEN r.embedding ELSE NULL::public.vector END AS embedding
            FROM diary_valid_inputs i
            JOIN public.core_diary_result r ON r.input_id=i.id
            JOIN public.core_history_event h ON h.id=r.history_event_id AND h.id<=i.cutoff
                AND h.session_id=i.session_id AND h.generation=i.generation AND h.context_sequence=i.context_sequence
                AND h.request_id=i.request_id AND h.playthrough_id=i.saved_playthrough_id
                AND h.event_payload->>'type'='diary_result' AND h.event_payload->>'delivery_state'='derived'
                AND h.event_payload->'diary_result'=r.result_payload AND h.event_payload->>'diary_result_sha256'=r.result_sha256
                AND h.event_payload->>'diary_input_sha256'=i.input_sha256
            JOIN public.core_request_execution e ON e.session_id=i.session_id AND e.request_id=i.request_id AND e.generation=i.generation
                AND e.event_type='diary_request' AND e.state='complete'
            JOIN public.core_protocol_event p ON p.session_id=e.session_id AND p.request_id=e.request_id AND p.generation=e.generation
                AND p.turn_id=e.turn_id AND p.event_type=e.event_type AND p.event_sha256=e.request_sha256
                AND p.canonical_event=i.input_payload->'owner' AND p.canonical_event->>'protocol_version'='2'
                AND p.canonical_event->>'context_sequence'=i.context_sequence::text
                AND (p.canonical_event#>>'{payload,reason}'='manual' OR (
                    p.canonical_event#>>'{payload,reason}' IN ('sleep','wait')
                    AND p.canonical_event->'capabilities' @> jsonb_build_array('diary.automatic.'||(p.canonical_event#>>'{payload,reason}'))
                    AND i.input_payload#>'{automation,enabled}'='true'::jsonb
                    AND jsonb_typeof(i.input_payload#>'{automation,cooldown_seconds}')='number'))
            JOIN public.core_runtime_context origin ON origin.session_id=i.session_id AND origin.generation=i.generation
                AND origin.snapshot_sequence=i.context_sequence AND origin.playthrough_id=h.playthrough_id
            JOIN public.core_actor_identity a ON a.id=i.actor_identity_id AND a.game='fo4' AND a.playthrough_id=h.playthrough_id
            WHERE r.result_sha256=encode(sha256(convert_to(r.result_payload::text,'UTF8')),'hex')
                AND i.input_payload->'context'=origin.context_payload
                AND ($selection)
        ), diary_chain AS (
            SELECT * FROM diary_candidates WHERE prior_history_event_id IS NULL
            UNION ALL SELECT c.* FROM diary_candidates c JOIN diary_chain parent ON c.prior_history_event_id=parent.history_event_id
                AND c.actor_identity_id=parent.actor_identity_id AND c.history_event_id>parent.history_event_id
        ), diary_scoped_controls AS MATERIALIZED (
            SELECT r.*,h.event_payload,h.session_id,h.generation,h.context_sequence,h.request_id,d.actor_identity_id,
                h.playthrough_id
            FROM native_history_scopes scope JOIN public.core_history_event h
                ON h.session_id=scope.session_id AND h.generation=scope.generation
                    AND h.playthrough_id=scope.playthrough_id AND h.id<=scope.cutoff
            JOIN public.core_diary_control_revision r ON r.history_event_id=h.id
            JOIN diary_chain d ON d.history_event_id=r.diary_id AND d.actor_identity_id=scope.reader_identity_id
        ), diary_control_candidates AS (
            SELECT c.* FROM diary_scoped_controls c
            JOIN public.core_runtime_context origin ON origin.session_id=c.session_id AND origin.generation=c.generation
                AND origin.snapshot_sequence=c.context_sequence AND origin.playthrough_id=c.playthrough_id
            WHERE c.request_id IS NULL AND c.event_payload->>'type'='diary_control'
                AND c.event_payload->>'delivery_state'='derived'
                AND c.control_sha256=encode(sha256(convert_to(c.control_payload::text,'UTF8')),'hex')
                AND c.event_payload->'diary_control'=c.control_payload AND c.event_payload->>'diary_control_sha256'=c.control_sha256
                AND c.control_payload->>'actor_id'=c.actor_identity_id::text AND c.control_payload->>'diary_role'='$role'
                AND c.control_payload->>'diary_id'=c.diary_id::text
                AND c.control_payload->'prior_revision'=COALESCE(to_jsonb(c.prior_revision_id),'null'::jsonb)
                AND ((c.control_payload->>'schema'='synth.diary.control.v1' AND c.control_payload->>'action' IN ('archive','restore'))
                    OR (c.control_payload->>'schema'='synth.diary.control.v2' AND c.control_payload->>'action'='edit'
                        AND jsonb_typeof(c.control_payload->'result')='object'
                        AND (c.control_payload->'result')-ARRAY['topic','content']='{}'::jsonb
                        AND jsonb_typeof(c.control_payload#>'{result,topic}')='string'
                        AND jsonb_typeof(c.control_payload#>'{result,content}')='string'
                        AND octet_length(c.control_payload#>>'{result,topic}') BETWEEN 1 AND 512
                        AND octet_length(c.control_payload#>>'{result,content}') BETWEEN 1 AND 65536
                        AND c.control_payload#>>'{result,topic}' ~ '[^[:space:]]'
                        AND c.control_payload#>>'{result,content}' ~ '[^[:space:]]'))
                AND (('$role'='npc' AND c.actor_identity_id<>origin.player_identity_id)
                    OR ('$role'<>'npc' AND c.actor_identity_id=origin.player_identity_id))
        ), diary_valid_controls AS (
            SELECT * FROM diary_control_candidates WHERE prior_revision_id IS NULL
            UNION ALL SELECT c.* FROM diary_control_candidates c JOIN diary_valid_controls parent
                ON c.prior_revision_id=parent.history_event_id AND c.diary_id=parent.diary_id
                    AND c.history_event_id>parent.history_event_id
        ), diary_control_state AS (
            SELECT d.history_event_id,COALESCE(latest.history_event_id,0) AS control_revision,
                COALESCE(latest.control_payload->>'action'='archive',false) AS archived,
                COALESCE(edited.history_event_id,0) AS content_revision,edited.control_payload->'result' AS edited_payload,
                EXISTS(SELECT 1 FROM diary_scoped_controls raw WHERE raw.diary_id=d.history_event_id
                    AND NOT EXISTS(SELECT 1 FROM diary_valid_controls valid WHERE valid.history_event_id=raw.history_event_id)) AS control_unavailable
            FROM diary_chain d LEFT JOIN LATERAL (SELECT * FROM diary_valid_controls c WHERE c.diary_id=d.history_event_id
                ORDER BY c.history_event_id DESC LIMIT 1) latest ON true
            LEFT JOIN LATERAL (SELECT * FROM diary_valid_controls c WHERE c.diary_id=d.history_event_id AND c.control_payload->>'action'='edit'
                ORDER BY c.history_event_id DESC LIMIT 1) edited ON true
        ), native_diary_entries AS (
            SELECT d.*,c.control_revision,c.archived,c.control_unavailable,
                COALESCE(c.edited_payload,d.result_payload) AS effective_payload,c.content_revision,false AS dependency_stale,
                (c.archived OR c.control_unavailable) AS recall_blocked
            FROM diary_chain d JOIN diary_control_state c USING(history_event_id) WHERE d.prior_history_event_id IS NULL
            UNION ALL SELECT d.*,c.control_revision,c.archived,c.control_unavailable,
                COALESCE(c.edited_payload,d.result_payload),c.content_revision,dependency.stale,
                (parent.recall_blocked OR c.archived OR c.control_unavailable OR dependency.stale) AS recall_blocked
            FROM diary_chain d JOIN diary_control_state c USING(history_event_id)
            JOIN native_diary_entries parent ON d.prior_history_event_id=parent.history_event_id
                AND d.actor_identity_id=parent.actor_identity_id AND d.history_event_id>parent.history_event_id
            CROSS JOIN LATERAL (SELECT (parent.dependency_stale OR d.prior_content_revision<>parent.content_revision::text
                OR d.prior_content->>'topic' IS DISTINCT FROM parent.effective_payload->>'topic'
                OR d.prior_content->>'content' IS DISTINCT FROM parent.effective_payload->>'content') AS stale) dependency
        ), native_diaries AS (
            SELECT history_event_id,effective_payload AS result_payload,prior_history_event_id,actor_identity_id,reason,published_at,gamets,
                CASE WHEN content_revision=0 THEN embedding ELSE NULL::public.vector END AS embedding,content_revision
            FROM native_diary_entries WHERE NOT recall_blocked
        ) ";
    }

    /** The ranked candidate pool over $source (recall_candidates or diary_ranked), or its $scenes newest rows when $recent. */
    public static function candidateQuery(string $source, bool $hybrid, bool $recent=false, int $scenes=1): string
    {
        if (!in_array($source,['recall_candidates','diary_ranked'],true)) throw new \LogicException('Unknown memory candidate source');
        // Order each bounded pool by the same score used after merging diaries and summaries.
        // A missing or zero vector has no cosine distance and competes on text alone.
        $ranked="SELECT *,CASE WHEN distance IS NOT NULL THEN 1 - recall_score END AS mixed_distance
            FROM (SELECT *,CASE WHEN distance IS NULL THEN rank_any
                ELSE 0.7 * GREATEST(0, 1 - distance) + 0.3 * rank_any END AS recall_score FROM $source) scored";
        if ($recent) return " $ranked ORDER BY gamets_truncated DESC,rowid DESC LIMIT ".max(1,$scenes);
        if (!$hybrid) return " $ranked ORDER BY rank_any DESC,rank_all DESC,gamets_truncated DESC,rowid DESC LIMIT 50";
        return ", ranked_memory_candidates AS MATERIALIZED ($ranked)
            (SELECT * FROM ranked_memory_candidates WHERE distance IS NOT NULL
                ORDER BY mixed_distance ASC,distance ASC,gamets_truncated DESC,rowid DESC LIMIT 50)
            UNION ALL
            (SELECT * FROM ranked_memory_candidates WHERE distance IS NULL AND rank_any>0
                ORDER BY rank_any DESC,rank_all DESC,gamets_truncated DESC,rowid DESC LIMIT 50)";
    }

    /** The native memory recall statement (:floor, :any, :all, :vector) after the visible batch CTE. */
    public static function recallQuery(string $batchCte, bool $hybrid, bool $recent, int $scenes=1): string
    {
        return $batchCte.", recall_query AS (
            SELECT CAST(:floor AS bigint) AS floor,
                CASE WHEN :any='' THEN NULL::tsquery ELSE to_tsquery('english'::regconfig,:any) END AS any_query,
                CASE WHEN :all='' THEN NULL::tsquery ELSE to_tsquery('english'::regconfig,:all) END AS all_query,
                CAST(:vector AS public.vector) AS search_vector
        ), visible_summaries AS (
            SELECT s.*,b.last_gamets AS gamets_truncated FROM native_memory_effective_summaries s
                JOIN native_memory_batches b ON b.id=s.batch_id
            -- A forgotten summary stays in the chain (later batches still validate against it) but is never recalled.
            WHERE s.status='active'
        ), recall_candidates AS (
            SELECT s.id AS rowid,s.summary,s.summary_revision,s.gamets_truncated,'dialogue'::text AS classifier,'native'::text AS memory_source,
                COALESCE(ts_rank_cd(s.native_vec,q.any_query,32),0) AS rank_any,
                COALESCE(ts_rank(s.native_vec,q.all_query),0) AS rank_all,
                NULLIF(s.embedding <=> q.search_vector,'NaN'::float8) AS distance
            FROM visible_summaries s CROSS JOIN recall_query q
            WHERE (q.floor<=0 OR s.gamets_truncated<q.floor)
                ".($recent || $hybrid ? '' : "AND NOT (s.native_vec @@ to_tsquery('english'::regconfig,'Reminiscence'))")."
                AND ".($recent ? 'TRUE' : '((q.search_vector IS NOT NULL AND s.embedding IS NOT NULL)
                    OR (s.embedding IS NULL AND s.native_vec @@ q.any_query)
                    OR (q.search_vector IS NULL AND s.native_vec @@ q.any_query))')."
        )".self::candidateQuery('recall_candidates',$hybrid,$recent,$scenes);
    }

    /** The diary recall statement ($1 floor, $2 any, $3 all, $4 vector) after the diary history CTE. */
    public static function diaryRecallQuery(string $diaryCte, bool $hybrid): string
    {
        return $diaryCte.", diary_search AS (
            SELECT history_event_id AS rowid,COALESCE(NULLIF(content_revision,0),history_event_id) AS summary_revision,
                result_payload->>'content' AS summary,embedding,
                CASE WHEN gamets ~ '^[0-9]{1,16}$' THEN gamets::bigint ELSE NULL END AS gamets_truncated,
                to_tsvector('english'::regconfig,COALESCE(result_payload->>'topic','')||' '||(result_payload->>'content')) AS document
            FROM native_diaries
        ), diary_ranked AS (
            SELECT rowid,summary_revision,summary,gamets_truncated,'diary'::text AS classifier,
                'native_diary'::text AS memory_source,
                ts_rank_cd(document,to_tsquery('english'::regconfig,$2),32) AS rank_any,
                ts_rank(document,to_tsquery('english'::regconfig,$3)) AS rank_all,
                NULLIF(embedding <=> $4::public.vector,'NaN'::float8) AS distance
            FROM diary_search WHERE gamets_truncated IS NOT NULL AND ($1::bigint<=0 OR gamets_truncated<$1)
                AND (($4::public.vector IS NOT NULL AND embedding IS NOT NULL)
                    OR (embedding IS NULL AND document @@ to_tsquery('english'::regconfig,$2))
                    OR ($4::public.vector IS NULL AND document @@ to_tsquery('english'::regconfig,$2)))
                ".(!$hybrid ? "AND NOT (document @@ to_tsquery('english'::regconfig,'Reminiscence'))" : '')."
        )".self::candidateQuery('diary_ranked',$hybrid);
    }
}

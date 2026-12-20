<?php

// The saved-history SQL text the native readers share: the bounded ancestry CTE over copied insertion evidence
// (native_history_scopes, native_history), the history rows projection with its insertion-time ownership rules, the receipt
// speech proof join and the wait consequence visibility. Callers splice the returned text into their own statements; the
// fragments contain the jsonb `?` operator, so a DAO that runs one through DBAL passes it through JsonbOperatorSql first.
// managers/MessageHandler/Native/synth_protocol_state.php resolves the reader and validates the inputs before calling here.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Builds the native saved-history CTEs as SQL text. */
final class NativeHistorySql
{
    /**
     * The ancestry CTE (native_ancestry, native_history_scopes) and the native_history rows for one validated v2 event. Literals
     * are escaped on the legacy session $db; synth_protocol_history_cte resolved the reader and checked the options.
     */
    public static function history(object $db, mixed $sessionId, mixed $runtimeVariant, int $generation, int $sequence, string $actor,
        ?int $relationshipReaderIdentityId, bool $playerPerspective, bool $narratorJournals, ?int $journalReaderIdentityId,
        string $journalKind, bool $readerRejected, bool $responseRoles, bool $materializeHistory, bool $readerFirstVisibility): string
    {
        $session = $db->escapeLiteral($sessionId);
        $variant = $db->escapeLiteral($runtimeVariant);
        $actorSql = $db->escapeLiteral(trim($actor));
        // Explicit workers and validated action continuations may select a contextual NPC.
        $readerSql='c.target_identity_id';$readerGuard=$readerRejected ? ' AND FALSE' : '';$readerJoin='';
        $requiredReader='c.target_identity_id';
        if ($narratorJournals || $journalReaderIdentityId!==null) {
            // Administrative inspection (zero selects the author directory) never impersonates Narrator.
            // Each journal keeps its NPC's insertion-time visibility; only the saved ancestry is shared.
            $readerSql=$requiredReader='journal_actor.id';
            $readerJoin=" JOIN public.core_actor_identity journal_actor ON journal_actor.game='fo4'
                AND journal_actor.playthrough_id=c.playthrough_id AND journal_actor.id<>c.player_identity_id
                AND ".($journalKind==='middleterm'
                    ? 'EXISTS(SELECT 1 FROM public.core_middleterm_input journal WHERE journal.actor_identity_id=journal_actor.id)'
                    : "EXISTS(SELECT 1 FROM public.core_diary_input journal WHERE journal.actor_identity_id=journal_actor.id AND journal.diary_role='npc')")
                .($journalReaderIdentityId===null || $journalReaderIdentityId===0 ? '' : ' AND journal_actor.id='.$journalReaderIdentityId);
        }
        if ($playerPerspective) {
            $readerSql=$requiredReader='c.player_identity_id';
        }
        if ($relationshipReaderIdentityId!==null) {
            $readerSql=$requiredReader=strval($relationshipReaderIdentityId);
            $readerGuard=self::contextualReader($readerSql);
        }
        return "WITH RECURSIVE ".self::ancestry($readerSql, "{$readerJoin}
            WHERE c.session_id={$session} AND c.generation={$generation} AND c.snapshot_sequence={$sequence}
                AND r.state='active' AND r.active_generation=c.generation AND r.playthrough_id=c.playthrough_id
                AND r.runtime_variant={$variant} AND c.history_event_id IS NOT NULL
                AND {$requiredReader} IS NOT NULL
                {$readerGuard}
                AND ({$actorSql}='' OR lower(btrim(c.context_payload->'target'->>'display_name'))=lower({$actorSql}))", $variant).",
        native_history_scopes AS (
            SELECT session_id,generation,playthrough_id,reader_identity_id,reader_player_id,MIN(history_event_id) AS cutoff
            FROM native_ancestry GROUP BY session_id,generation,playthrough_id,reader_identity_id,reader_player_id
        ) ".self::historyRows(false,$responseRoles,$materializeHistory,readerFirstVisibility:$readerFirstVisibility);
    }

    /**
     * The ancestry CTE and native_history rows for one bound NPC away from any scene (Background Life): the saved ancestry starts
     * at the newest frozen context of a load at or before its sequence, and each row keeps its insertion-time visibility for that
     * NPC. Named DBAL parameters: :hsession, :hgeneration, :hsequence, :hplaythrough, :hreader (an fo4 actor identity id of the
     * playthrough, never its player). Pass the text through JsonbOperatorSql::plain().
     */
    public static function boundReaderHistory(): string
    {
        return "WITH RECURSIVE ".self::ancestry('CAST(:hreader AS bigint)', "
            WHERE c.session_id=:hsession AND c.generation=:hgeneration AND c.playthrough_id=:hplaythrough
                AND c.snapshot_sequence=(SELECT max(x.snapshot_sequence) FROM public.core_runtime_context x
                    WHERE x.session_id=:hsession AND x.generation=:hgeneration AND x.playthrough_id=:hplaythrough
                        AND x.snapshot_sequence<=:hsequence AND x.history_event_id IS NOT NULL)
                AND c.history_event_id IS NOT NULL AND c.player_identity_id IS NOT NULL
                AND EXISTS(SELECT 1 FROM public.core_actor_identity reader WHERE reader.id=CAST(:hreader AS bigint)
                    AND reader.game='fo4' AND reader.playthrough_id=c.playthrough_id AND reader.id<>c.player_identity_id)",
            "(SELECT runtime_variant FROM public.core_runtime_session WHERE session_id=:hsession)").",
        native_history_scopes AS (
            SELECT session_id,generation,playthrough_id,reader_identity_id,reader_player_id,MIN(history_event_id) AS cutoff
            FROM native_ancestry GROUP BY session_id,generation,playthrough_id,reader_identity_id,reader_player_id
        ) ".self::historyRows();
    }

    /** Replay each frozen reader separately, even when two batches share a session or actor. */
    public static function embeddingSources(): string
    {
        return ", ".self::ancestry('b.actor_identity_id', "JOIN embedding_batches b
                ON b.session_id=c.session_id AND b.generation=c.generation AND b.context_sequence=c.snapshot_sequence
                    AND b.playthrough_id=c.playthrough_id
            WHERE c.history_event_id IS NOT NULL".self::contextualReader('b.actor_identity_id')).",
        embedding_scopes AS MATERIALIZED (
            SELECT batch_id,session_id,generation,playthrough_id,reader_identity_id,reader_player_id,MIN(history_event_id) AS cutoff
            FROM native_ancestry GROUP BY batch_id,session_id,generation,playthrough_id,reader_identity_id,reader_player_id
        ), native_history_scopes AS (
            SELECT s.*,d.history_event_id FROM embedding_scopes s
            JOIN public.core_memory_batch_source d ON d.batch_id=s.batch_id
        ) ".self::historyRows(memorySources:true);
    }

    /** The stored actor ID and its Fallout identity must both belong to the captured scene. */
    private static function contextualReader(string $readerSql): string
    {
        return " AND EXISTS(SELECT 1 FROM public.core_actor_identity reader
                WHERE reader.id=$readerSql AND reader.game='fo4' AND reader.playthrough_id=c.playthrough_id
                    AND reader.id<>c.player_identity_id
                    AND (reader.id=c.target_identity_id OR c.audience_identity_ids @> jsonb_build_array(reader.id))
                    AND EXISTS(SELECT 1 FROM jsonb_array_elements(jsonb_build_array(c.context_payload->'target')
                        ||COALESCE(c.context_payload->'audience','[]'::jsonb)) identity
                        WHERE upper(identity->>'form_id')=upper(reader.full_form_id)
                            AND lower(identity->>'origin_plugin')=lower(reader.origin_plugin)
                            AND identity->>'playthrough_id'=reader.playthrough_id))";
    }

    /** Anchor receipt reads at the exact enrolled responder and the captured player's save. */
    public static function merchantScopes(bool $meeting = false): string
    {
        // A meeting can recall stock for enrolled participants only, independently of the dialogue target.
        $target = $meeting ? '' : 'AND c.target_identity_id=?';
        return "WITH RECURSIVE ".self::ancestry('c.target_identity_id', "
            WHERE c.session_id=? AND c.generation=? AND c.snapshot_sequence=? AND c.playthrough_id=?
                {$target} AND c.player_identity_id=? AND c.history_event_id IS NOT NULL
                AND r.runtime_variant='flat' AND r.state='active' AND r.active_generation=c.generation
                AND r.playthrough_id=c.playthrough_id", "'flat'", true).",
        scopes AS (
            SELECT session_id,generation,playthrough_id,reader_identity_id,reader_player_id,MIN(history_event_id) AS cutoff
            FROM native_ancestry GROUP BY session_id,generation,playthrough_id,reader_identity_id,reader_player_id
        ) ";
    }

    /** Resolve the unique loaded player's ancestry for attitude reads outside a scene. */
    public static function attitudeAncestry(): string {
        return self::ancestry('CAST(:actor AS bigint)', "
            WHERE r.state = 'active' AND r.active_generation = c.generation
                AND r.playthrough_id = c.playthrough_id AND c.playthrough_id = :playthrough
                AND c.player_identity_id = :subject AND c.history_event_id IS NOT NULL
                AND c.snapshot_sequence = (SELECT max(x.snapshot_sequence) FROM public.core_runtime_context x
                    WHERE x.session_id = c.session_id AND x.generation = c.generation)
                AND NOT EXISTS (SELECT 1 FROM public.core_runtime_session other
                    WHERE other.playthrough_id = r.playthrough_id AND other.state = 'active'
                        AND other.session_id <> r.session_id)",
            "(SELECT runtime_variant FROM public.core_runtime_session WHERE session_id = n.session_id)", true);
    }

    /** Follow the same bounded save anchors for live readers and background embedding captures. */
    private static function ancestry(string $readerSql, string $selection, ?string $liveVariant = null, bool $samePlayer = false): string
    {
        // A live request supplies one escaped variant. Offline batches carry their own through each hop.
        $batch = $liveVariant === null ? 'b.id AS batch_id,r.runtime_variant,' : '';
        $parentBatch = $liveVariant === null ? 'n.batch_id,n.runtime_variant,' : '';
        $parentPlayer = $liveVariant === null || $samePlayer ? ' AND p.player_identity_id=n.reader_player_id' : '';
        $variant = $liveVariant ?? 'n.runtime_variant';
        // Stored anchors passed ingress validation. CASE also contains malformed legacy/manual JSON before casting.
        $parentGeneration = "CASE WHEN n.context_payload->'loaded_context'->>'generation' ~ '^[1-9][0-9]{0,15}$'
            THEN (n.context_payload->'loaded_context'->>'generation')::bigint ELSE NULL END";
        $parentSequence = "CASE WHEN n.context_payload->'loaded_context'->>'context_sequence' ~ '^[1-9][0-9]{0,15}$'
            THEN (n.context_payload->'loaded_context'->>'context_sequence')::bigint ELSE NULL END";
        return "native_ancestry AS (
            SELECT c.session_id,c.generation,c.snapshot_sequence,c.playthrough_id,c.history_event_id,
                CASE WHEN c.history_parent IS NULL THEN c.context_payload
                    ELSE jsonb_set(c.context_payload, '{loaded_context}', c.history_parent) END AS context_payload,
                {$readerSql} AS reader_identity_id,c.player_identity_id AS reader_player_id,{$batch}
                1 AS depth, ARRAY[c.session_id||'/'||c.generation||'/'||c.snapshot_sequence] AS path
            FROM public.core_runtime_context c JOIN public.core_runtime_session r USING (session_id) {$selection}
            UNION ALL
            SELECT p.session_id,p.generation,p.snapshot_sequence,p.playthrough_id,p.history_event_id,
                CASE WHEN p.history_parent IS NULL THEN p.context_payload
                    ELSE jsonb_set(p.context_payload, '{loaded_context}', p.history_parent) END AS context_payload,
                n.reader_identity_id,n.reader_player_id,{$parentBatch}
                n.depth+1,n.path||(p.session_id||'/'||p.generation||'/'||p.snapshot_sequence)
            FROM native_ancestry n JOIN public.core_runtime_context p
                ON p.session_id=n.context_payload->'loaded_context'->>'session_id'
                AND p.generation=({$parentGeneration}) AND p.snapshot_sequence=({$parentSequence})
                AND p.playthrough_id=n.playthrough_id{$parentPlayer}
                AND p.playthrough_id=n.context_payload->'loaded_context'->>'playthrough_id'
            JOIN public.core_runtime_session r ON r.session_id=p.session_id AND r.runtime_variant={$variant}
            WHERE n.depth<64 AND p.history_event_id IS NOT NULL
                AND NOT (p.session_id||'/'||p.generation||'/'||p.snapshot_sequence)=ANY(n.path)
        ) ";
    }

    /** The receipt speech proof join; each alias renames the matching table alias of the fragment. */
    public static function receiptSpeechJoin(string $history='h', string $scene='origin', string $record='original', string $alias='receipt_speech'): string
    {
        foreach ([$history,$scene,$record,$alias] as $name)
            if (preg_match('/^[a-z_][a-z0-9_]*$/D',$name)!==1) throw new \InvalidArgumentException('Invalid receipt proof alias');
        // A terminal receipt already committed this exact utterance and history together. Keep its canonical attribution
        // after cancellation clears replay bytes; neither this proof nor a speaker name grants a new witness.
        $join="LEFT JOIN LATERAL (
            SELECT jsonb_build_object('role','npc','speaker_identity_id',matched.speaker_identity_id,
                'line_id',matched.line_id,'speaker',matched.speaker,'listener_state',matched.listener_state,
                'listener',matched.listener,'listener_identity_id',matched.listener_identity_id) AS proof
            FROM (
                SELECT u.line_id,u.speaker_identity_id,rr.speaker,rr.listener_state,rr.listener,listener.id AS listener_identity_id,
                    COUNT(*) OVER () AS candidates
                FROM public.core_dialogue_route rr
                JOIN public.core_dialogue_utterance u ON u.session_id=rr.session_id AND u.request_id=rr.request_id
                    AND u.line_id=rr.line_id AND u.generation=rr.generation AND u.context_sequence=rr.context_sequence
                JOIN public.core_request_execution execution ON execution.session_id=u.session_id
                    AND execution.request_id=u.request_id AND execution.generation=u.generation AND execution.turn_id=u.turn_id
                JOIN public.core_protocol_event ingress ON ingress.session_id=execution.session_id
                    AND ingress.request_id=execution.request_id AND ingress.generation=execution.generation
                    AND ingress.turn_id=execution.turn_id AND ingress.event_type=execution.event_type
                    AND ingress.event_sha256=execution.request_sha256
                JOIN public.core_protocol_event receipt ON receipt.session_id=u.session_id AND receipt.request_id=u.receipt_request_id
                    AND receipt.generation=u.generation AND receipt.turn_id=u.turn_id
                    AND receipt.canonical_event->>'context_sequence'=u.context_sequence::text
                    AND receipt.event_type='speech_receipt'
                    AND receipt.canonical_event#>>'{payload,dialogue_request_id}'=u.request_id
                    AND receipt.canonical_event#>>'{payload,line_id}'=u.line_id
                    AND upper(receipt.canonical_event#>>'{payload,character,form_id}')=upper(rr.speaker->>'form_id')
                    AND lower(receipt.canonical_event#>>'{payload,character,origin_plugin}')=lower(rr.speaker->>'origin_plugin')
                    AND receipt.canonical_event#>>'{payload,character,playthrough_id}'=rr.speaker->>'playthrough_id'
                    AND ((u.state='spoken' AND receipt.canonical_event#>>'{payload,outcome}'='audio_completed')
                        OR (u.state='presented' AND receipt.canonical_event#>>'{payload,outcome}'='text_presented'))
                JOIN public.core_request_execution receipt_owner ON receipt_owner.session_id=receipt.session_id
                    AND receipt_owner.request_id=receipt.request_id AND receipt_owner.generation=receipt.generation
                    AND receipt_owner.turn_id=receipt.turn_id AND receipt_owner.event_type=receipt.event_type
                    AND receipt_owner.request_sha256=receipt.event_sha256
                JOIN public.core_actor_identity speaker ON speaker.id=u.speaker_identity_id AND speaker.game='fo4'
                    AND upper(speaker.full_form_id)=upper(rr.speaker->>'form_id')
                    AND lower(speaker.origin_plugin)=lower(rr.speaker->>'origin_plugin')
                    AND speaker.playthrough_id=rr.speaker->>'playthrough_id' AND speaker.playthrough_id=h.playthrough_id
                LEFT JOIN public.core_actor_identity listener ON rr.listener_state='addressed' AND listener.game='fo4'
                    AND upper(listener.full_form_id)=upper(rr.listener->>'form_id')
                    AND lower(listener.origin_plugin)=lower(rr.listener->>'origin_plugin')
                    AND listener.playthrough_id=rr.listener->>'playthrough_id' AND listener.playthrough_id=h.playthrough_id
                    AND (listener.id=origin.player_identity_id OR listener.id=origin.target_identity_id
                        OR origin.audience_identity_ids @> jsonb_build_array(listener.id))
                CROSS JOIN LATERAL (SELECT btrim((rr.speaker->>'display_name')||': '||u.text) AS text) expected
                WHERE original.type='chat' AND original.delivery_state IN ('spoken','presented')
                    AND rr.session_id=h.session_id AND rr.request_id=h.request_id AND rr.generation=h.generation
                    AND rr.context_sequence=h.context_sequence AND COALESCE(rr.utterance_id,u.line_id)=original.utterance_id
                    AND u.state=original.delivery_state AND u.receipt_at IS NOT NULL
                    AND encode(sha256(convert_to(u.text,'UTF8')),'hex')=u.text_sha256
                    AND (rr.speaker->>'form_id') ~ '^0x[0-9A-Fa-f]{8}$'
                    AND upper(substring(rr.speaker->>'form_id' FROM 3 FOR 2))<>'FF'
                    AND u.character_id='chr:'||left(encode(sha256(convert_to('fo4|'||speaker.playthrough_id||'|'
                        ||lower(btrim(speaker.origin_plugin))||'|'||CASE
                            WHEN upper(substring(rr.speaker->>'form_id' FROM 3 FOR 2))='FE'
                            THEN upper(right(rr.speaker->>'form_id',3)) ELSE upper(right(rr.speaker->>'form_id',6)) END,'UTF8')),'hex'),40)
                    AND speaker.id<>origin.player_identity_id
                    AND (speaker.id=origin.target_identity_id OR origin.audience_identity_ids @> jsonb_build_array(speaker.id))
                    AND ingress.canonical_event->>'context_sequence'=h.context_sequence::text
                    AND ingress.canonical_event->'capabilities' @> '[\"dialogue.turn_ownership\",\"dialogue.delivery_receipts\"]'::jsonb
                    AND ((ingress.event_type='input_text' AND ingress.canonical_event#>'{payload,intent}' IS NULL)
                        OR ingress.event_type IN ('input_audio','action_result')
                        OR (ingress.event_type='trigger' AND ingress.canonical_event#>>'{payload,kind}'='rechat'
                            AND ingress.canonical_event->'capabilities' ? 'dialogue.rechat.ownership'))
                    AND (btrim(original.data)=expected.text OR (rr.listener_state='addressed' AND listener.id IS NOT NULL
                        AND left(btrim(original.data),length(expected.text)+1)=expected.text||' '
                        AND lower(substring(btrim(original.data) FROM length(expected.text)+2)) IN (
                            '(talking to '||lower(rr.listener->>'display_name')||')',
                            '(whispering to '||lower(rr.listener->>'display_name')||')',
                            '(shouting to '||lower(rr.listener->>'display_name')||')',
                            '(speaking privately to '||lower(rr.listener->>'display_name')||')',
                            '(speaking loudly to '||lower(rr.listener->>'display_name')||')')))
            ) matched WHERE matched.candidates=1
        ) receipt_speech ON original.type='chat' AND original.delivery_state IN ('spoken','presented')
            AND original.utterance_id IS NOT NULL";
        $aliases=['h'=>$history,'origin'=>$scene,'original'=>$record,'receipt_speech'=>$alias];
        return preg_replace_callback('/\b(h|origin|original|receipt_speech)(?=\.|\s+ON\b)/',
            static fn(array $match): string => $aliases[$match[1]],$join);
    }

    /** The history rows CTE over native_history_scopes or the relationship graph scopes. */
    public static function historyRows(bool $relationshipGraph=false, bool $responseRoles=false, bool $materializeHistory=false, bool $relationshipSourceHistory=false, bool $readerFirstVisibility=false, bool $limitRelationshipSources=false, bool $memorySources=false): string
    {
        $scopes=$relationshipGraph ? 'relationship_graph_scopes' : 'native_history_scopes';
        if ($relationshipSourceHistory && !$relationshipGraph) throw new \InvalidArgumentException('Relationship source projection requires graph scopes');
        $history=$relationshipSourceHistory ? 'relationship_graph_source_history' : ($relationshipGraph ? 'relationship_graph_history' : 'native_history');
        // Duplicate the graph-source consumer's exact predicates before correlated visibility checks.
        // The unrestricted history projection remains available for frozen recent-event validation.
        $sourceFilter=$relationshipSourceHistory ? " AND h.event_payload->>'type' IN ('inputtext','inputtext_s','chat','backgroundchat','narration')
                AND h.event_payload->>'delivery_state' IN ('received','emitted','spoken','presented')" : '';
        $sourceColumns = $memorySources ? 's.batch_id,s.session_id,s.generation,' : '';
        $originPlayer = $memorySources ? ' AND origin.player_identity_id=s.reader_player_id' : '';
        if ($memorySources) $sourceFilter .= ' AND h.id=s.history_event_id';
        // Prompt formatting alone needs role provenance; ordinary recall/relationship readers keep their existing query.
        $roleColumns=$responseRoles ? ',response_owner.role AS response_role,response_owner.actor_identity_id AS response_actor_identity_id' : '';
        $roleJoin=$responseRoles ? "LEFT JOIN LATERAL (
                SELECT selected.role,selected.actor_identity_id
                FROM public.core_rechat_selection selected
                JOIN public.core_rechat_continuation continuation USING(session_id,request_id)
                JOIN public.core_rechat_chain chain ON chain.id=continuation.chain_id AND chain.session_id=continuation.session_id
                JOIN public.core_request_execution execution ON execution.session_id=selected.session_id AND execution.request_id=selected.request_id
                JOIN public.core_protocol_event ingress ON ingress.session_id=selected.session_id AND ingress.request_id=selected.request_id
                WHERE selected.session_id=h.session_id AND selected.request_id=h.request_id
                    AND selected.prepared_at IS NOT NULL AND selected.role IN ('npc','narrator') AND continuation.status='reserved'
                    AND chain.generation=h.generation AND chain.context_sequence=h.context_sequence
                    AND execution.state='complete' AND execution.generation=h.generation AND execution.turn_id=chain.turn_id
                    AND ingress.generation=execution.generation AND ingress.turn_id=execution.turn_id
                    AND ingress.event_type=execution.event_type AND ingress.event_sha256=execution.request_sha256
                    AND ingress.canonical_event->>'type'='trigger' AND ingress.canonical_event->'payload'->>'kind'='rechat'
                    AND ingress.canonical_event->'capabilities' @> jsonb_build_array('dialogue.turn_ownership','dialogue.rechat.ownership')
            ) response_owner ON TRUE" : '';
        $receiptJoin=self::receiptSpeechJoin();
        // Legacy dialogue adapters may stamp UTC seconds into gamets. Native game-age
        // readers use the immutable source/scene snapshot's game clock, never that fallback.
        // Match the context contract's positive, safe integer range. Zero is unavailable,
        // not a valid native context clock; unknown clocks cannot satisfy game-age filters.
        $nativeClock="CASE WHEN jsonb_typeof(origin.context_payload#>'{world,game_time_ticks}')='number'
            AND (origin.context_payload#>>'{world,game_time_ticks}') ~ '^[1-9][0-9]{0,15}$'
            THEN CASE WHEN (origin.context_payload#>>'{world,game_time_ticks}')::bigint<=9007199254740991
                THEN (origin.context_payload#>>'{world,game_time_ticks}')::bigint END END";
        $historyDefinition=$materializeHistory ? 'MATERIALIZED ' : '';
        $historyEvents=$relationshipSourceHistory ? $history.'_events' : 'public.core_history_event';
        // Avoid one indexed history lookup for every reader/saved-scope combination.
        $sourceIds=$limitRelationshipSources ? ' AND h.id IN (SELECT history_event_id FROM relationship_graph_dependency_sources)' : '';
        $sourceEvents=$relationshipSourceHistory ? ", $historyEvents AS MATERIALIZED (
            SELECT h.* FROM public.core_history_event h WHERE EXISTS (
                SELECT 1 FROM $scopes s WHERE h.session_id=s.session_id AND h.generation=s.generation
                    AND h.playthrough_id=s.playthrough_id AND h.id<=s.cutoff) {$sourceFilter}{$sourceIds}
        ) " : '';
        // The quest consumer only needs to know whether this reader owns an unambiguous
        // recorded token. Start with that reader, then reject a token matching another
        // insertion-time identity. This is the same distinct-identity rule as grouping
        // the full actors x people product, without building that product for every row.
        // The separator is a literal pipe. Empty fields cannot match a nonempty actor
        // name, so the literal split also preserves the regex split's empty-input case.
        // Keep the original projection available to ordinary history and equivalence tests.
        $visibility=$readerFirstVisibility ? "SELECT 1 FROM actors reader_actor
                    WHERE reader_actor.id=s.reader_identity_id AND EXISTS (
                        SELECT 1 FROM unnest(string_to_array(COALESCE(original.people,''),'|')) people(name)
                        WHERE lower(btrim(people.name)) IN (reader_actor.name,reader_actor.name||' (busy)',
                            reader_actor.name||' (hostile)',reader_actor.name||' (in combat)',reader_actor.name||' (restrained)')
                        AND NOT EXISTS (
                            SELECT 1 FROM actors other_actor WHERE other_actor.id<>s.reader_identity_id
                            AND lower(btrim(people.name)) IN (other_actor.name,other_actor.name||' (busy)',
                                other_actor.name||' (hostile)',other_actor.name||' (in combat)',other_actor.name||' (restrained)')
                        )
                    )" : "SELECT 1 FROM actors CROSS JOIN LATERAL
                        regexp_split_to_table(COALESCE(original.people,''),'[|]') people(name)
                    WHERE lower(btrim(people.name)) IN (actors.name,actors.name||' (busy)',
                        actors.name||' (hostile)',actors.name||' (in combat)',actors.name||' (restrained)')
                    GROUP BY lower(btrim(people.name))
                    HAVING COUNT(DISTINCT id)=1 AND MIN(id)=s.reader_identity_id";
        $historyVisibility=($relationshipSourceHistory||$readerFirstVisibility) ? 'ownership.visible'
            : "CASE WHEN h.event_payload ? 'synth_wait_consequence' THEN ".self::waitConsequenceVisibility()." WHEN ".self::unscopedWaitHistory()." THEN false ELSE ownership.visible END";
        return $sourceEvents.", $history AS {$historyDefinition}(
            SELECT {$sourceColumns}original.type,original.data,original.sess,{$nativeClock} AS gamets,
                original.localts,original.ts,original.rowid,original.people,original.location,original.party,
                original.utterance_id,original.delivery_state,
                h.id AS history_event_id,s.reader_identity_id,s.reader_player_id,ownership.speaker_identity_id,
                receipt_speech.proof AS receipt_speech,
                origin.context_payload->'world'->>'location' AS source_location,witness.basis AS witness_basis,
                CASE WHEN original.type='backgroundchat' AND witness.basis='first_observed' THEN
                    COALESCE(h.event_payload#>>'{synth_witness_observation,input,topic_kind}','misc')
                END AS topic_kind {$roleColumns}
            FROM $scopes s JOIN $historyEvents h
                ON h.session_id=s.session_id AND h.generation=s.generation AND h.playthrough_id=s.playthrough_id
                AND h.id<=s.cutoff {$sourceFilter}
            JOIN public.core_runtime_context origin ON origin.session_id=h.session_id
                AND origin.generation=h.generation AND origin.snapshot_sequence=COALESCE(h.scene_context_sequence,h.context_sequence)
                AND origin.playthrough_id=h.playthrough_id{$originPlayer}
            CROSS JOIN LATERAL jsonb_to_record(h.event_payload) AS original(
                type text,data text,sess text,gamets bigint,localts bigint,ts bigint,rowid bigint,
                people text,location text,party text,utterance_id text,delivery_state text)
            {$roleJoin}
            {$receiptJoin}
            -- A first-observed witness row is visible only through its canonical insertion-time binding:
            -- the speaker or a granted witness, never the player perspective, a later audience or a name.
            CROSS JOIN LATERAL (
                SELECT binding.basis,binding.speaker,binding.basis='first_observed' AND binding.speaker IS NOT NULL
                    AND s.reader_identity_id IS DISTINCT FROM s.reader_player_id
                    AND (s.reader_identity_id=binding.speaker
                        OR (jsonb_typeof(h.event_payload#>'{synth_witness_observation,witness_identity_ids}')='array'
                            AND h.event_payload#>'{synth_witness_observation,witness_identity_ids}' @> jsonb_build_array(s.reader_identity_id))) AS visible
                FROM (SELECT h.event_payload#>>'{synth_witness_observation,basis}' AS basis,
                    CASE WHEN (h.event_payload#>>'{synth_witness_observation,speaker_identity_id}') ~ '^[1-9][0-9]{0,15}$'
                        THEN (h.event_payload#>>'{synth_witness_observation,speaker_identity_id}')::bigint END AS speaker) binding
            ) witness
            CROSS JOIN LATERAL (
                WITH actors AS (
                    SELECT id,lower(btrim(replace(name,'|',' '))) AS name FROM (
                        SELECT origin.player_identity_id AS id,origin.context_payload->'player'->>'display_name' AS name
                        UNION ALL
                        SELECT origin.target_identity_id,origin.context_payload->'target'->>'display_name'
                        UNION ALL
                        SELECT (origin.audience_identity_ids->>(a.ordinality::int-1))::bigint,a.actor->>'display_name'
                        FROM jsonb_array_elements(COALESCE(origin.context_payload->'audience','[]'::jsonb))
                            WITH ORDINALITY a(actor,ordinality)
                    ) candidates WHERE id IS NOT NULL AND btrim(name)<>''
                        -- Missing scopes preserve old rows; a present empty or malformed scope grants no identity.
                        AND (NOT (h.event_payload ? 'synth_dialogue_hearer_ids')
                            OR (jsonb_typeof(h.event_payload->'synth_dialogue_hearer_ids')='array'
                                AND h.event_payload->'synth_dialogue_hearer_ids' @> jsonb_build_array(id)))
                )
                SELECT CASE WHEN h.event_payload ? 'synth_witness_observation' THEN witness.speaker
                    WHEN receipt_speech.proof IS NOT NULL THEN (receipt_speech.proof->>'speaker_identity_id')::bigint ELSE (
                    SELECT MIN(id) FROM actors
                    WHERE left(lower(original.data),length(name)+1)=name||':'
                    HAVING COUNT(DISTINCT id)=1
                ) END AS speaker_identity_id,
                CASE WHEN h.event_payload ? 'synth_witness_observation' THEN COALESCE(witness.visible,false)
                    WHEN receipt_speech.proof IS NOT NULL THEN EXISTS (
                        SELECT 1 FROM actors WHERE id=s.reader_identity_id
                            AND (id=(receipt_speech.proof->>'speaker_identity_id')::bigint
                                OR h.event_payload ? 'synth_dialogue_hearer_ids')
                    ) OR EXISTS ({$visibility}) ELSE EXISTS (
                    {$visibility}
                ) END AS visible
            ) ownership WHERE {$historyVisibility}
        ) ";
    }

    // Only the validated terminal source can grant this special actor-scoped history row; labels grant nothing.
    private static function waitConsequenceVisibility(): string
    {
        return "EXISTS(SELECT 1 FROM public.core_action_intent wi
            JOIN public.core_action_result wt ON wt.action_id=wi.action_id AND wt.idempotency_key=wi.idempotency_key
            JOIN public.core_protocol_event wr ON wr.session_id=h.session_id AND wr.request_id=h.request_id AND wr.generation=h.generation AND wr.turn_id=wi.turn_id
            JOIN public.core_request_execution we ON we.session_id=wr.session_id AND we.request_id=wr.request_id AND we.request_sha256=wr.event_sha256
            JOIN public.core_protocol_event wo ON wo.session_id=wi.session_id AND wo.request_id=wi.request_id AND wo.generation=wi.generation AND wo.turn_id=wi.turn_id
            JOIN public.core_request_execution weo ON weo.session_id=wo.session_id AND weo.request_id=wo.request_id AND weo.request_sha256=wo.event_sha256
            JOIN public.core_runtime_context wc ON wc.session_id=h.session_id AND wc.generation=h.generation AND wc.snapshot_sequence=h.context_sequence AND wc.target_identity_id=wi.actor_identity_id
            JOIN public.core_actor_identity wa ON wa.id=wi.actor_identity_id AND wa.playthrough_id=h.playthrough_id
            WHERE h.event_payload->>'type'='infoaction' AND wi.state='complete' AND wi.session_id=h.session_id AND wi.generation=h.generation
                AND wi.actor_identity_id::text=h.event_payload#>>'{synth_wait_consequence,actor_identity_id}'
                AND (wi.actor_identity_id=s.reader_identity_id OR s.reader_identity_id=s.reader_player_id)
                AND h.event_payload#>>'{synth_wait_consequence,schema}'='synth.wait.consequence.v1'
                AND h.event_payload#>'{synth_wait_consequence,result}'=wt.result AND wt.result=wr.canonical_event#>'{payload,result}'
                AND h.event_payload->>'data'=h.event_payload#>>'{synth_wait_consequence,message}'
                AND wr.event_type='action_result' AND wr.canonical_event->>'protocol_version'='2' AND wr.canonical_event->>'runtime_variant' IN ('flat','vr')
                AND wr.canonical_event->>'context_sequence'=wo.canonical_event->>'context_sequence'
                AND wo.event_type IN ('input_text','input_audio') AND wo.canonical_event->>'protocol_version'='2' AND wo.canonical_event->>'runtime_variant'=wr.canonical_event->>'runtime_variant'
                AND h.event_payload#>>'{synth_wait_consequence,origin_sha256}'=wo.event_sha256
                AND ((wi.action_name IN ('WaitHere','wait_here') AND wi.capability='action.wait_here' AND h.event_payload#>>'{synth_wait_consequence,action}'='wait_here')
                    OR (wi.action_name IN ('ReleaseWait','release_wait') AND wi.capability='action.release_wait' AND h.event_payload#>>'{synth_wait_consequence,action}'='release_wait'))
                AND ((h.event_payload#>'{synth_wait_consequence,verified}')='false'::jsonb OR
                    ((h.event_payload#>'{synth_wait_consequence,verified}')='true'::jsonb AND wt.status='succeeded'
                        AND ((wr.canonical_event->>'runtime_variant'='flat' AND wr.canonical_event->'capabilities' @> '[\"action.wait_verified\"]'::jsonb AND wo.canonical_event->'capabilities' @> '[\"action.wait_verified\"]'::jsonb)
                        OR (wr.canonical_event->>'runtime_variant'='vr' AND wr.canonical_event->'capabilities' @> '[\"action.vr_wait_verified.v1\"]'::jsonb AND wo.canonical_event->'capabilities' @> '[\"action.vr_wait_verified.v1\"]'::jsonb))
                        AND CASE WHEN octet_length(wt.result->>'detail')<=1024 AND synth_meta.json_object_has_unique_keys(wt.result->>'detail') THEN (wt.result->>'detail')::jsonb END=h.event_payload#>'{synth_wait_consequence,proof}'
                        AND h.event_payload#>>'{synth_wait_consequence,proof,schema}'='synth.action.wait.result.v1'
                        AND h.event_payload#>>'{synth_wait_consequence,proof,action_id}'=wi.action_id
                        AND h.event_payload#>>'{synth_wait_consequence,proof,action}'=h.event_payload#>>'{synth_wait_consequence,action}'
                        AND upper(h.event_payload#>>'{synth_wait_consequence,proof,actor,form_id}')=upper(wa.full_form_id)
                        AND lower(h.event_payload#>>'{synth_wait_consequence,proof,actor,origin_plugin}')=lower(wa.origin_plugin)
                        AND h.event_payload#>>'{synth_wait_consequence,proof,actor,playthrough_id}'=wa.playthrough_id
                        AND h.event_payload#>'{synth_wait_consequence,proof,owned_hold}'=to_jsonb((h.event_payload#>>'{synth_wait_consequence,action}')='wait_here')
                        AND jsonb_typeof(h.event_payload#>'{synth_wait_consequence,proof,restrained}')='boolean'
                        AND jsonb_typeof(h.event_payload#>'{synth_wait_consequence,proof,stationary}')='boolean'
                        AND ((h.event_payload#>>'{synth_wait_consequence,action}'='wait_here'
                            AND (h.event_payload#>>'{synth_wait_consequence,proof,owned_package}') ~* '^0x[0-9a-f]{2}0009[0-9a-f]{2}$'
                            AND upper(substr(h.event_payload#>>'{synth_wait_consequence,proof,owned_package}',3,2))<>'FF'
                            AND h.event_payload#>'{synth_wait_consequence,proof,stationary}'='true'::jsonb)
                            OR (h.event_payload#>>'{synth_wait_consequence,action}'='release_wait'
                                AND lower(h.event_payload#>>'{synth_wait_consequence,proof,owned_package}')='0x00000000'))
                        AND h.event_payload#>'{synth_wait_consequence,proof,lease_ms}'='90000'::jsonb
                        AND h.event_payload#>>'{synth_wait_consequence,proof,reload_policy}'='release_owned_hold')))";
    }

    // Legacy display-name tool logs must not duplicate or supersede the owned consequence.
    private static function unscopedWaitHistory(): string
    {
        return "(CASE WHEN original.type IN ('funcret','infoaction') THEN EXISTS(SELECT 1 FROM public.core_protocol_event raw_receipt
            JOIN public.core_action_intent raw_intent ON raw_intent.action_id=raw_receipt.canonical_event#>>'{payload,result,action_id}'
                AND raw_intent.session_id=raw_receipt.session_id AND raw_intent.generation=raw_receipt.generation
            WHERE raw_receipt.session_id=h.session_id AND raw_receipt.request_id=h.request_id AND raw_receipt.generation=h.generation
                AND raw_receipt.event_type='action_result' AND raw_receipt.canonical_event->>'protocol_version'='2'
                AND raw_intent.capability IN ('action.wait_here','action.release_wait')) ELSE false END)";
    }
}

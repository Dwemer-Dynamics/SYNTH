<?php

require_once __DIR__.'/relationship_runtime.php';
require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/request.php';
require_once __DIR__.'/synth_relationship_responder.php';

// Relationship directives are metadata, never partial words for subtitles or speech synthesis.
function synth_relationship_strip_commands(string $text): string
{
    return preg_replace('/#(?:REL|TYPE):(?:#PLAYER_NAME#|[^#])*(?:#|$)/i', '', $text);
}

// Sentence boundaries inside a directive must not expose its continuation as speech.
function synth_relationship_has_open_command(string $text): bool
{
    return preg_match('/#(?:REL|TYPE):(?:#PLAYER_NAME#|[^#])*$/i', $text) === 1;
}

// Bind in-process evidence to one claimed native request and its immutable context.
function synth_relationship_response_owner(): ?array
{
    $event=\Synth\Bootstrap::requestEvent()['json'] ?? null;
    if (empty(\Synth\Bootstrap::claimedRequest()) || !is_array($event)
        || ($event['protocol_version'] ?? 1)!==2 || intval($event['context_sequence'] ?? 0)<1) return null;
    return array_intersect_key($event,array_flip(['session_id','request_id','turn_id','generation','context_sequence','runtime_variant']));
}

// Every provider attempt starts afresh, so a failed prefix cannot contaminate its successful fallback.
function synth_relationship_begin_response(): void
{
    \Synth\Bootstrap::forget('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE');
    $owner=synth_relationship_response_owner();
    if ($owner===null || !synthRelationshipSettingEnabled()) return;
    \Synth\Bootstrap::set('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE', ['owner'=>$owner,'attempt'=>bin2hex(random_bytes(16)),
        'entries'=>[],'bytes'=>0,'invalid'=>false,'accepted'=>false,
        'evaluation_mode'=>synthRelationshipUsesDedicatedConnector() ? 'dedicated' : 'inline']);
}

// Copy processed model speech before presentation cleanup, with a bounded all-or-nothing capture.
function synth_relationship_capture_line(string $speaker, string $text): ?string
{
    $capture=&\Synth\Bootstrap::ref('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE');
    if (!is_array($capture) || $capture['invalid'] || $capture['accepted']) return null;
    if ($capture['owner']!==synth_relationship_response_owner()) { \Synth\Bootstrap::forget('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE'); return null; }
    $text=trim($text); $speaker=trim($speaker);
    if ($text==='') return null;
    if ($speaker==='' || strlen($speaker)>256 || !mb_check_encoding($speaker.$text,'UTF-8')
        || count($capture['entries'])>=256 || $capture['bytes']+strlen($text)>65536) {
        $capture['invalid']=true; $capture['entries']=[]; return null;
    }
    $capture['entries'][]=['speaker'=>$speaker,'text'=>$text];
    $capture['bytes']+=strlen($text);
    return $capture['attempt'].':'.(count($capture['entries'])-1);
}

// Attach only the final buffered speech route to its own line/attempt, never the next line or fallback.
function synth_relationship_capture_route(?string $lineToken, string $listener, string $utteranceId): void
{
    $capture=&\Synth\Bootstrap::ref('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE');
    if ($lineToken===null || !is_array($capture) || $capture['invalid'] || $capture['accepted']
        || $capture['owner']!==synth_relationship_response_owner()
        || !preg_match('/^([a-f0-9]{32}):([0-9]{1,3})$/D',$lineToken,$parts)
        || $parts[1]!==$capture['attempt'] || !isset($capture['entries'][intval($parts[2])])) return;
    $entry=&$capture['entries'][intval($parts[2])];
    $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['payload']['kind'] ?? '')==='bored' && in_array('dialogue.ambient_npc',$event['capabilities'] ?? [],true)) {
        require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_ambient_npc.php';
        $ambient=synth_ambient_npc_projection($event);
        if ($ambient!==null) $listener=$ambient['listener']['display_name'];
    }
    $route=['listener'=>trim($listener),'utterance_id'=>$utteranceId];
    if ($route['listener']==='' || strlen($listener)>256 || !mb_check_encoding($listener,'UTF-8')
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$utteranceId)
        || (array_key_exists('route',$entry) && $entry['route']!==$route)) {
        // Optional routing failure preserves speech evidence but cannot grant listener authority.
        $entry['route']=null; return;
    }
    $entry['route']=$route;
}

// Addressing is not hearing: only a unique canonical actor in this response's snapshot is an addressee.
function synth_relationship_resolve_route(array $speaker, ?array $route, array $context): array
{
    $unknown=['availability'=>'unavailable','listener'=>null,'utterance_id'=>null];
    if ($route===null || !isset($speaker['form_id'],$speaker['origin_plugin'],$speaker['playthrough_id'])) return $unknown;
    $label=strtolower(trim($route['listener'])); $matches=[];
    if (in_array($label,['the narrator','__player_text_only','__player_tts'],true)) return $unknown;
    $actors=in_array($label,['player','sole survivor','the sole survivor'],true) ? [$context['player']]
        : array_merge([$context['player'],$context['target'] ?? null],$context['audience'] ?? []);
    foreach ($actors as $actor) {
        if (!is_array($actor) || ($actor['playthrough_id'] ?? null)!==$speaker['playthrough_id']) continue;
        if (!in_array($label,['player','sole survivor','the sole survivor'],true)
            && strcasecmp(trim($actor['display_name'] ?? ''),$label)!==0) continue;
        $key=strtolower($actor['form_id'].'|'.$actor['origin_plugin'].'|'.$actor['playthrough_id']);
        $matches[$key]=$actor;
    }
    $speakerKey=strtolower($speaker['form_id'].'|'.$speaker['origin_plugin'].'|'.$speaker['playthrough_id']);
    if (count($matches)!==1 || isset($matches[$speakerKey])) return $unknown;
    return ['availability'=>'addressed','listener'=>reset($matches),'utterance_id'=>$route['utterance_id']];
}

// A provider return alone is not delivery proof; final protocol completion is required before storage.
function synth_relationship_finish_response(bool $accepted): void
{
    $capture=&\Synth\Bootstrap::ref('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE');
    if (!is_array($capture)) return;
    $capture['accepted']=$accepted && !$capture['invalid'] && $capture['entries']!==[]
        && $capture['owner']===synth_relationship_response_owner();
    if (!$capture['accepted']) $capture['entries']=[];
}

// Optional post-completion evidence: failures never change an already completed dialogue response.
function synth_relationship_store_response($db, array $event, string $body): void
{
    $capture=\Synth\Bootstrap::config('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE') ?? null;
    if (empty($capture['accepted']) || $capture['owner']!==synth_relationship_response_owner()
        || !synthRelationshipSettingEnabled() || strlen($body)>2*1024*1024) return;
    try {
        // Optional metadata must neither abort nor commit a caller-owned transaction.
        if (!$db->isTransactionIdle()) return;
        $db->withNativeRequestLock(static function($connection,array $owner) use($db,$capture,$event,$body) {
            if (array_intersect_key($owner,$capture['owner'])!==$capture['owner'] || $owner!==$event) return;
            $context=\Synth\Core\DbManager\Dao\RequestExecutionDao::current($db)->completedResponseContext($owner['session_id'],$owner['request_id'],
                $owner['context_sequence'],bin2hex($body),$owner['turn_id'],$owner['generation'],$owner['runtime_variant']);
            if (!$context) return;
            $request=synth_protocol_decode_json($context['canonical_event']);
            $requestJson=synth_protocol_canonical_json($event);
            if (!is_array($request) || synth_protocol_canonical_json($request)!==$requestJson
                || !hash_equals($context['event_sha256'],hash('sha256',$requestJson))) return;
            // Text and STT use the actual processed input insertion, which legitimately has no delivery state.
            $inputs=[];
            if (in_array($event['type'],['input_text','input_audio'],true)) {
                $rows=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->processedInputs($owner['session_id'],$owner['generation'],
                    $owner['request_id'],$owner['context_sequence'],$context['playthrough_id']);
                if (count($rows)!==1) return;
                $input=json_decode($rows[0]['event_payload'],true,flags:JSON_THROW_ON_ERROR);
                if (!in_array($input['delivery_state'] ?? null,[null,'received'],true)) return;
                $inputs[]=['id'=>intval($rows[0]['id']),'event'=>$input];
            }
            $entries=[]; $speakers=[];
            $snapshot=synth_protocol_current_context($db,$event);
            if (!$snapshot) return;
            $responder=synth_relationship_responder($db,$event,$snapshot);
            if (!$responder) return;
            foreach ($capture['entries'] as $entry) {
                $name=$entry['speaker'];
                if (!array_key_exists($name,$speakers)) $speakers[$name]=synth_protocol_resolve_speaker_identity($db,$name);
                if ($speakers[$name]===null
                    || strcasecmp($speakers[$name]['form_id'] ?? '',$responder['identity']['form_id'])!==0
                    || strcasecmp($speakers[$name]['origin_plugin'] ?? '',$responder['identity']['origin_plugin'])!==0
                    || ($speakers[$name]['playthrough_id'] ?? null)!==$responder['identity']['playthrough_id']) return;
                $routing=synth_relationship_resolve_route($speakers[$name],$entry['route'] ?? null,$snapshot['payload']);
                if (($event['payload']['kind'] ?? '')==='bored' && in_array('dialogue.ambient_npc',$event['capabilities'] ?? [],true)) {
                    require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_ambient_npc.php';
                    $routing=synth_ambient_npc_frozen_route($connection,$event,$speakers[$name],$entry['route'] ?? null,$body);
                }
                $entries[]=['speaker'=>$speakers[$name],'text'=>$entry['text'],'routing'=>$routing];
            }
            $responsePayload=['schema'=>'synth.relationship.response.v3','request'=>$request,
                'request_sha256'=>$context['event_sha256'],'input_events'=>$inputs,'entries'=>$entries,'evaluation_mode'=>$capture['evaluation_mode']];
            // Keep the full immutable candidate, including stripped directives. Its exact stored wire freezes the
            // delivery dependencies; a missing enrollment can never turn a marked line into legacy evidence later.
            if (in_array('dialogue.delivery_receipts',$event['capabilities'] ?? [],true)) {
                require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_routes.php';
                $lines=synth_rechat_completed_lines($body,$event);
                if ($lines===null) return;
                $delivery=[];
                foreach ($lines as $line) if (($line['line']['payload']['receipt_required'] ?? null)===true)
                    $delivery[]=$line['line']['line_id'];
                if (count($delivery)>256) return;
                if ($delivery!==[]) $responsePayload['delivery_lines']=$delivery;
            }
            // Only the verified receipt is needed here. Appraisal preparation belongs to the worker.
            if ($capture['evaluation_mode']==='dedicated' && ($event['type'] ?? '')==='action_result'
                && ($event['payload']['result']['schema'] ?? '')==='synth.action.transfer-result.v2'
                && ($gift=synth_player_gift_for_event($db,$event))!==null
                && ((isset($responsePayload['delivery_lines'])
                        && synth_player_item_same_actor($gift['recipient'] ?? [],$responder['identity'])
                        && synth_player_item_same_actor($gift['donor'] ?? [],$snapshot['player']))
                    || (!isset($responsePayload['delivery_lines'])
                        && array_filter($entries,static fn(array $entry): bool => ($entry['routing']['availability'] ?? '')==='addressed'
                            && synth_player_item_same_actor($entry['routing']['listener'] ?? [],$snapshot['player']))))) {
                $responsePayload['verified_gift_action_id']=$gift['action_id'];
                if (isset($responsePayload['delivery_lines'])) $responsePayload['verified_gift']=$gift;
            }
            $payload=json_encode($responsePayload,JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen($payload)>131072) return;
            $hash=hash('sha256',$body);
            if (\Synth\Core\DbManager\Dao\RelationshipResponseInputDao::current($db)->existsForRequest($owner['session_id'],$owner['request_id'])) return;
            $responseId=\Synth\Core\DbManager\Dao\RelationshipResponseInputDao::current($db)->publish($context['playthrough_id'],$context['gamets'],time(),
                $owner['session_id'],$owner['generation'],$owner['context_sequence'],$owner['request_id'],$responder['actor_identity_id'],$hash,$payload);
            foreach ($inputs as $input) {
                \Synth\Core\DbManager\Dao\RelationshipResponseSourceDao::current($db)->add($responseId,$input['id']);
            }
        },2000);
    } catch (SYNTHProtocolCancelled $error) {
        // Supersession after response completion does not authorize a late relationship capture.
    } catch (Throwable $error) {
        Logger::warn('[REL] Native response evidence unavailable');
    }
}

// Response emitters call this only after durable completion; optional bounded SQL never changes an emitted reply.
function synth_relationship_complete_inline_response($db): void
{
    $capture=\Synth\Bootstrap::config('SYNTH_RELATIONSHIP_RESPONSE_CAPTURE') ?? null;
    if (empty($capture['accepted']) || ($capture['evaluation_mode'] ?? null)!=='inline'
        || $capture['owner']!==synth_relationship_response_owner() || !synthRelationshipSettingEnabled()
        || synthRelationshipUsesDedicatedConnector()) return;
    try {
        if (!$db->isTransactionIdle()) return;
        require_once __DIR__.'/synth_relationship.php';
        synth_relationship_apply_inline_response($db);
    } catch (SYNTHProtocolCancelled $error) {
        // Supersession cancels optional work without replacing the already emitted dialogue response.
    } catch (Throwable $error) {
        Logger::warn('[REL] Native inline relationship update unavailable');
    }
}

// The current-turn exception is for proposal admission only; saved readers retain their insertion cutoff.
// Normal cancellation clears delivery replay bytes, not an already accepted historical speech receipt.
// Retain completed player inputs and published gift appraisals within the saved cutoff.
// Internal SQL expressions: current admission may see this owner's newly heard rows; saved readers never cross cutoff.
function synth_relationship_delivery_sql(string $history, string $payload, string $cutoff, string $reader, string $current='FALSE'): string
{
    $proof=synth_protocol_receipt_speech_join('heard','heard_scene','heard_event','heard_proof');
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

function synth_relationship_response_evidence_cte($db, array $event, bool $admitCurrentResponse=false, bool $relationshipGraph=false): string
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
            ".synth_relationship_delivery_sql('h','i.response_payload','scope.cutoff','i.actor_identity_id',$current)." AS delivery_eligible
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
            AND ".synth_relationship_responder_sql('p.canonical_event','i.actor_identity_id',synth_relationship_responder_context_sql('p.canonical_event'))."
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

// A verified transfer can be appraised without its thank-you speech. Never backfill this frozen projection later.
function synth_relationship_gift_response(array $candidate): array
{
    unset($candidate['delivery_lines']);
    $candidate['entries']=[];
    return $candidate;
}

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
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::delivery($history,$payload,$cutoff,$reader,$current);
}

function synth_relationship_response_evidence_cte($db, array $event, bool $admitCurrentResponse=false, bool $relationshipGraph=false): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::responseEvidence($db,$event,$admitCurrentResponse,$relationshipGraph);
}

// A verified transfer can be appraised without its thank-you speech. Never backfill this frozen projection later.
function synth_relationship_gift_response(array $candidate): array
{
    unset($candidate['delivery_lines']);
    $candidate['entries']=[];
    return $candidate;
}

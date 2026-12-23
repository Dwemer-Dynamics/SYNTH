<?php

function synth_wait_runtime_supported(array $event): bool
{
    return \Synth\Managers\ActionsManager\CompanionOrders::supportsWaitRuntime($event);
}

// Waiting changes the addressed NPC, or with WAIT_GROUP_COMMANDS the addressed NPC's eligible teammates on an explicit
// group command ("Both of you, wait here"). It is never an autonomous or narrator action.
function synth_wait_action_supported(array $event, string $code): bool
{
    $name=match ($code) {'WaitHere'=>'wait_here','ReleaseWait'=>'release_wait',default=>null};
    return $name!==null && ($event['protocol_version'] ?? 1)===2
        && synth_wait_runtime_supported($event)
        && in_array($event['type'] ?? '',['input_text','input_audio'],true)
        && in_array($event['payload']['control']['mode'] ?? 'STANDARD',['STANDARD','WHISPER','CLOSE','SHOUT'],true)
        && count(array_diff(['dialogue.turn_ownership','action.'.$name],$event['capabilities'] ?? []))===0;
}

function synth_wait_action_is_intent(array $action): bool
{
    return in_array($action['name'] ?? '',['wait_here','release_wait'],true)
        || in_array($action['server_code'] ?? '',['WaitHere','ReleaseWait'],true)
        || in_array($action['capability'] ?? '',['action.wait_here','action.release_wait'],true);
}

function synth_wait_action_legacy_empty(array $line): bool
{
    $metadata=$line['metadata'] ?? [];
    if (!is_array($metadata)) return false;
    if (array_diff(array_keys($metadata),['request_id','request_type','command','command_name','command_args','args',
        'target','item','amount','location','message','instruction','speed'])!==[]) return false;
    foreach ([$line,$metadata] as $part) {
        foreach (['target','item','amount','location','message','instruction','speed'] as $key)
            if (array_key_exists($key,$part) && $part[$key]!=='') return false;
        if (array_key_exists('arguments',$part)) return false;
        foreach (['command_args','args'] as $key) {
            if (!array_key_exists($key,$part)) continue;
            if (!is_array($part[$key])) return false;
            $values=$key==='args' ? array_diff_key($part[$key],['request_type'=>true]) : $part[$key];
            if (array_filter($values,static fn($v)=>$v!=='')!==[]) return false;
        }
    }
    return true;
}

function synth_wait_action_parameters_empty($parameter): bool
{
    return $parameter==='' || $parameter===[] || ($parameter instanceof stdClass && get_object_vars($parameter)===[]);
}

function synth_wait_action_validate($db, array $event, array $action): void
{
    $code=match ($action['name'] ?? '') {'wait_here'=>'WaitHere','release_wait'=>'ReleaseWait',default=>''};
    if (!synth_wait_action_supported($event,$code)
        || ($action['capability'] ?? '')!=='action.'.$action['name']
        || (isset($action['server_code']) && $action['server_code']!==$code)
        || array_key_exists('target',$action)
        || !($action['arguments'] ?? null) instanceof stdClass || get_object_vars($action['arguments'])!==[]
        || !is_array($action['actor'] ?? null)) throw new DomainException('invalid_wait_intent');
    if(function_exists('synth_jev_action_owner')
        && (\Synth\Bootstrap::config('SYNTH_JEV_WAIT_HANDOFF')??null)===synth_jev_action_owner($event)
        && !synth_wait_jev_capture_fresh($db,$event))throw new DomainException('wait_handoff_capture_stale');
    $context=synth_protocol_current_context($db,$event);
    $actor=$context ? synth_protocol_response_actor_identity($db,$event,$context) : null;
    if (!is_array($actor) || strcasecmp($actor['form_id'] ?? '','0x00000014')===0) throw new DomainException('wait_actor_not_owned');
    if ($event['runtime_variant']==='vr' && (!is_string($action['reply_line_id']??null)
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$action['reply_line_id'])
        || synth_protocol_canonical_json($action['actor'])!==synth_protocol_canonical_json($actor)))
        throw new DomainException('wait_actor_not_owned');
    if (synth_protocol_canonical_json($action['actor'])===synth_protocol_canonical_json($actor)) return;
    // Another teammate only as a member of this request's group order.
    $plan=synth_wait_group_active_plan($event);
    $members=array_map('synth_protocol_canonical_json',$plan['members']??[]);
    if ($plan===null || $plan['code']!==$code || !in_array(synth_protocol_canonical_json($action['actor']),$members,true))
        throw new DomainException('wait_actor_not_owned');
}

// Existing databases predate ReleaseWait. Add only its missing runtime definition; explicit rows always win.
function synth_wait_action_missing_release_fallback(array $rows, array $definition): void
{
    if (array_key_exists('ReleaseWait',$rows)) return;
    $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (!synth_wait_action_supported($event,'ReleaseWait')) return;
    \Synth\Bootstrap::append('ENABLED_FUNCTIONS', 'ReleaseWait');
    \Synth\Bootstrap::append('FUNCTIONS', $definition);
    \Synth\Bootstrap::setAt('BASE_FUNCTIONS', 'ReleaseWait', $definition);
}


function synth_wait_actor_key($actor): ?string
{
    if (!is_array($actor) || array_diff(array_keys($actor),['form_id','origin_plugin','playthrough_id','display_name'])
        || !is_string($actor['form_id']??null) || preg_match('/^0x[0-9a-f]{8}$/Di',$actor['form_id'])!==1
        || in_array(strtoupper($actor['form_id']),['0X00000000','0XFFFFFFFF','0X00000014'],true)
        || !is_string($actor['origin_plugin']??null) || strlen($actor['origin_plugin'])>255
        || preg_match('#^[^/\\\\\x00-\x1f]+\.(esm|esp|esl)$#Di',$actor['origin_plugin'])!==1
        || !is_string($actor['playthrough_id']??null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$actor['playthrough_id'])!==1)
        return null;
    if (isset($actor['display_name']) && (!is_string($actor['display_name']) || trim($actor['display_name'])==='' || strlen($actor['display_name'])>255
        || str_contains($actor['display_name'],"\0") || preg_match('//u',$actor['display_name'])!==1))return null;
    return strtoupper($actor['form_id']).'|'.strtolower($actor['origin_plugin']).'|'.$actor['playthrough_id'];
}

function synth_wait_owned_package_valid($package,bool $held): bool
{
    if(!is_string($package)||preg_match('/^0x[0-9a-f]{8}$/Di',$package)!==1)return false;
    $form=(int)hexdec(substr($package,2));$local=$form&0xFFFFFF;
    return $held ? ($form>>24)!==0xFF && $local>=0x900 && $local<=0x9FF : $form===0;
}

// A terminal status alone is not a physical observation. Labels never confer actor ownership.
function synth_wait_result_observation(array $event,string $name,array $actor): ?array
{
    if(!in_array($name,['wait_here','release_wait'],true))throw new DomainException('invalid_wait_observation');
    $result=$event['payload']['result']??[];
    if (($result['status']??'')!=='succeeded')return null;
    if (!in_array(($event['runtime_variant']??'')==='vr'?'action.vr_wait_verified.v1':'action.wait_verified',$event['capabilities']??[],true))return null;
    $detail=$result['detail']??null;
    try {$proof=is_string($detail)&&strlen($detail)<=1024&&!str_contains($detail,"\0")
        ? json_decode($detail,true,8,JSON_THROW_ON_ERROR):null;}catch(JsonException){$proof=null;}
    if (!is_array($proof)||array_is_list($proof)||array_diff(array_keys($proof),['schema','action_id','action','actor','owned_hold','restrained','lease_ms','reload_policy','owned_package','stationary'])
        || (($event['runtime_variant']??'')==='vr' && $name==='wait_here'
            && (!is_string($proof['owned_package']??null) || !preg_match('/^0x[0-9A-F]{2}00090[0-3]$/Di',$proof['owned_package'])))
        || count($proof)!==10 || ($proof['schema']??'')!=='synth.action.wait.result.v1'
        || ($proof['action_id']??null)!==($result['action_id']??null) || ($proof['action']??null)!==$name
        || synth_wait_actor_key($proof['actor']??null)===null || synth_wait_actor_key($proof['actor'])!==synth_wait_actor_key($actor)
        || ($proof['owned_hold']??null)!==($name==='wait_here') || !is_bool($proof['restrained']??null) || !is_bool($proof['stationary']??null)
        || !synth_wait_owned_package_valid($proof['owned_package']??null,$name==='wait_here') || ($name==='wait_here'&&$proof['stationary']!==true)
        || ($proof['lease_ms']??null)!==90000 || ($proof['reload_policy']??null)!=='release_owned_hold')
        throw new DomainException('invalid_wait_observation');
    return $proof;
}

// Reuse the accepted intent and immutable capture, including after a registry-name change.
function synth_wait_result_context($db,array $event): array
{
    $result=$event['payload']['result'];
    $row=\Synth\Core\DbManager\Dao\ActionIntentDao::current($db)->waitResultContext(strval($event['session_id']),strval($event['request_id']),strval($event['turn_id']),
        intval($event['generation']),intval($event['context_sequence']),strval($result['action_id']),strval($result['idempotency_key']));
    if (!$row)throw new DomainException('wait_result_owner_mismatch');
    $decode=static function($raw): array {if(is_string($raw)&&strlen($raw)<=1048576)$raw=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($raw))throw new DomainException('wait_result_owner_mismatch');return $raw;};
    $origin=$decode($row['origin_event']);$receipt=$decode($row['receipt_event']);$payload=$decode($row['context_payload']);
    $code=match($row['action_name']){'WaitHere','wait_here'=>'WaitHere','ReleaseWait','release_wait'=>'ReleaseWait',default=>''};
    $name=$code==='WaitHere'?'wait_here':'release_wait';$arguments=is_string($row['arguments'])?json_decode($row['arguments']):$row['arguments'];
    if ($code==='' || !synth_wait_action_supported($origin,$code) || ($event['protocol_version']??1)!==2 || !synth_wait_runtime_supported($event)
        || $event['runtime_variant']!==$origin['runtime_variant']
        || $row['capability']!=='action.'.$name || $row['target_identity_id']!==null || !($arguments instanceof stdClass)||get_object_vars($arguments)!==[]
        || !in_array('action.'.$name,$event['capabilities']??[],true) || synth_protocol_canonical_json($receipt)!==synth_protocol_canonical_json($event)
        || !hash_equals($row['origin_sha256'],hash('sha256',synth_protocol_canonical_json($origin)))
        || !hash_equals($row['receipt_sha256'],hash('sha256',synth_protocol_canonical_json($event))))throw new DomainException('wait_result_owner_mismatch');
    $actor=null;$key=synth_wait_actor_key(['form_id'=>$row['full_form_id'],'origin_plugin'=>$row['origin_plugin'],'playthrough_id'=>$row['playthrough_id']]);
    foreach(array_merge([$payload['target']??null],$payload['audience']??[]) as $candidate)
        if(synth_wait_actor_key($candidate)===$key)$actor=$candidate;
    // A group order's member is a captured audience teammate; emission validation already bound it to the order.
    if($actor===null)throw new DomainException('wait_result_owner_mismatch');
    $verified=$event['runtime_variant']==='vr'?'action.vr_wait_verified.v1':'action.wait_verified';
    if(in_array($verified,$event['capabilities']??[],true)!==in_array($verified,$origin['capabilities']??[],true))throw new DomainException('wait_result_capability_mismatch');
    $proof=synth_wait_result_observation($event,$name,$actor);
    if($proof!==null) {
        if(!\Synth\Core\DbManager\Dao\ActionResultDao::current($db)->detailHasUniqueKeys(strval($result['detail'])))throw new DomainException('invalid_wait_observation');
    }
    $message=synth_wait_result_message($name,$actor['display_name']??'The addressed NPC',$result['status'],$proof!==null,$proof);
    return ['actor'=>$actor,'actor_identity_id'=>intval($row['actor_identity_id']),'action'=>$name,'status'=>$result['status'],
        'verified'=>$proof!==null,'proof'=>$proof,'message'=>$message,'context'=>$payload,'origin_sha256'=>$row['origin_sha256'],
        'origin_event'=>$origin,'intent_created_at'=>$row['intent_created_at']??null,'result_received_at'=>$row['result_received_at']??null];
}

// A deliberately small spoken/typed companion-command shortcut. This does not
// parse diary prose, promises, quoted examples, multiple actions or arbitrary targets.
// With $allowGroup, a leading group word ("Both of you, wait here") returns ['code'=>..., 'group'=>true].
function synth_wait_explicit_directive(string $text,string $actorName='',bool $allowGroup=false): string|array|null
{
    if(strlen($text)>255 || str_contains($text,"\0") || preg_match('//u',$text)!==1)return null;
    $text=trim($text);
    if($actorName!=='' && strlen($actorName)<=255)
        $text=preg_replace('/^'.preg_quote($actorName,'/').'\s*[,;:]\s*/Diu','',$text);
    $prefix='(?:(?:can|could|would) you\s+)?(?:please\s+)?';
    $suffix='(?:\s+please)?[.!?]?';
    if(preg_match('/^'.$prefix.'(?:wait here|stay here|hold position)'.$suffix.'$/Diu',$text)===1)return 'WaitHere';
    if(preg_match('/^'.$prefix.'(?:stop waiting(?: now)?|release wait|resume following)'.$suffix.'$/Diu',$text)===1)return 'ReleaseWait';
    $group='(?:both of you|you two|all of you|everyone|everybody)\s*[,;:]?\s*';
    if($allowGroup && preg_match('/^'.$group.$prefix.'(?:wait here|stay here|hold position)'.$suffix.'$/Diu',$text)===1)
        return ['code'=>'WaitHere','group'=>true];
    if($allowGroup && preg_match('/^'.$group.$prefix.'(?:stop waiting(?: now)?|resume following|follow me)'.$suffix.'$/Diu',$text)===1)
        return ['code'=>'ReleaseWait','group'=>true];
    return null;
}

function synth_wait_group_commands_enabled(): bool
{
    return filter_var(\Synth\Bootstrap::config('WAIT_GROUP_COMMANDS') ?? false, FILTER_VALIDATE_BOOLEAN);
}

// Pure group plan over the authenticated immutable context: the addressed NPC first, then each captured
// actor_states teammate that passes the single shortcut's eligibility, capped at 5. Members already in the
// requested state are left out. Null (the single path runs) with fewer than 2 eligible members.
function synth_wait_group_plan(array $event,?string $transcript,array $context): ?array
{
    if(!synth_wait_group_commands_enabled() || ($event['protocol_version']??1)!==2 || ($event['runtime_variant']??'')!=='flat'
        || !in_array($event['type']??'',['input_text','input_audio'],true)
        || ($event['payload']['control']['mode']??'STANDARD')!=='STANDARD'
        || !is_int($event['generation']??null) || $event['generation']<1
        || !is_int($event['context_sequence']??null) || $event['context_sequence']<1
        || count(array_diff(['action.wait_verified','context.wait_state'], $event['capabilities']??[]))!==0)return null;
    $text=$event['type']==='input_text'?($event['payload']['text']??null):$transcript;
    $target=$context['target']??null;$targetKey=synth_wait_actor_key($target);
    $states=$context['payload']['actor_states']??[];$audience=$context['payload']['audience']??[];
    if(!is_string($text) || $targetKey===null || !is_array($states) || !array_is_list($states) || count($states)>16
        || !is_array($audience))return null;
    $directive=synth_wait_explicit_directive($text,strval($target['display_name']??''),true);
    if(!is_array($directive) || !synth_wait_action_supported($event,$directive['code']))return null;
    // A member must be one unambiguous captured identity with exactly one captured state.
    $identities=[];
    foreach(array_merge([$target],$audience) as $candidate) {
        $key=synth_wait_actor_key($candidate);
        if($key===null)continue;
        $known=$identities[$key]??null;
        $identities[$key]=$known===null||synth_protocol_canonical_json($known)===synth_protocol_canonical_json($candidate)?$candidate:false;
    }
    $byKey=[];
    foreach($states as $state) {
        $key=is_array($state)?synth_wait_actor_key($state['actor']??null):null;
        if($key!==null)$byKey[$key][]=$state;
    }
    $eligible=[];
    foreach(array_unique(array_merge([$targetKey],array_keys($byKey))) as $key) {
        $state=count($byKey[$key]??[])===1?$byKey[$key][0]:null;
        if(!is_array($identities[$key]??null) || $state===null
            || ($state['teammate']??null)!==true || ($state['alive']??null)!==true
            || ($state['disabled']??null)!==false || ($state['in_combat']??null)!==false
            || ($state['hostile_to_player']??null)!==false || ($state['life_state']??'unknown')!=='alive'
            || ($state['line_of_sight']??'unavailable')==='blocked' || !is_bool($state['wait_held']??null))continue;
        $eligible[]=['actor'=>$identities[$key],'wait_held'=>$state['wait_held']];
        if(count($eligible)===5)break;
    }
    if(count($eligible)<2)return null;
    // Only a known transition is ordered; a member already waiting (or already released) is skipped.
    $members=array_values(array_map(static fn($member)=>$member['actor'],array_filter($eligible,
        static fn($member)=>$member['wait_held']===($directive['code']==='ReleaseWait'))));
    return $members===[]?null:['code'=>$directive['code'],'members'=>$members];
}

// This request's group order, or null. Request-local and bound to the exact claimed event.
function synth_wait_group_active_plan(array $event): ?array
{
    $plan=\Synth\Bootstrap::config('SYNTH_WAIT_GROUP_PLAN')??null;
    return is_array($plan) && is_string($plan['owner']??null) && function_exists('synth_jev_action_owner')
        && hash_equals($plan['owner'],synth_jev_action_owner($event)) ? $plan : null;
}

// The builder's actor for one buffered group-order line: the next planned member, in emission order. Without an
// active order the speaker-resolved actor is kept. A line naming a different member is refused (null).
function synth_wait_group_line_actor(array $event,string $code,string $speaker,?array $actor): ?array
{
    $plan=synth_wait_group_active_plan($event);
    if($plan===null)return $actor;
    $queue=$plan['queue'];$next=array_shift($queue);
    \Synth\Bootstrap::setAt('SYNTH_WAIT_GROUP_PLAN','queue',$queue);
    return $plan['code']===$code && is_array($next) && strcasecmp(trim(strval($next['display_name']??'')),trim($speaker))===0 ? $next : null;
}

// Pure policy over the already authenticated immutable context. JEV confidence
// classifies intent; companion status and these exact facts supply command eligibility.
function synth_wait_jev_handoff_plan(array $event,?string $transcript,?array $policy,array $context): ?array
{
    if($policy===null || ($event['protocol_version']??1)!==2 || ($event['runtime_variant']??'')!=='flat'
        || !in_array($event['type']??'',['input_text','input_audio'],true)
        || ($event['payload']['control']['mode']??'STANDARD')!=='STANDARD'
        || !is_int($event['generation']??null) || $event['generation']<1
        || !is_int($event['context_sequence']??null) || $event['context_sequence']<1
        || !in_array($policy['code']??null,['WaitHere','ReleaseWait'],true) || !empty($policy['emitted'])
        || !is_string($policy['owner']??null) || !hash_equals($policy['owner'],synth_jev_action_owner($event))
        || ($policy['generation']??null)!==($event['generation']??null)
        || ($policy['context_sequence']??null)!==($event['context_sequence']??null)
        || count(array_diff(['action.wait_verified','context.wait_state'], $event['capabilities']??[]))!==0
        || !synth_wait_action_supported($event,$policy['code']))return null;
    $confidence=$policy['confidence']??null;
    $setting=\Synth\Bootstrap::config('JEV_ACTION_MIN_CONFIDENCE')??0.8;
    $threshold=is_numeric($setting)&&is_finite((float)$setting)?max(0.8,min(1.0,(float)$setting)):0.8;
    if(!(is_int($confidence)||is_float($confidence)) || !is_finite((float)$confidence)
        || $confidence<$threshold || $confidence>1)return null;
    $text=$event['type']==='input_text'?($event['payload']['text']??null):$transcript;
    $actor=$context['target']??null;
    if(!is_string($text)||!is_array($actor)||synth_wait_actor_key($actor)===null
        || synth_wait_actor_key($actor)!==synth_wait_actor_key($policy['actor']??null)
        || !is_string($policy['utterance_sha256']??null) || !hash_equals($policy['utterance_sha256'],hash('sha256',$text))
        || !in_array(synth_wait_explicit_directive($text,strval($actor['display_name']??''),synth_wait_group_commands_enabled()),
            [$policy['code'],['code'=>$policy['code'],'group'=>true]],true))return null;
    $state=synth_jev_action_actor_state($event,$context,$actor);
    if($state!==($policy['actor_state']??null) || ($state['captured']??false)!==true
        || ($state['teammate']??null)!==true || ($state['alive']??null)!==true
        || ($state['disabled']??null)!==false || ($state['in_combat']??null)!==false
        || ($state['hostile_to_player']??null)!==false || ($state['life_state']??'unknown')!=='alive'
        || ($state['line_of_sight']??'unavailable')==='blocked' || !is_bool($state['wait_held']??null))return null;
    // Only a known transition takes this shortcut; repeats and unknowns retain ordinary dialogue.
    if($state['wait_held']!==($policy['code']==='ReleaseWait'))return null;
    return ['code'=>$policy['code'],'actor'=>$actor,'confidence'=>(float)$confidence];
}

// Kept separate from the pure planner, then repeated by Wait validation while
// the existing native intent transaction holds the session lock.
function synth_wait_jev_capture_fresh($db,array $event): bool
{
    if(!is_int($event['generation']??null)||$event['generation']<1
        || !is_int($event['context_sequence']??null)||$event['context_sequence']<1)return false;
    return \Synth\Core\DbManager\Dao\RuntimeContextDao::current($db)->jevCaptureFresh(strval(synth_protocol_session_id($event)),intval($event['generation']),intval($event['context_sequence']));
}

// The existing client queues actions until the response/speech finishes. Complete
// this command response before any dialogue inference; its existing result RPC
// supplies the later natural acknowledgement using the verified physical receipt.
function synth_wait_try_jev_handoff($db,array $event,?string $transcript=null): bool
{
    $policy=synth_jev_action_policy();
    if(empty(\Synth\Bootstrap::claimedRequest()) || $policy===null
        || !in_array($policy['code']??null,['WaitHere','ReleaseWait'],true))return false;
    $context=synth_protocol_current_context($db,$event);
    $plan=is_array($context)?synth_wait_jev_handoff_plan($event,$transcript,$policy,$context):null;
    if($plan===null)return false;
    if(!synth_wait_jev_capture_fresh($db,$event))return false;
    if(!in_array($plan['code'],\Synth\Bootstrap::config('ENABLED_FUNCTIONS')??[],true)
        || !synthActionCodeIsNegotiated($plan['code']))return false;
    synth_protocol_assert_request_active();
    \Synth\Bootstrap::set('SYNTH_JEV_WAIT_HANDOFF', synth_jev_action_owner($event));
    $trace=['selected_code'=>$plan['code'],'action_code'=>$plan['code'],
        'confidence'=>$plan['confidence'],'route'=>'jev_handoff','status'=>'pending','reason'=>'handoff'];
    if(is_numeric(\Synth\Bootstrap::config('SYNTH_TURN_START_TIME')??null))
        $trace['elapsed_ms']=round((microtime(true)-(float)\Synth\Bootstrap::config('SYNTH_TURN_START_TIME'))*1000,2);
    try { synth_jev_action_trace('handoff',$event,$trace); }
    catch(Throwable) { /* Optional diagnostics do not grant or remove command authority. */ }
    // Convert exactly once through the ordinary action builder, validation,
    // persisted intent and final response writer in either streaming mode.
    synth_buffer_command_response_line(strval($plan['actor']['display_name']??''),synthEncodeCommandAction($plan['code']));
    synth_emit_buffered_json_response();
    return true;
}

// The group form of the handoff above: one wait_here or release_wait per planned member through the same builder,
// validation and persisted intent, each with its own action_id and idempotency key. Fewer than 2 eligible
// members, a stale capture or an unnegotiated code returns false and the single path runs unchanged.
function synth_wait_try_group_handoff($db,array $event,?string $transcript=null): bool
{
    if(!synth_wait_group_commands_enabled() || empty(\Synth\Bootstrap::claimedRequest()))return false;
    $context=synth_protocol_current_context($db,$event);
    $plan=is_array($context)?synth_wait_group_plan($event,$transcript,$context):null;
    if($plan===null || !synth_wait_jev_capture_fresh($db,$event))return false;
    if(!in_array($plan['code'],\Synth\Bootstrap::config('ENABLED_FUNCTIONS')??[],true)
        || !synthActionCodeIsNegotiated($plan['code']))return false;
    // The explicit group phrase outranks JEV's single classified code, but never follows an action already emitted.
    $policy=synth_jev_action_policy();
    if($policy!==null && !empty($policy['emitted']))return false;
    synth_protocol_assert_request_active();
    $owner=synth_jev_action_owner($event);
    // Wait validation then re-checks capture freshness for every member while the intent transaction holds the lock.
    \Synth\Bootstrap::set('SYNTH_JEV_WAIT_HANDOFF', $owner);
    \Synth\Bootstrap::set('SYNTH_WAIT_GROUP_PLAN', ['owner'=>$owner,'code'=>$plan['code'],'members'=>$plan['members'],'queue'=>$plan['members']]);
    foreach($plan['members'] as $member)
        synth_buffer_command_response_line(strval($member['display_name']??''),synthEncodeCommandAction($plan['code']));
    synth_emit_buffered_json_response();
    return true;
}

// Only one NPC answers a group order: the addressed NPC when it was ordered, otherwise the member with the lowest
// action_id. The others keep their receipt and result message but get no follow-up line.
function synth_wait_result_answers($db,array $event,array $outcome): bool
{
    $targetKey=synth_wait_actor_key($outcome['context']['target']??null);
    if(synth_wait_actor_key($outcome['actor'])===$targetKey)return true;
    $actionId=strval($event['payload']['result']['action_id']??'');
    $lead=null;
    foreach(\Synth\Core\DbManager\Dao\ActionIntentDao::current($db)->waitRequestActors($actionId,strval($event['session_id']),intval($event['generation'])) as $row) {
        if(synth_wait_actor_key(['form_id'=>$row['full_form_id'],'origin_plugin'=>$row['origin_plugin'],'playthrough_id'=>$row['playthrough_id']])===$targetKey)return false;
        if($lead===null || strcmp($row['action_id'],$lead)<0)$lead=$row['action_id'];
    }
    return $lead===$actionId;
}

// Called only after action-result admission has committed. This is receipt
// evidence, never an inference from a selected choice, queued intent or dialogue.
function synth_wait_trace_committed_result(array $event,array $outcome): void
{
    if(!function_exists('synth_jev_action_trace') || ($event['type']??'')!=='action_result'
        || !is_array($outcome['origin_event']??null))return;
    $details=['action_code'=>($outcome['action']??'')==='wait_here'?'WaitHere':'ReleaseWait',
        'action_id'=>$event['payload']['result']['action_id']??'',
        'status'=>$outcome['status']??'failed','verified'=>($outcome['verified']??false)===true,
        'reason'=>!empty($outcome['verified'])?'verified':'unverified'];
    if(is_array($outcome['proof']??null)){
        $details['owned_hold']=$outcome['proof']['owned_hold'];
        $details['stationary']=$outcome['proof']['stationary'];
    }
    try {
        if(is_string($outcome['intent_created_at']??null)&&is_string($outcome['result_received_at']??null)){
            $start=(float)(new DateTimeImmutable($outcome['intent_created_at']))->format('U.u');
            $end=(float)(new DateTimeImmutable($outcome['result_received_at']))->format('U.u');
            if($end>=$start)$details['elapsed_ms']=round(($end-$start)*1000,2);
        }
        synth_jev_action_trace('result',$outcome['origin_event'],$details);
    } catch(Throwable) { /* Diagnostics must not change a committed native outcome. */ }
}

function synth_wait_result_message(string $name,string $actor,string $status,bool $verified,?array $proof=null): string
{
    if($verified)return $name==='wait_here'
        ? "$actor was verified to enter a temporary SYNTH wait hold in its owned package and remain stationary, for at most 90 seconds. This is historical evidence; Stop, expiry, cleanup or loading a save may release that hold. Current waiting requires a fresh observation."
        : "$actor was verified to have no SYNTH-owned Wait package after ReleaseWait. This is historical evidence; it does not recruit a follower or prove current movement.".(($proof['restrained']??false)?' Another restraint was present and was not cleared by SYNTH.':' No native restraint was observed at that receipt.');
    return "$actor: the client reported ".($name==='wait_here'?'WaitHere':'ReleaseWait')." status $status. No successful physical waiting or release was verified; this report does not establish a current wait hold.";
}

// Admission already holds the request transaction. Publish once, independently of optional model follow-up.
function synth_wait_record_consequence($db,array $event,array $outcome): void
{
    $result=$event['payload']['result'];$now=time();$meta=['schema'=>'synth.wait.consequence.v1','actor_identity_id'=>$outcome['actor_identity_id'],
        'action'=>$outcome['action'],'verified'=>$outcome['verified'],'result'=>$result,'message'=>$outcome['message'],
        'origin_sha256'=>$outcome['origin_sha256']];
    if($outcome['proof']!==null)$meta['proof']=$outcome['proof'];
    try { \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->publishWaitConsequence($outcome['message'],$outcome['actor']['playthrough_id'],
        intval($outcome['context']['world']['game_time_ticks']??0),$now,strval($outcome['context']['world']['location']??''),
        strval($event['session_id']),intval($event['generation']),intval($event['context_sequence']),strval($event['request_id']),
        json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)); }
    catch (JsonException $failure) { throw $failure; }
    catch (Throwable $failure) { throw new RuntimeException('Unable to persist native wait consequence', 0, $failure); }
}

// Pure prompt observer. Call only after normal native admission/binding has authenticated the selected target.
function synth_wait_observer_message(array $event,array $states,array $target): array
{
    $key=synth_wait_actor_key($target);
    if(($event['protocol_version']??1)!==2||!synth_wait_runtime_supported($event)||$key===null
        ||!in_array($event['runtime_variant']==='vr'?'context.vr_wait_state.v1':'context.wait_state',$event['capabilities']??[],true)
        ||!in_array($event['type']??'',['input_text','input_audio','action_result','activate','trigger'],true))return [];
    $name=$target['display_name']??'the selected NPC';
    $policy=' Historical success is not an enduring order: a hold lasts at most 90 seconds of unpaused gameplay, and Stop, load or cleanup may release it. Other restraint and follower status are separate.';
    if(($event['type']??'')==='action_result') {
        $latest=null;
        try {
            $raw=$event['payload']['result']['detail']??'';
            $proof=is_string($raw)&&strlen($raw)<=1024?json_decode($raw,true,8,JSON_THROW_ON_ERROR):null;
            if(is_array($proof)&&in_array($proof['action']??'',['wait_here','release_wait'],true)) {
                $verified=synth_wait_result_observation($event,$proof['action'],$target);
                if($verified!==null)$latest=synth_wait_result_message($proof['action'],$name,'succeeded',true,$verified);
            }
        } catch(JsonException|DomainException) {}
        $fact=$latest??'This result does not establish a verified Wait or Release postcondition; current owned hold is unknown.';
        return ['role'=>'system','content'=>'[Native Wait observer for '.$name.'] The issuing snapshot predates this action result; ignore its wait_held for post-action state. Latest receipt: '.$fact.$policy];
    }
    $matches=array_values(array_filter($states,static fn($state)=>is_array($state)&&synth_wait_actor_key($state['actor']??null)===$key));
    $held=count($matches)===1?($matches[0]['wait_held']??null):null;
    $fact=match($held) {
        true=>'The fresh selected-actor capture confirms a SYNTH-owned Wait hold.',
        false=>'The fresh selected-actor capture confirms no SYNTH-owned Wait hold. This does not prove freedom from another restraint or that movement is possible.',
        default=>'Current SYNTH wait ownership is unavailable. Missing or ambiguous evidence is unknown, not false.',
    };
    return ['role'=>'system','content'=>'[Native Wait observer for '.$name.'] '.$fact.$policy];
}

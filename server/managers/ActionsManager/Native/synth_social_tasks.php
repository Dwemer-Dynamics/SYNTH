<?php
require_once __DIR__.'/synth_social_contract.php';
require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

use Synth\Core\DbManager\Dao\SocialTaskDao;

function synth_social_schema_ready($db): bool {
    return (new SocialTaskDao($db))->schemaReady();
}
function synth_social_scope_event(array $event): array {
    if (($event['type']??'')==='context') $event['context_sequence']=intval($event['payload']['snapshot_sequence']??0);
    return $event;
}
function synth_social_context($db,array $event): array {
    $context=synth_protocol_current_context($db,synth_social_scope_event($event));
    if (!$context || !is_array($context['player']??null)) throw new DomainException('social_context_unavailable');
    return $context;
}
function synth_social_owned($db,array $event,callable $operation): mixed {
    if (!synth_social_supported($event) || !synth_social_schema_ready($db)) throw new DomainException('social_tasks_unavailable');
    return $db->withNativeRequestLock(static function($connection,array $owner) use($event,$operation) {
        if ($owner!==$event) throw new LogicException('social_owner_changed');
        if (!SocialTaskDao::canonicalOwnerExists($connection,$event,synth_protocol_canonical_json($event)))throw new DomainException('social_canonical_owner_missing');
        return $operation($connection);
    },2000,($event['type']??'')==='context');
}
// Live events after the last observation are visible only in their current runtime. Saved ancestors retain their exact cutoff.
function synth_social_visible($db,array $event): array {
    $scope=synth_social_scope_event($event);$context=synth_social_context($db,$event);
    $player=synth_protocol_actor_identity_id($db,$context['player']);
    $cte=synth_protocol_history_cte($db,$scope,'',null,true);
    $rows=(new SocialTaskDao($db))->visibleRows($cte,$scope,$event,$player);
    $result=[];$verified=[];$pending=0;
    foreach ($rows as $row) {
        foreach (['input_origin','progress_origin'] as $source) {
            $raw=$row[$source]??null;$hash=$row[$source.'_sha256']??'';
            if (!is_string($raw)||strlen($raw)>1048576||!is_string($hash))throw new DomainException('social_source_corrupt');
            $cache=$hash.'|'.hash('sha256',$raw);
            if (!isset($verified[$cache])) {
                $canonical=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                if (!is_array($canonical)||!hash_equals($hash,hash('sha256',synth_protocol_canonical_json($canonical))))
                    throw new DomainException('social_source_corrupt');
                $verified[$cache]=true;
            }
        }
        if (!in_array($row['status'],['completed','cancelled','failed'],true)&&++$pending>8)throw new DomainException('social_task_capacity');
        $input=json_decode($row['input_payload'],true,flags:JSON_THROW_ON_ERROR);
        $task=array_intersect_key($input,array_fill_keys(['schema','task_id','performer','recipient','topic','when','location_name','location_ref'],true));
        $task['revision']=intval($row['history_event_id']);$task['status']=$row['status'];
        if ($row['execution_id']!==null) $task['execution_id']=$row['execution_id'];
        $result[$row['task_id']]=['task'=>$task,'session_id'=>$row['progress_session'],'generation'=>intval($row['progress_generation'])];
    }
    return $result;
}
function synth_social_known_contexts($db,array $event): array {
    $event=synth_social_scope_event($event);
    $cte=synth_protocol_history_cte($db,$event,'',null,true);
    $rows=(new SocialTaskDao($db))->knownContextRows($cte,$event);
    return array_map(static fn($row)=>is_string($row['context_payload'])?json_decode($row['context_payload'],true,flags:JSON_THROW_ON_ERROR):$row['context_payload'],$rows);
}
function synth_social_resolve_recipient(array $contexts,array $performer,string $name): array {
    $matches=[];
    foreach ($contexts as $payload) foreach (array_merge([$payload['target']??null],$payload['audience']??[]) as $actor) {
        if (!is_array($actor) || ($actor['playthrough_id']??null)!==($performer['playthrough_id']??null)
            || strtoupper($actor['form_id']??'')==='0X00000014' || synth_social_actor_key($actor)===synth_social_actor_key($performer)
            || mb_strtolower(trim($actor['display_name']??''))!==mb_strtolower(trim($name))) continue;
        $matches[synth_social_actor_key($actor)]=$actor;
    }
    if (count($matches)!==1) throw new DomainException(count($matches)>1?'social_recipient_ambiguous':'social_recipient_unknown');
    return reset($matches);
}
function synth_social_resolve_location(array $contexts,array $recipient,string $name): array {
    $matches=[];
    foreach ($contexts as $payload) {
        $ref=synth_social_location($payload);if ($ref===null) continue;
        $label=$payload['world']['location']??'';
        if ($name!=='' && mb_strtolower(trim($label))!==mb_strtolower(trim($name))) continue;
        $seen=false;
        foreach (array_merge([$payload['target']??null],$payload['audience']??[]) as $actor)
            if (is_array($actor) && synth_social_actor_key($actor)===synth_social_actor_key($recipient)) $seen=true;
        if ($seen) $matches[synth_social_ref_key($ref)]=['ref'=>$ref,'name'=>$label];
    }
    if (count($matches)!==1) throw new DomainException(count($matches)>1?'social_destination_ambiguous':'social_destination_unobserved');
    return reset($matches);
}
function synth_social_history($connection,array $event,array $context,string $taskId,array $state,string $note): int {
    $scope=synth_social_scope_event($event);$now=time();$playthrough=$context['player']['playthrough_id'];
    return SocialTaskDao::publishNote($connection,$event,$scope['context_sequence'],$playthrough,
        intval($context['payload']['world']['game_time_ticks']??1),$now,$taskId,$state,$note);
}
function synth_social_note(array $task,string $status): string {
    $who=$task['recipient']['display_name']??'the requested person';$where=$task['location_name']!==''?' at '.$task['location_name']:'';
    return 'Task: speak with '.$who.$where.' about '.$task['topic'].'. Status: '.$status.'. This records an accepted player instruction or verified progress; it is not proof of unseen conversation.';
}
function synth_social_append($connection,array $event,array $context,array $task,string $status,?string $execution=null): array {
    $state=['status'=>$status,'prior_revision'=>$task['revision']??null];if ($execution!==null)$state['execution_id']=$execution;
    $id=synth_social_history($connection,$event,$context,$task['task_id'],$state,synth_social_note($task,$status));
    SocialTaskDao::appendEvent($connection,$id,$task['task_id'],$task['revision']??null,$status,$execution,$state);
    $task['revision']=$id;$task['status']=$status;
    if ($execution===null)unset($task['execution_id']);else$task['execution_id']=$execution;
    return $task;
}
function synth_social_admit_locked($db,$connection,array $event,array $payload): array {
    if (!synth_social_request_valid($payload)) throw new DomainException('social_directive_not_explicit');
    $context=synth_social_context($db,$event);$performer=$context['target']??null;
    if (!is_array($performer) || synth_social_actor_key($performer)!==synth_social_actor_key($payload['performer']))throw new DomainException('social_performer_not_selected');
    $states=array_values(array_filter($context['payload']['actor_states']??[],static fn($s)=>is_array($s['actor']??null)&&synth_social_actor_key($s['actor'])===synth_social_actor_key($performer)));
    if (count($states)!==1 || ($states[0]['teammate']??false)!==true || ($states[0]['alive']??false)!==true
        || ($states[0]['disabled']??true)!==false || ($states[0]['hostile_to_player']??true)!==false)throw new DomainException('social_performer_not_follower');
    $visible=synth_social_visible($db,$event);$pending=array_filter($visible,static fn($row)=>!in_array($row['task']['status'],['completed','cancelled','failed'],true));
    if (count($pending)>=8)throw new DomainException('social_task_capacity');
    $contexts=$payload['when']==='now'?[$context['payload']]:synth_social_known_contexts($db,$event);
    $recipient=synth_social_resolve_recipient($contexts,$performer,$payload['recipient_name']);
    if ($payload['when']==='now'&&!synth_social_pair_ready($context,$performer,$recipient,2000))throw new DomainException('social_recipient_not_available');
    $destination=$payload['when']==='on_return'?synth_social_resolve_location($contexts,$recipient,$payload['location_name']??''):null;
    $task=['schema'=>'synth.social.task.v1','task_id'=>'social:'.substr(hash('sha256',synth_protocol_canonical_json($event)),0,32),
        'performer'=>$performer,'recipient'=>$recipient,'topic'=>$payload['topic'],'when'=>$payload['when'],
        'location_name'=>$destination['name']??''];
    if ($destination!==null)$task['location_ref']=$destination['ref'];
    $status=synth_social_initial_status($task['when'],synth_social_location($context),$destination['ref']??null);
    $state=['status'=>$status,'prior_revision'=>null];
    $history=synth_social_history($connection,$event,$context,$task['task_id'],$state,synth_social_note($task,$status));
    $playerId=synth_protocol_actor_identity_id($db,$context['player']);$performerId=synth_protocol_actor_identity_id($db,$performer);$recipientId=synth_protocol_actor_identity_id($db,$recipient);
    $input=$task+['source'=>$payload,'owner'=>$event];
    SocialTaskDao::admit($connection,$task['task_id'],$history,$playerId,$performerId,$recipientId,$input,$status,$state);
    $task['revision']=$history;$task['status']=$status;return $task;
}
function synth_social_admit($db,array $event): array {
    if (($event['type']??'')!=='social_task_request')throw new DomainException('social_request_required');
    return synth_social_owned($db,$event,static fn($connection)=>synth_social_admit_locked($db,$connection,$event,$event['payload']));
}
function synth_social_admit_from_input($db,array $event,?string $transcript=null): ?array {
    if (!synth_social_supported($event)||!in_array($event['type']??'',['input_text','input_audio'],true)
        ||!in_array($event['payload']['control']['mode']??'STANDARD',['STANDARD','WHISPER','CLOSE','SHOUT'],true))return null;
    $text=$event['type']==='input_text'?($event['payload']['text']??null):$transcript;
    if (!is_string($text)||!synth_social_text($text,1200)||preg_match('/\b(?:talk|speak|chat)\s+(?:to|with)\s+/iu',$text)!==1)return null;$context=synth_social_context($db,$event);$performer=$context['target']??null;
    $parsed=synth_social_parse_directive($text,is_array($performer)?($performer['display_name']??''):'');
    if ($parsed===null)return null;
    if (!is_array($performer))throw new DomainException('social_performer_not_selected');
    if ($event['type']==='input_audio') {
        $proof=(new SocialTaskDao($db))->originTranscript($event);
        if (!$proof || ($proof['input_text']??null)!==$text)throw new DomainException('social_transcript_not_captured');
    }
    $payload=$parsed+['performer'=>$performer,'source_text'=>$text];
    return synth_social_owned($db,$event,static fn($connection)=>synth_social_admit_locked($db,$connection,$event,$payload));
}
function synth_social_offers($db,array $event): array {
    if (!synth_social_supported($event)||!synth_social_schema_ready($db))return [];
    return synth_social_owned($db,$event,static function($connection) use($db,$event) {
        $context=synth_social_context($db,$event);$rows=synth_social_visible($db,$event);$tasks=[];
        foreach ($rows as $row) {
            $task=$row['task'];$status=synth_social_context_status($task,synth_social_location($context));
            if (in_array($task['status'],['travelling','arrived','conversing'],true) && ($row['session_id']!==$event['session_id']||$row['generation']!==intval($event['generation']))) {
                $status=$task['when']==='on_return' && synth_social_ref_key($task['location_ref']??[])!==synth_social_ref_key(synth_social_location($context)??[])?'waiting_return':'ready';
            }
            if (in_array($task['status'],['travelling','arrived','conversing'],true) && $status===$task['status']) {
                if (!(new SocialTaskDao($db))->leaseHeld($task['task_id'],$event,$task['execution_id'])) {
                    $status=$task['when']==='on_return' && synth_social_ref_key($task['location_ref'])!==synth_social_ref_key(synth_social_location($context)??[])?'waiting_return':'ready';
                    SocialTaskDao::retireExpiredClaims($connection,$task['task_id'],$event);
                }
            }
            if ($status!==$task['status'])$task=synth_social_append($connection,$event,$context,$task,$status);
            $tasks[]=$task;
        }
        usort($tasks,static fn($a,$b)=>(int)in_array($a['status'],['completed','cancelled','failed'],true)<=>(int)in_array($b['status'],['completed','cancelled','failed'],true) ?: $b['revision']<=>$a['revision']);
        return array_slice($tasks,0,8);
    });
}
function synth_social_progress($db,array $event): array {
    if (($event['type']??'')!=='social_task_progress')throw new DomainException('social_progress_required');
    return synth_social_owned($db,$event,static function($connection) use($db,$event) {
        $payload=$event['payload'];$id=$payload['task_id']??'';$execution=$payload['execution_id']??'';$phase=$payload['phase']??'';
        if (!synth_social_progress_valid($payload))throw new DomainException('invalid_social_progress');
        if (!is_string($id)||preg_match('/^social:[0-9a-f]{32}$/D',$id)!==1||!is_string($execution)||preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$execution)!==1)throw new DomainException('invalid_social_progress');
        SocialTaskDao::fenceProgress($connection,$event['session_id'].'/'.$event['generation'].'/'.$id);
        $visible=synth_social_visible($db,$event);$task=$visible[$id]['task']??null;
        if (!$task || ($payload['expected_revision']??null)!==$task['revision'])throw new DomainException('social_revision_changed');
        $context=synth_social_context($db,$event);
        if ($phase==='started') {
            if ($task['status']!=='ready'||!synth_social_pair_ready($context,$task['performer'],$task['recipient'],2000))throw new DomainException('social_not_ready');
            if ($task['when']==='on_return' && (synth_social_ref_key($task['location_ref']??[])!==synth_social_ref_key(synth_social_location($context)??[])))throw new DomainException('social_destination_not_current');
            if (!SocialTaskDao::claim($connection,$id,$event,$execution))throw new DomainException('social_execution_already_claimed');
            return synth_social_append($connection,$event,$context,$task,'travelling',$execution);
        }
        if ($phase==='cancelled' && in_array($task['status'],['ready','waiting_departure','waiting_return'],true) && !isset($task['execution_id']))
            return synth_social_append($connection,$event,$context,$task,'cancelled');
        if (!SocialTaskDao::claimHeld($connection,$id,$event,$execution,in_array($phase,['failed','cancelled'],true))||($task['execution_id']??null)!==$execution)throw new DomainException('social_execution_not_owned');
        if ($phase==='arrived') {
            if ($task['status']!=='travelling'||!synth_social_pair_ready($context,$task['performer'],$task['recipient'],256))throw new DomainException('social_arrival_not_observed');
            return synth_social_append($connection,$event,$context,$task,'arrived',$execution);
        }
        if ($phase==='spoken') {
            if (!in_array($task['status'],['arrived','conversing'],true)||!synth_social_pair_ready($context,$task['performer'],$task['recipient'],256)||!synth_social_spoken_proof($connection,$event,$task,$payload['proof']??[]))throw new DomainException('social_conversation_not_delivered');
            $status='completed';
        } elseif (in_array($phase,['cancelled','failed'],true))$status=$phase;
        else throw new DomainException('invalid_social_phase');
        $task=synth_social_append($connection,$event,$context,$task,$status,$execution);
        SocialTaskDao::releaseClaim($connection,$id,$event,$execution);
        return $task;
    });
}
// Delivered-recipient proof must descend from this task's verified arrival response; emitted unrelated dialogue is insufficient.
function synth_social_spoken_proof($connection,array $event,array $task,array $proof): bool {
    if (array_keys($proof)!==['request_id','line_id'] && array_keys($proof)!==['line_id','request_id'])return false;
    $row=SocialTaskDao::deliveredRoute($connection,$event,$proof['request_id'],$proof['line_id']);
    if (!$row||$row['listener_state']!=='addressed')return false;
    $speaker=json_decode($row['speaker'],true);$listener=json_decode($row['listener'],true);
    if (synth_social_actor_key($speaker)!==synth_social_actor_key($task['recipient'])||synth_social_actor_key($listener)!==synth_social_actor_key($task['performer']))return false;
    $body=synth_protocol_decode_bytea($row['response_body']);$wire=null;
    foreach (explode("\n",trim($body)) as $line) {$decoded=json_decode($line,true);if(($decoded['line_id']??'')===$proof['line_id'])$wire=$line."\n";}
    if ($wire===null||!hash_equals($row['line_sha256'],hash('sha256',$wire)))return false;
    $origin=json_decode($row['canonical_event'],true);$visited=[];
    for($depth=0;$depth<64;++$depth) {
        if (($origin['type']??'')==='social_task_progress')return ($origin['payload']['phase']??'')==='arrived'
            && ($origin['payload']['task_id']??'')===$task['task_id'] && ($origin['payload']['execution_id']??'')===($task['execution_id']??null)
            && synth_social_arrival_parent_valid($connection,$origin);
        if (($origin['type']??'')!=='trigger'||($origin['payload']['kind']??'')!=='rechat')return false;
        $parent=$origin['payload']['reply_to_request_id']??'';if($parent===''||isset($visited[$parent]))return false;$visited[$parent]=true;
        $p=SocialTaskDao::completedOrigin($connection,$event,$parent);
        if(!$p)return false;$origin=json_decode($p['canonical_event'],true);
    }
    return false;
}
function synth_social_arrival_parent_valid($connection,array $parent): bool {
    if (($parent['type']??'')!=='social_task_progress'||($parent['payload']['phase']??'')!=='arrived')return false;
    return SocialTaskDao::arrivalStored($connection,$parent,synth_protocol_canonical_json($parent));
}
function synth_social_exchange_context($db,array $event): ?array {
    if (($event['type']??'')!=='social_task_progress'||($event['payload']['phase']??'')!=='arrived')return null;
    return synth_social_owned($db,$event,static function($connection) use($db,$event) {
        if(!synth_social_arrival_parent_valid($connection,$event))return null;
        $visible=synth_social_visible($db,$event);$task=$visible[$event['payload']['task_id']]['task']??null;
        if(!$task||$task['status']!=='arrived'||!synth_social_pair_ready(synth_social_context($db,$event),$task['performer'],$task['recipient'],256))return null;
        return array_intersect_key($task,array_fill_keys(['task_id','execution_id','performer','recipient','topic'],true));
    });
}
// These are actual actor-owned journal task notes, separate from prose reflection and never parsed for executable instructions.
function synth_social_diary_notes($db,array $event,array $actor): array {
    $notes=[];foreach(synth_social_visible($db,$event) as $row) {
        $task=$row['task'];if(synth_social_actor_key($task['performer'])!==synth_social_actor_key($actor))continue;
        $notes[]=['task_id'=>$task['task_id'],'revision'=>$task['revision'],'topic'=>'Saved conversation task','content'=>synth_social_note($task,$task['status']),'status'=>$task['status']];
    }
    usort($notes,static fn($a,$b)=>$b['revision']<=>$a['revision']);return array_slice($notes,0,8);
}

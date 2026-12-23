<?php

require_once __DIR__.'/synth_rechat_admission.php';
require_once dirname(__DIR__, 3).'/lib'.'/chat_helper_functions.php';

// Known native life/posture exclusions shared by candidates and Close hearers.
function synth_rechat_state_available(array $state): bool
{
    return ($state['alive'] ?? false)===true && ($state['disabled'] ?? true)===false
        && !in_array($state['life_state'] ?? '',['dying','dead','unconscious','reanimate','recycle','essential_down','bleedout'],true)
        && !(($state['life_state'] ?? '')==='restrained' && ($state['conversation_held'] ?? false)!==true)
        && !in_array($state['posture'] ?? '',['want_to_sleep','waiting_for_sleep','sleeping'],true);
}

// True when an NPC row has persistent manual deactivation recorded in core_npc.metadata.
function synth_rechat_npc_manually_deactivated(array $npc): bool
{
    $metadata=$npc['metadata'] ?? null;
    if (is_string($metadata)) $metadata=json_decode($metadata,true);
    if (!is_array($metadata)) return false;
    $activation=$metadata['activation'] ?? null;
    return is_array($activation)
        && ($activation['active'] ?? null)===false
        && ($activation['reason'] ?? null)==='manual_off';
}

// True when an NPC row is a private object NPC (metadata.private = true), which never enters Rechat.
function synth_rechat_npc_is_private_object(array $npc): bool
{
    if (empty($npc['object_binding'])) return false;
    $metadata=$npc['metadata'] ?? null;
    if (is_string($metadata)) $metadata=json_decode($metadata,true);
    return is_array($metadata) && ($metadata['private'] ?? false)===true;
}

// Apply the same known native life/posture exclusions to the previous speaker and every candidate.
function synth_rechat_candidate_available(array $candidate): bool
{
    $state=$candidate['state'] ?? [];
    if (!synth_rechat_state_available(is_array($state) ? $state : [])) return false;
    if (($candidate['manually_deactivated'] ?? false)===true) return false;
    $npc=$candidate['npc'];
    if (is_array($npc) && (synth_rechat_npc_manually_deactivated($npc) || synth_rechat_npc_is_private_object($npc))) return false;
    $race=strval($state['race'] ?? '').' '.strval($npc['race'] ?? '');
    // Native editor IDs concatenate words; expose their categories to the legacy whole-word classifier.
    $npc['race']=$race.' '.preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $race)
        .' '.preg_replace('/Race\b/i','',$race);
    return synthRechatActorBlockReason($candidate['identity']['display_name'] ?? '',$npc)==='';
}

// Audience membership is player-centric. Each continuation also needs the two
// NPCs to be within mutual conversational range in this exact captured scene.
// Missing/nonfinite positions cannot authorize a distant responder.
function synth_rechat_pair_nearby(array $speaker, array $listener): bool
{
    $squared=0.0;
    foreach (['x','y','z'] as $axis) {
        $a=$speaker['state']['position'][$axis] ?? null;
        $b=$listener['state']['position'][$axis] ?? null;
        if ((!is_int($a) && !is_float($a)) || (!is_int($b) && !is_float($b))
            || !is_finite((float)$a) || !is_finite((float)$b)) return false;
        $squared+=($a-$b)**2;
    }
    return is_finite($squared) && $squared<=784**2;
}

// Rank captured canonical candidates; never collapse same-name actors or borrow global nearby state.
function synth_rechat_rank_candidates(array $candidates, array $proof, string $mode, array $history): array
{
    if (!in_array($mode,['tight','conversational','group'],true)) throw new LogicException('rechat_mode_unresolved');
    $speaker=synth_rechat_actor_key($proof['speaker']);
    $source=null;
    foreach ($candidates as $candidate) {
        if (synth_rechat_actor_key($candidate['identity'])!==$speaker) continue;
        if ($source!==null) return []; // Ambiguous copied identity cannot prove a source position.
        $source=$candidate;
    }
    if ($source===null || !synth_rechat_candidate_available($source)) return [];
    $listener=($proof['listener_state'] ?? '')==='addressed' ? synth_rechat_actor_key($proof['listener'] ?? []) : null;
    $uses=[]; $last=[];
    foreach ($history as $entry) {
        if (($entry['role'] ?? '')!=='npc') continue;
        $key=synth_rechat_actor_key($entry['identity'] ?? []);
        if ($key===null) continue;
        $uses[$key]=($uses[$key] ?? 0)+1;
        $last[$key]=intval($entry['round_number']);
    }
    $ranked=[];
    foreach ($candidates as $ordinal=>$candidate) {
        $key=synth_rechat_actor_key($candidate['identity']);
        if ($key===null || $key===$speaker
            || ($candidate['identity']['playthrough_id'] ?? null)!==($proof['speaker']['playthrough_id'] ?? null)
            || !synth_rechat_candidate_available($candidate)
            || !synth_rechat_pair_nearby($source,$candidate)
            || ($mode==='tight' && ($listener===null || $key!==$listener))) continue;
        $priority=$mode==='conversational' && $key===$listener ? -1 : 0;
        $rank=[$priority,$uses[$key] ?? 0,$last[$key] ?? 0,$mode==='group' && $key===$listener ? 1 : 0,$ordinal];
        $ranked[$key]=['candidate'=>$candidate,'rank'=>$rank];
    }
    uasort($ranked,static fn(array $a,array $b):int=>$a['rank']<=>$b['rank']);
    return array_values(array_map(static fn(array $entry):array=>$entry['candidate'],$ranked));
}

// Freeze candidate profile reads once inside the coordinator's transaction, before deriving round policy.
function synth_rechat_load_candidates($connection, $db, array $event): array
{
    $context=synth_protocol_current_context($db,$event);
    if (!$context) throw new LogicException('rechat_selection_context_unavailable');
    $playerKey=synth_rechat_actor_key($context['player']); $actors=[]; $states=[];
    foreach (array_merge([$context['target']],$context['payload']['audience'] ?? []) as $actor) {
        if (!is_array($actor)) continue;
        $key=synth_rechat_actor_key($actor);
        if (isset($context['group_speakers']) && !isset($context['group_speakers'][$key])) continue;
        if ($key!==null && $key!==$playerKey) $actors[$key] ??= $actor;
    }
    foreach ($context['payload']['actor_states'] ?? [] as $state) {
        $key=synth_rechat_actor_key($state['actor'] ?? []);
        if ($key!==null) $states[$key]=$state;
    }
    $found=\Synth\Core\DbManager\Dao\NpcDao::current()->rechatCandidates(json_encode(array_values($actors),JSON_THROW_ON_ERROR),$event['session_id']);
    if ($found===null) throw new RuntimeException('rechat_selection_candidates_query_failed');
    $inactiveIds=[];
    try {
        $inactiveIds=\Synth\Core\DbManager\Dao\ActorActivationDao::current($db)->inactiveIdentityIdsForSession(
            strval($event['session_id']), intval($event['generation'] ?? 0)
        );
    } catch (\Throwable) {
        $inactiveIds=[];
    }
    $candidates=[];
    foreach ($found as $candidate) {
        $candidate['identity']=json_decode($candidate['identity'],true,flags:JSON_THROW_ON_ERROR);
        $candidate['npc']=json_decode($candidate['npc'],true,flags:JSON_THROW_ON_ERROR);
        $candidate['profile_metadata']=json_decode($candidate['profile_metadata'] ?? '{}',true,flags:JSON_THROW_ON_ERROR);
        $candidate['state']=$states[synth_rechat_actor_key($candidate['identity'])] ?? [];
        if (isset($inactiveIds[intval($candidate['actor_identity_id'] ?? 0)])) {
            $candidate['manually_deactivated']=true;
        }
        $candidates[]=$candidate;
    }
    return $candidates;
}

// Share the exact first-candidate/terminal decision between profile-policy derivation and publication.
// $pick is NextSpeakerChoice's answer: one nearby actor key, or empty to end the exchange. A stale pick is ignored.
function synth_rechat_candidate_plan(array $candidates, array $proof, string $mode, array $history, ?string $pick = null): array
{
    $speakerAvailable=false;
    foreach ($candidates as $candidate) {
        if (synth_rechat_actor_key($candidate['identity'])===synth_rechat_actor_key($proof['speaker'])
            && synth_rechat_candidate_available($candidate)) $speakerAvailable=true;
    }
    if ($speakerAvailable && $pick!==null) {
        if ($pick==='') return ['candidate'=>null,'terminal_reason'=>'no_candidate'];
        foreach (synth_rechat_rank_candidates($candidates,$proof,'group',$history) as $candidate) {
            if (synth_rechat_actor_key($candidate['identity'])===$pick) return ['candidate'=>$candidate,'terminal_reason'=>null];
        }
    }
    $ranked=$speakerAvailable ? synth_rechat_rank_candidates($candidates,$proof,$mode,$history) : [];
    return ['candidate'=>$ranked[0] ?? null,'terminal_reason'=>$ranked ? null : ($speakerAvailable ? 'no_candidate' : 'ineligible')];
}

// Random variety must not select a dead-end tight mode when an eligible captured NPC can reply.
// Explicit tight mode keeps its original addressing restriction; round/probability controls stay separate.
function synth_rechat_initial_candidate_plan(array $candidates, array $proof, string $mode, ?string $pick = null): array
{
    // A completed song is a one-shot performance. Only the verified server line can end the chain here.
    if (($proof['request']['payload']['kind'] ?? '') === 'bored'
        && ($proof['line']['line_id'] ?? null) === $proof['request']['request_id'].':'.\Synth\Managers\DialogueManager\SongLibrary::AMBIENT_SUFFIX) {
        return ['mode' => $mode === 'random' ? 'tight' : $mode, 'candidate' => null, 'terminal_reason' => 'ineligible'];
    }
    if ($mode!=='random') return ['mode'=>$mode]+synth_rechat_candidate_plan($candidates,$proof,$mode,[],$pick);
    $plans=[];$available=[];
    foreach (['tight','conversational','group'] as $resolved) {
        $plan=['mode'=>$resolved]+synth_rechat_candidate_plan($candidates,$proof,$resolved,[],$pick);
        $plans[]=$plan;
        if ($plan['candidate']!==null) $available[]=$plan;
    }
    $choices=$available ?: $plans;
    return $choices[random_int(0,count($choices)-1)];
}

// Conversation size and Quiet While Sneaking, before anyone is ranked. An empty result ends the chain as ineligible.
// Once the size is reached only NPCs who already spoke may answer. A user-requested errand keeps its one reply.
function synth_rechat_apply_limits($connection, $db, array $event, array $proof, array $candidates, array $history): array
{
    $quiet=(bool)(\Synth\Bootstrap::config('CONVERSATIONS_QUIET_SNEAKING') ?? false);
    $sizes=['yours'=>intval(\Synth\Bootstrap::config('CONVERSATIONS_YOUR_SIZE') ?? 0),'nearby'=>intval(\Synth\Bootstrap::config('CONVERSATIONS_NEARBY_SIZE') ?? 0)];
    if (!$quiet && max($sizes)<=0) return $candidates;
    $origin=synth_rechat_action_chain_origin($connection,$event,$proof['request'])['type'] ?? '';
    if ($origin==='social_task_progress') return $candidates;
    if ($quiet) {
        $context=synth_protocol_current_context($db,$event);
        if ($context && synth_rechat_player_sneaking($context['payload'])) return [];
    }
    $size=$sizes[in_array($origin,['input_text','input_audio'],true) ? 'yours' : 'nearby'];
    if ($size<=0) return $candidates;
    $spoken=[];
    foreach ([['role'=>'npc','identity'=>$proof['speaker']],...$history] as $entry) {
        if (($entry['role'] ?? '')==='npc' && ($key=synth_rechat_actor_key($entry['identity'] ?? []))!==null) $spoken[$key]=true;
    }
    if (count($spoken)<$size) return $candidates;
    return array_values(array_filter($candidates,static fn(array $candidate):bool=>isset($spoken[synth_rechat_actor_key($candidate['identity']) ?? ''])));
}

// Persist one responder per reserved request, before any profile globals, connector or speech work.
function synth_rechat_select_responder($db, array $event, ?string $pick = null): array
{
    return $db->withNativeRequestLock(static function($connection,array $owner) use($db,$event,$pick) {
        if ($owner!==$event) throw new LogicException('rechat_selection_owner_changed');
        if (!\Synth\Core\DbManager\Dao\SavepointDao::open($connection,'synth_rechat_selection')) throw new RuntimeException('rechat_selection_savepoint_failed');
        try {
            $proof=synth_rechat_completed_parent($db,$event);
            if ($proof===null) throw new LogicException('rechat_selection_parent_unavailable');
            $reservation=\Synth\Core\DbManager\Dao\RechatContinuationDao::current()->reservation($event['session_id'],$event['request_id'],$event['generation'],
                $event['context_sequence'],$event['turn_id'],$event['runtime_variant']);
            if ($reservation===null) throw new RuntimeException('rechat_selection_reservation_query_failed');
            if (!$reservation || $reservation['parent_request_id']!==$event['payload']['reply_to_request_id']
                || $reservation['parent_line_id']!==$event['payload']['reply_to_line_id']
                || !hash_equals($reservation['parent_response_sha256'],$proof['response_sha256'])) {
                throw new LogicException('rechat_selection_reservation_unavailable');
            }
            $selected=\Synth\Core\DbManager\Dao\RechatSelectionDao::current()->forRequest($event['session_id'],$event['request_id']);
            if ($selected===null) throw new RuntimeException('rechat_selection_replay_query_failed');
            if (!$selected) {
                $terminal=$reservation['terminal_reason']; $actorId=null; $npcId=null; $profileId=null; $identity=null;
                if (in_array($reservation['chain_terminal'],['private','no_candidate','ineligible'],true)) $terminal=$reservation['chain_terminal'];
                $role='terminal';
                if ($reservation['status']==='reserved' && $terminal===null) {
                    $candidates=synth_rechat_load_candidates($connection,$db,$event);
                    $history=\Synth\Core\DbManager\Dao\RechatSelectionDao::current()->chainHistory($reservation['chain_id'],$reservation['round_number']);
                    if ($history===null) throw new RuntimeException('rechat_selection_history_query_failed');
                    foreach ($history as &$entry) $entry['identity']=$entry['identity']===null ? null : json_decode($entry['identity'],true,flags:JSON_THROW_ON_ERROR);
                    unset($entry);
                    $candidates=synth_rechat_apply_limits($connection,$db,$event,$proof,$candidates,$history);
                    $plan=synth_rechat_candidate_plan($candidates,$proof,$reservation['mode'],$history,$pick);
                    $terminal=$plan['terminal_reason'];
                    if ($plan['candidate']!==null) {
                        $candidate=$plan['candidate']; $role='npc'; $terminal=null;
                        $actorId=$candidate['actor_identity_id']; $npcId=$candidate['npc_id'];
                        $profileId=$candidate['profile_id']; $identity=$candidate['identity'];
                        $policy=json_decode($reservation['policy'],true,flags:JSON_THROW_ON_ERROR);
                        $sinceNarrator=1; $lastRole=null;
                        foreach ($history as $entry) {
                            $lastRole=$entry['role'];
                            if ($lastRole==='narrator') $sinceNarrator=0;
                            elseif ($lastRole==='npc') ++$sinceNarrator;
                        }
                        if ($policy['random_narration'] && $lastRole!=='narrator'
                            && $sinceNarrator>=max(0,$policy['narration_cooldown']) && random_int(1,100)<=$policy['narration_chance']) {
                            try { $narratorProfileId=\Synth\Core\DbManager\Dao\ProfileDao::current($db)->lockNarratorProfile(); }
                            catch (\Throwable $error) { throw new RuntimeException('rechat_selection_narrator_query_failed',0,$error); }
                            if ($narratorProfileId!==null) { $role='narrator'; $profileId=$narratorProfileId; $actorId=null; $npcId=null; $identity=null; }
                        }
                    }
                }
                $selected=\Synth\Core\DbManager\Dao\RechatSelectionDao::current()->insert([$event['session_id'],$event['request_id'],$role,$actorId,$npcId,$profileId,
                     $identity===null ? null : json_encode($identity,JSON_THROW_ON_ERROR),$terminal]);
                if (!$selected) throw new RuntimeException('rechat_selection_insert_failed');
                if ($terminal!==null && !\Synth\Core\DbManager\Dao\RechatChainDao::current()->setTerminal($reservation['chain_id'],$terminal))
                    throw new RuntimeException('rechat_selection_terminal_failed');
            }
            $selected['identity']=$selected['identity']===null ? null : json_decode($selected['identity'],true,flags:JSON_THROW_ON_ERROR);
            if (!\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_selection')) throw new RuntimeException('rechat_selection_release_failed');
            return $selected;
        } catch (Throwable $error) {
            if (!\Synth\Core\DbManager\Dao\SavepointDao::rollbackTo($connection,'synth_rechat_selection')
                || !\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_selection')) throw new RuntimeException('rechat_selection_rollback_failed',0,$error);
            throw $error;
        }
    },2000);
}

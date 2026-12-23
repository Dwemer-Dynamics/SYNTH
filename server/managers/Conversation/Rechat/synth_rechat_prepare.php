<?php

require_once __DIR__.'/synth_rechat_selection.php';

// Overlay only the chosen profile's rechat controls; never load its connector or mutate profile globals here.
function synth_rechat_profile_policy(array $serverPolicy, array $candidate): array
{
    $metadata=is_array($candidate['profile_metadata'] ?? null) ? $candidate['profile_metadata'] : [];
    foreach (['RECHAT_H'=>'rounds','RECHAT_P'=>'probability'] as $key=>$field) {
        if (!array_key_exists($key,$metadata) || $metadata[$key]===null || $metadata[$key]==='') continue;
        if (!is_scalar($metadata[$key]) || !is_numeric($metadata[$key])) throw new LogicException('rechat_profile_policy_invalid');
        $serverPolicy[$field]=intval($metadata[$key]);
    }
    if (isset($metadata['RECHAT_ALLOW_ACTIONS']) && $metadata['RECHAT_ALLOW_ACTIONS']!=='') {
        $value=filter_var($metadata['RECHAT_ALLOW_ACTIONS'],FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        if ($value===null) throw new LogicException('rechat_profile_policy_invalid');
        $serverPolicy['allow_actions']=$value;
    }
    $serverPolicy['source_profile_id']=intval($candidate['profile_id']);
    $serverPolicy['source_actor_identity_id']=intval($candidate['actor_identity_id']);
    return $serverPolicy;
}

// Stored choices survive management changes; generation must refuse a deleted/rebound row, not choose someone else.
function synth_rechat_assert_live_selection($connection, array $event, array $selection): void
{
    if ($selection['role']==='terminal') return;
    if ($selection['role']==='npc') {
        $identity=$selection['identity'];
        try {
            $bound=\Synth\Core\DbManager\Dao\NpcDao::current()->lockRechatBinding(strval($event['session_id']),intval($selection['npc_id']),
                intval($selection['actor_identity_id']),intval($selection['profile_id']),strval($identity['form_id']),
                strval($identity['origin_plugin']),strval($identity['playthrough_id']),strval($event['runtime_variant']));
        } catch (\Throwable $error) {
            throw new RuntimeException('rechat_selection_binding_query_failed',0,$error);
        }
    } elseif ($selection['role']==='narrator') {
        try {
            $bound=\Synth\Core\DbManager\Dao\ProfileDao::current()->lockNarratorProfile(intval($selection['profile_id']))!==null;
        } catch (\Throwable $error) {
            throw new RuntimeException('rechat_selection_binding_query_failed',0,$error);
        }
    } else throw new LogicException('rechat_selection_role_invalid');
    if (!$bound) throw new LogicException('rechat_selected_binding_changed');
}

// The first continuation inherits its completed origin's pre-profile policy, never the current request's globals.
// $pick is the decision model's responder, asked before this lock is taken (NextSpeakerChoice).
function synth_rechat_prepare_continuation($db, array $event, ?string $pick = null): array
{
    return $db->withNativeRequestLock(static function($connection,array $owner) use($db,$event,$pick) {
        if ($owner!==$event) throw new LogicException('rechat_prepare_owner_changed');
        // Validate before cached choices, policy reads or reservation can bypass the candidate loader.
        if (in_array('dialogue.rechat.scene',$event['capabilities'] ?? [],true)
            || array_key_exists('scene_context_sequence',$event['payload'] ?? [])) {
            try {synth_rechat_scene_context_locked($connection,$event);}
            catch (SYNTHRechatSceneChanged $error) {
                // A normal stop still needs the exact completed parent line and route hashes.
                if (synth_rechat_completed_parent($db,$event)===null)
                    throw new LogicException('rechat_prepare_parent_unavailable');
                throw $error;
            }
        }
        if (!\Synth\Core\DbManager\Dao\SavepointDao::open($connection,'synth_rechat_prepare')) throw new RuntimeException('rechat_prepare_savepoint_failed');
        try {
            $proof=synth_rechat_completed_parent($db,$event);
            if ($proof===null) throw new LogicException('rechat_prepare_parent_unavailable');
            $origin=synth_rechat_action_chain_origin($connection,$event,$proof['request']);
            $chain=synth_rechat_find_chain($connection,$event,$origin['request_id']);
            $initialTerminal=null;
            if ($chain!==null) {
                $savedPolicy=json_decode($chain['policy'],true,flags:JSON_THROW_ON_ERROR);
                if ((!is_int($savedPolicy['source_profile_id'] ?? null) || $savedPolicy['source_profile_id']<1
                        || !is_int($savedPolicy['source_actor_identity_id'] ?? null) || $savedPolicy['source_actor_identity_id']<1)
                    && !in_array($chain['terminal_reason'],['private','no_candidate','ineligible'],true)) {
                    throw new LogicException('rechat_chain_policy_unproven');
                }
            }
            if ($chain===null) {
                if (($origin['type'] ?? '')==='trigger' && ($origin['payload']['kind'] ?? '')==='rechat') {
                    throw new LogicException('rechat_parent_reservation_missing');
                }
                $originCanonical=synth_protocol_canonical_json($origin);
                $saved=\Synth\Core\DbManager\Dao\DialogueOriginPolicyDao::current()->completedOriginPolicy([$event['session_id'],$origin['request_id'],$originCanonical,hash('sha256',$originCanonical)]);
                if ($saved===null) throw new RuntimeException('rechat_origin_policy_query_failed');
                if (!$saved) throw new LogicException('rechat_origin_policy_unavailable');
                $serverPolicy=json_decode($saved['policy'],true,flags:JSON_THROW_ON_ERROR);
                $socialOrigin=false;
                if (($origin['type'] ?? '')==='social_task_progress') {
                    require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_social_tasks.php';
                    if (!synth_social_arrival_parent_valid($connection,$origin))
                        throw new LogicException('social_rechat_origin_unavailable');
                    $socialOrigin=true;
                    // A user-requested errand receives exactly one recipient reply.
                    // Autonomous chatter settings cannot suppress it or grant actions.
                    $serverPolicy=['mode'=>'tight','rounds'=>1,'probability'=>100,'private'=>false,
                        'allow_actions'=>false,'random_narration'=>false,'narration_chance'=>0,'narration_cooldown'=>0];
                }
                $mode=$serverPolicy['mode'] ?? '';
                if (!in_array($mode,['tight','conversational','group','random'],true)
                    || !is_bool($serverPolicy['private'] ?? null)) throw new InvalidArgumentException('rechat_policy_invalid');
                if (!$serverPolicy['private']) {
                    $candidates=synth_rechat_apply_limits($connection,$db,$event,$proof,synth_rechat_load_candidates($connection,$db,$event),[]);
                    $plan=synth_rechat_initial_candidate_plan($candidates,$proof,$mode,$pick);
                    $serverPolicy['mode']=$plan['mode'];
                    $initialTerminal=$plan['terminal_reason'];
                    if ($plan['candidate']!==null) {
                        if ($socialOrigin) {
                            $serverPolicy['source_profile_id']=intval($plan['candidate']['profile_id']);
                            $serverPolicy['source_actor_identity_id']=intval($plan['candidate']['actor_identity_id']);
                        } else $serverPolicy=synth_rechat_profile_policy($serverPolicy,$plan['candidate']);
                    }
                } else $serverPolicy['mode']=$mode==='random' ? ['tight','conversational','group'][random_int(0,2)] : $mode;
            }
            $reservation=synth_rechat_reserve_continuation($db,$event,$chain===null ? $serverPolicy : [],$initialTerminal);
            $selection=synth_rechat_select_responder($db,$event,$pick);
            synth_rechat_assert_live_selection($connection,$event,$selection);
            $receipt=\Synth\Core\DbManager\Dao\RechatSelectionDao::current()->markPrepared($event['session_id'],$event['request_id']);
            if (!$receipt) throw new RuntimeException('rechat_prepare_receipt_failed');
            $selection['prepared_at']=$receipt['prepared_at'];
            if (!\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_prepare')) throw new RuntimeException('rechat_prepare_release_failed');
            return ['reservation'=>$reservation,'selection'=>$selection];
        } catch (Throwable $error) {
            if (!\Synth\Core\DbManager\Dao\SavepointDao::rollbackTo($connection,'synth_rechat_prepare')
                || !\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_rechat_prepare')) throw new RuntimeException('rechat_prepare_rollback_failed',0,$error);
            throw $error;
        }
    },2000);
}

// Downstream readers must consume a coordinated choice, never reserve, roll, or select on demand.
function synth_rechat_prepared_selection($db, array $event): array
{
    return $db->withNativeRequestLock(static function($connection,array $owner) use($db,$event) {
        if ($owner!==$event) throw new LogicException('rechat_prepared_owner_changed');
        $proof=synth_rechat_completed_parent($db,$event);
        if ($proof===null) throw new LogicException('rechat_prepared_parent_unavailable');
        $selection=\Synth\Core\DbManager\Dao\RechatSelectionDao::current()->preparedForOwner($event['session_id'],$event['request_id'],$event['generation'],
            $event['context_sequence'],$event['turn_id'],$event['runtime_variant']);
        if ($selection===null) throw new RuntimeException('rechat_prepared_selection_query_failed');
        if (!$selection || $selection['parent_request_id']!==$event['payload']['reply_to_request_id']
            || $selection['parent_line_id']!==$event['payload']['reply_to_line_id']
            || !hash_equals($selection['parent_response_sha256'],$proof['response_sha256'])) {
            throw new LogicException('rechat_prepared_selection_unavailable');
        }
        $policy=json_decode($selection['policy'],true,flags:JSON_THROW_ON_ERROR);
        if ($selection['role']!=='terminal') {
            if ($selection['status']!=='reserved'
                || in_array($selection['chain_terminal'],['private','no_candidate','ineligible'],true)) {
                throw new LogicException('rechat_prepared_chain_stopped');
            }
            if (!is_int($policy['source_profile_id'] ?? null) || $policy['source_profile_id']<1
                || !is_int($policy['source_actor_identity_id'] ?? null) || $policy['source_actor_identity_id']<1) {
                throw new LogicException('rechat_chain_policy_unproven');
            }
        }
        $selection['identity']=$selection['identity']===null ? null : json_decode($selection['identity'],true,flags:JSON_THROW_ON_ERROR);
        $selection['policy']=$policy;
        $selection['previous_speaker']=$proof['speaker'];
        synth_rechat_assert_live_selection($connection,$event,$selection);
        return $selection;
    },2000);
}

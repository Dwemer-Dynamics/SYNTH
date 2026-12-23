<?php

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

// A proven move ends this continuation; it does not authorize a new physical scene.
final class SYNTHRechatSceneChanged extends LogicException {}

// This refusal occurs before a round is consumed. A fresh serial request may follow delivery.
final class SYNTHRechatWaitForReceipt extends LogicException {}

// Action results need an upgraded peer. Admission proves the complete action ancestry before reservation.
function synth_rechat_can_prepare(array $event): bool
{
    return (in_array($event['type'] ?? '', ['input_text','input_audio'], true)
            || (($event['type'] ?? '') === 'action_result'
                && in_array('speech.rechat_actions.v1', $event['capabilities'] ?? [], true)))
        && !isset($event['payload']['intent'])
        && in_array('speech.rechat_prepare.v1', $event['capabilities'] ?? [], true)
        && \Synth\Managers\Conversation\ConversationManager::supportsRechatTiming($event);
}

// Resolve only the explicitly named scene under its actual request owner.
// Parent response proof and responder admission remain separate, mandatory gates.
function synth_rechat_scene_context($db, array $event): ?array
{
    return $db->withNativeRequestLock(static function($connection,array $owner) use($event) {
        if ($owner!==$event) throw new LogicException('rechat_scene_owner_changed');
        return synth_rechat_response_scene_locked($connection,$event);
    },2000);
}

// Action replies inherit the scene of their proven emitted action, not a later capture or the root audience.
// $ownFailed (delivery receipts only) admits this event's own failed, unrevoked execution; ancestors stay complete.
function synth_rechat_response_scene_locked($connection, array $event, bool $ownFailed = false): ?array
{
    if (!in_array('dialogue.rechat.scene',$event['capabilities'] ?? [],true)) return null;
    if (($event['type'] ?? '')==='action_result') {
        require_once __DIR__.'/synth_rechat_admission.php';
        $event=synth_rechat_action_chain_origin($connection,$event,$event,false,$ownFailed);
        $ownFailed=false;
    }
    if (!synth_protocol_owns_rechat($event)) return null;
    return synth_rechat_scene_context_locked($connection,$event,$ownFailed);
}

// Historical consumers already hold the live owner's lock; never impersonate an ancestor in request globals.
function synth_rechat_scene_context_locked($connection, array $event, bool $ownFailed = false): array
{
    if (!synth_protocol_owns_rechat($event) || !in_array('dialogue.rechat.scene',$event['capabilities'] ?? [],true)
        || !is_int($event['payload']['scene_context_sequence'] ?? null)
        || $event['payload']['scene_context_sequence']<=($event['context_sequence'] ?? 0))
        throw new LogicException('rechat_scene_reference_invalid');
    $canonical=synth_protocol_canonical_json($event);
    $row=\Synth\Core\DbManager\Dao\RuntimeContextDao::current()->sceneContext([$event['session_id'],$event['generation'],$event['payload']['scene_context_sequence'],$event['turn_id'],
         $event['request_id'],$canonical,$event['payload']['reply_to_request_id'],$event['context_sequence'],
         hash('sha256',$canonical),$event['runtime_variant'],$ownFailed ? 't' : 'f']);
    if ($row===null) throw new RuntimeException('rechat_scene_query_failed');
    if (!$row) throw new LogicException('rechat_scene_unavailable');
    $payload=json_decode($row['context_payload'],true,flags:JSON_THROW_ON_ERROR);
    $previous=json_decode($row['previous_context'],true,flags:JSON_THROW_ON_ERROR);
    $parent=json_decode($row['parent_event'],true,flags:JSON_THROW_ON_ERROR);
    $root=json_decode($row['root_context'],true,flags:JSON_THROW_ON_ERROR);
    if (($parent['type'] ?? '')==='action_result') {
        require_once __DIR__.'/synth_rechat_admission.php';
        $origin=synth_rechat_action_chain_origin($connection,$event,$parent);
        $sequence=$origin['payload']['scene_context_sequence'] ?? $event['context_sequence'];
        if (!is_int($sequence) || $sequence>=$event['payload']['scene_context_sequence'])
            throw new LogicException('rechat_scene_unavailable');
        $row=\Synth\Core\DbManager\Dao\RuntimeContextDao::current()->previousSnapshotContext($event['session_id'],$event['generation'],$sequence,
            $event['payload']['scene_context_sequence']);
        if ($row===null) throw new RuntimeException('rechat_scene_query_failed');
        if (!$row) throw new LogicException('rechat_scene_unavailable');
        $previous=json_decode($row['context_payload'],true,flags:JSON_THROW_ON_ERROR);
    }
    // Normalize only reference spelling; labels and actor names do not establish physical identity.
    $sceneKey=static function(array $context): ?array {
        $world=$context['world'] ?? [];
        $scene=$world['scene'] ?? null;
        if (!is_array($scene) || !is_bool($world['interior'] ?? null)) return null;
        $key=[$world['interior']];
        foreach (['cell','worldspace'] as $kind) {
            $ref=$scene[$kind] ?? null;
            if ($kind==='worldspace' && $world['interior']) {
                if ($ref!==null) return null;
                $key[]=null; continue;
            }
            if (!is_array($ref) || !is_string($ref['form_id'] ?? null) || !is_string($ref['origin_plugin'] ?? null)
                || $ref['form_id']==='0x00000000' || $ref['origin_plugin']==='') return null;
            $key[]=[strtoupper($ref['form_id']),strtolower($ref['origin_plugin'])];
        }
        return $key;
    };
    $scene=$sceneKey($payload);
    $previousScene=$sceneKey($previous);
    $player=synth_rechat_actor_key($payload['player'] ?? []);
    $target=synth_rechat_actor_key($payload['target'] ?? []);
    if ($scene===null || $previousScene===null
        || $player===null || $player!==synth_rechat_actor_key($previous['player'] ?? [])
        || $target===null || $target!==synth_rechat_actor_key($event['payload']['actor'] ?? [])
        || !in_array($payload['audience_observation'] ?? '',['complete','partial'],true))
        throw new LogicException('rechat_scene_changed');
    if ($scene!==$previousScene) throw new SYNTHRechatSceneChanged('rechat_scene_changed');
    $hearers=null;
    $policy = synth_rechat_root_policy_locked($connection, $event, $parent);
    $rootAudience = synth_rechat_policy_audience($policy);
    $deactivatedKeys = [];
    try {
        $playthroughId = strval($payload['playthrough_id'] ?? ($payload['player']['playthrough_id'] ?? ''));
        if ($playthroughId !== '') {
            $deactivatedKeys = \Synth\Core\DbManager\Dao\ActorActivationDao::current()->deactivatedActorKeys(
                $playthroughId, strval($event['session_id'] ?? ''), intval($event['generation'] ?? 0)
            );
        }
    } catch (\Throwable) {
        $deactivatedKeys = [];
    }
    // Preserve the hearing payload for prompts, actions and history. Only speaker ranking reads this intersection.
    // A private object NPC root never attaches a shared conversation group.
    $speakers = [];
    $rootPrivateObject = false;
    $rootTarget = is_array($root['target'] ?? null) ? $root['target'] : null;
    if ($rootTarget !== null
        && is_string($rootTarget['form_id'] ?? null) && $rootTarget['form_id'] !== ''
        && is_string($rootTarget['origin_plugin'] ?? null) && $rootTarget['origin_plugin'] !== ''
        && is_string($rootTarget['playthrough_id'] ?? null) && $rootTarget['playthrough_id'] !== '') {
        $privateRootResult = @pg_query_params($connection,
            "SELECT 1 FROM public.core_npc n
              JOIN public.core_actor_identity a ON a.id = n.actor_identity_id
             WHERE a.game = 'fo4' AND upper(a.full_form_id) = upper($1) AND lower(a.origin_plugin) = lower($2) AND a.playthrough_id = $3
               AND n.object_binding IS NOT NULL
               AND jsonb_typeof(n.metadata) = 'object'
               AND n.metadata->'private' = 'true'::jsonb
             LIMIT 1",
            [$rootTarget['form_id'], $rootTarget['origin_plugin'], $rootTarget['playthrough_id']]);
        if ($privateRootResult === false) throw new RuntimeException('rechat_scene_query_failed');
        $rootPrivateObject = pg_num_rows($privateRootResult) > 0;
    }
    if (!$rootPrivateObject && (isset($policy['rechat_roster']) || (intval($policy['manual_group'] ?? 0) === 1 && $rootAudience === null))) {
        $roster = isset($policy['rechat_roster']) ? json_decode($policy['rechat_roster'], true, flags: JSON_THROW_ON_ERROR)
            : array_merge([$root['target']], $root['audience'] ?? []);
        $speakers['group_speakers'] = synth_rechat_group_speakers($roster, $root, $payload, $deactivatedKeys);
    }
    if ($rootAudience!==null) {
        // Everyone keeps the root group but not Close's 200-unit bound; the fresh capture's own range applies.
        $payload=synth_rechat_close_audience($root,$payload,$rootAudience==='close',$deactivatedKeys);
        if ($payload===null) throw new SYNTHRechatSceneChanged('rechat_close_listener_departed');
        // Canonical keys of the projected hearers; history persists their snapshot-aligned identity IDs.
        $hearers=[];
        foreach (array_merge([$payload['target']],$payload['audience']) as $actor) $hearers[]=synth_rechat_actor_key($actor);
    }
    return ['payload'=>$payload,'player'=>$payload['player'],'target'=>$payload['target'],
        'scene_context_sequence'=>$event['payload']['scene_context_sequence']]+$speakers+($hearers===null ? [] : ['close_hearers'=>$hearers]);
}

// Membership cannot grant hearing. A recycled runtime reference must still carry its original save identity.
function synth_rechat_group_speakers(array $roster, array $root, array $fresh, array $deactivatedKeys = []): array
{
    $chosen = [];
    foreach ($roster as $member) $chosen[synth_rechat_actor_key($member)] = true;
    $heard = [];
    foreach (array_merge([$root['target']], $root['audience'] ?? []) as $actor) {
        $key = synth_rechat_actor_key($actor);
        if (isset($chosen[$key]) && !isset($deactivatedKeys[$key])) $heard[$key] = $actor['runtime_actor_id'] ?? '';
    }
    $eligible = [];
    foreach ($fresh['audience'] ?? [] as $actor) {
        $key = synth_rechat_actor_key($actor);
        if (isset($heard[$key]) && !isset($deactivatedKeys[$key]) && $heard[$key] === ($actor['runtime_actor_id'] ?? '')) $eligible[$key] = true;
    }
    return $eligible;
}

// Close semantics follow the chain root's frozen execution mode; a continuation's own STANDARD mode
// cannot prove them. The caller holds the live owner's lock and supplies its proven parent request.
function synth_rechat_close_root_locked($connection, array $event, array $parent): bool
{
    return synth_rechat_root_audience_locked($connection,$event,$parent)==='close';
}

// The proven chain root's captured-group audience: 'close' (frozen Close mode), 'everyone' (the root's canonical
// explicit public intent) or null for an ordinary root, whose continuations keep their existing fresh audience.
function synth_rechat_root_audience_locked($connection, array $event, array $parent): ?string
{
    return synth_rechat_policy_audience(synth_rechat_root_policy_locked($connection,$event,$parent));
}

// Keep the original public audience rules independent of manual speaker selection.
function synth_rechat_policy_audience(array $row): ?string
{
    if ($row['execution_mode']==='CLOSE') return 'close';
    return $row['audience_intent']==='everyone' && in_array($row['execution_mode'],['STANDARD','SHOUT'],true) ? 'everyone' : null;
}

// An ordinary action reply or owned rechat has no policy of its own: it inherits the frozen policy of its
// proven chain root, never its own payload, the current target or a live scene. Missing proof throws.
// $ownFailed (delivery receipts only) admits the origin's own failed, unrevoked execution; ancestors stay complete.
function synth_rechat_inherited_policy_locked($connection, array $origin, bool $ownFailed = false): array
{
    if (($origin['type'] ?? '')==='action_result')
        return synth_rechat_root_policy_locked($connection,$origin,$origin,$ownFailed);
    $proof=synth_rechat_completed_parent_evidence($connection,$origin,$ownFailed);
    if ($proof===null) throw new LogicException('rechat_parent_unavailable');
    return synth_rechat_root_policy_locked($connection,$origin,$proof['request']);
}

// The proven chain root's saved dialogue policy row (execution_mode, audience_intent) under the caller's lock.
function synth_rechat_root_policy_locked($connection, array $event, array $parent, bool $ownFailed = false): array
{
    require_once __DIR__.'/synth_rechat_admission.php';
    $origin=synth_rechat_action_chain_origin($connection,$event,$parent,false,$ownFailed);
    $root=$origin['request_id'] ?? null;
    if (($origin['type'] ?? '')==='trigger' && ($origin['payload']['kind'] ?? '')==='rechat') {
        $chain=synth_rechat_find_chain($connection,$event,strval($root));
        if ($chain===null) throw new LogicException('rechat_parent_reservation_missing');
        $root=$chain['root_request_id'];
    }
    $row=\Synth\Core\DbManager\Dao\DialogueOriginPolicyDao::current()->rootMode($event['session_id'],$root,$event['generation'],$event['turn_id'],$event['context_sequence']);
    if ($row===null) throw new RuntimeException('rechat_root_mode_query_failed');
    // Admission already requires the root's saved policy; its absence cannot fall back to a wider mode.
    if (!$row) throw new LogicException('rechat_root_policy_unavailable');
    return $row;
}

// Request-level form for prompt policy: only an owned continuation with a completed parent can inherit Close.
function synth_rechat_close_root($db, array $event): bool
{
    return synth_rechat_root_audience($db,$event)==='close';
}

// Request-level root audience ('close', 'everyone' or null) under the live owner's lock.
function synth_rechat_root_audience($db, array $event): ?string
{
    if (!synth_protocol_owns_rechat($event)) return null;
    return $db->withNativeRequestLock(static function($connection,array $owner) use($event) {
        if ($owner!==$event) throw new LogicException('rechat_root_owner_changed');
        // Without completed parent proof no continuation can be prepared, so there is nothing to inherit.
        $proof=synth_rechat_completed_parent_evidence($connection,$event);
        return $proof===null ? null : synth_rechat_root_audience_locked($connection,$event,$proof['request']);
    },2000);
}

// True when a captured context shows the player sneaking.
function synth_rechat_player_sneaking(array $context): bool
{
    $key=synth_rechat_actor_key(is_array($context['player'] ?? null) ? $context['player'] : []);
    if ($key===null) return false;
    $matched=false;
    foreach (is_array($context['actor_states'] ?? null) ? $context['actor_states'] : [] as $state) {
        if (!is_array($state)) continue;
        $stateKey=synth_rechat_actor_key(is_array($state['actor'] ?? null) ? $state['actor'] : []);
        if ($stateKey!==$key) continue;
        $matched=true;
        if (($state['sneaking'] ?? null)===true) return true;
    }
    return !$matched && ($context['player']['sneaking'] ?? null)===true;
}

// One bounded Close hearing projection for candidates, prompts, routes and history: the root capture's
// target/audience, narrowed to fresh available actors (same life/posture exclusions as candidates)
// whose body-measured player distance is at most 200 (100 when player sneaking is present in context)
// and, when coordinates are present, whose mutual distance to the speaker ($fresh['target']) is also
// at most that range. An Everyone root ($closeRange false) uses the same narrowing to members of the
// fresh capture's audience without the Close distance bound; the fresh target alone is not proof that
// it still hears.
// A fresh scene never adds a newcomer. Missing or ambiguous state is not hearing evidence.
// Returns null when the previous speaker itself is no longer such a hearer.
function synth_rechat_close_audience(array $root, array $fresh, bool $closeRange = true, array $deactivatedKeys = []): ?array
{
    require_once __DIR__.'/synth_rechat_selection.php';
    $captured=[]; $states=[]; $present=[];
    foreach (array_merge([$root['target'] ?? null],$root['audience'] ?? []) as $actor) {
        if (is_array($actor) && ($key=synth_rechat_actor_key($actor))!==null) $captured[$key]=true;
    }
    foreach (is_array($fresh['audience'] ?? null) ? $fresh['audience'] : [] as $actor) {
        if (is_array($actor) && ($key=synth_rechat_actor_key($actor))!==null) $present[$key]=true;
    }
    foreach (is_array($fresh['actor_states'] ?? null) ? $fresh['actor_states'] : [] as $state) {
        $key=is_array($state) ? synth_rechat_actor_key(is_array($state['actor'] ?? null) ? $state['actor'] : []) : null;
        if ($key!==null) $states[$key]=array_key_exists($key,$states) ? null : $state;
    }
    $playerKey=synth_rechat_actor_key(is_array($fresh['player'] ?? null) ? $fresh['player'] : []);
    $maxRange=$closeRange && (synth_rechat_player_sneaking($root) || synth_rechat_player_sneaking($fresh)) ? 100.0 : 200.0;
    $readPosition=static function(array $state): array {
        if (!array_key_exists('position',$state) || $state['position']===null) {
            return ['status'=>'absent','coords'=>null];
        }
        $pos=$state['position'];
        if (!is_array($pos)) return ['status'=>'invalid','coords'=>null];
        $coords=[];
        foreach (['x','y','z'] as $axis) {
            $value=$pos[$axis] ?? null;
            if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)) {
                return ['status'=>'invalid','coords'=>null];
            }
            $coords[]=(float)$value;
        }
        return ['status'=>'valid','coords'=>$coords];
    };
    $targetKey=is_array($fresh['target'] ?? null) ? synth_rechat_actor_key($fresh['target']) : null;
    $targetState=$targetKey===null ? null : ($states[$targetKey] ?? null);
    $speakerPos=is_array($targetState) ? $readPosition($targetState) : ['status'=>'absent','coords'=>null];
    $hears=static function($actor) use($captured,$states,$present,$playerKey,$closeRange,$maxRange,$targetKey,$speakerPos,$readPosition,$deactivatedKeys): bool {
        $key=is_array($actor) ? synth_rechat_actor_key($actor) : null;
        $state=$key===null ? null : ($states[$key] ?? null);
        $distance=$state['distance'] ?? null;
        if ($key===null || $key===$playerKey || isset($deactivatedKeys[$key]) || !isset($captured[$key]) || !is_array($state)
            || !synth_rechat_state_available($state)) return false;
        if (!$closeRange) return isset($present[$key]);
        if ((!is_int($distance) && !is_float($distance)) || !is_finite((float)$distance)
            || $distance<0 || $distance>$maxRange) return false;
        $pos=$readPosition($state);
        if ($pos['status']==='invalid' || $speakerPos['status']==='invalid') return false;
        if ($key===$targetKey) return true;
        if ($speakerPos['status']==='absent' && $pos['status']==='absent') return true;
        if ($speakerPos['status']!=='valid' || $pos['status']!=='valid') return false;
        $squared=0.0;
        for ($i=0;$i<3;++$i) {
            $delta=$speakerPos['coords'][$i]-$pos['coords'][$i];
            $squared+=$delta*$delta;
        }
        return is_finite($squared) && $squared<=$maxRange*$maxRange;
    };
    if ($playerKey===null || !$hears($fresh['target'] ?? null)) return null;
    $fresh['audience']=array_values(array_filter(is_array($fresh['audience'] ?? null) ? $fresh['audience'] : [],$hears));
    $fresh['actor_states']=array_values(array_filter(is_array($fresh['actor_states'] ?? null) ? $fresh['actor_states'] : [],
        static fn($state): bool=>is_array($state) && is_array($state['actor'] ?? null)
            && (synth_rechat_actor_key($state['actor'])===$playerKey || $hears($state['actor']))));
    return $fresh;
}

// Everyone's first claim: the non-player responder must be a captured audience member with one available
// captured state in an attested capture. The native adapter always reports audience quality; a legacy or
// unavailable audience cannot prove a public hearer.
function synth_rechat_everyone_responder(array $payload): bool
{
    return in_array($payload['audience_observation'] ?? null,['complete','partial'],true)
        && synth_rechat_close_audience($payload,$payload,false)!==null;
}

// Canonical keys preserve case-sensitive save identity; labels never grant actor ownership.
function synth_rechat_actor_key(array $actor): ?string
{
    foreach (['form_id','origin_plugin','playthrough_id'] as $field) {
        if (!is_string($actor[$field] ?? null) || $actor[$field]==='') return null;
    }
    return strtoupper($actor['form_id']).'|'.strtolower($actor['origin_plugin']).'|'.$actor['playthrough_id'];
}

// A route may use a unique captured label or a captured reference, never a latest/global NPC lookup.
function synth_rechat_resolve_listener(array $speaker, array $metadata, array $context): array
{
    $unknown=['availability'=>'unavailable','listener'=>null];
    $speakerKey=synth_rechat_actor_key($speaker);
    if ($speakerKey===null) return $unknown;
    $label=trim(strval($metadata['listener'] ?? $metadata['metadata']['listener'] ?? ''));
    $form=trim(strval($metadata['listener_formid'] ?? $metadata['metadata']['listener_formid'] ?? ''));
    $plugin=trim(strval($metadata['listener_plugin'] ?? $metadata['metadata']['listener_plugin'] ?? ''));
    if (($label==='' && $form==='') || strlen($label)>256 || !mb_check_encoding($label,'UTF-8')
        || in_array(strtolower($label),['__player_text_only','__player_tts'],true)
        || (strtolower($label)==='the narrator' && $form==='')
        || ($form!=='' && !preg_match('/^0x[0-9a-f]{8}$/iD',$form))
        || ($plugin!=='' && $form==='')) return $unknown;
    $playerAlias=in_array(strtolower($label),['player','sole survivor','the sole survivor'],true);
    $actors=$playerAlias && $form==='' ? [$context['player'] ?? null]
        : array_merge([$context['player'] ?? null,$context['target'] ?? null],$context['audience'] ?? []);
    $matches=[];
    foreach ($actors as $actor) {
        if (!is_array($actor) || ($actor['playthrough_id'] ?? null)!==$speaker['playthrough_id']) continue;
        $key=synth_rechat_actor_key($actor);
        if ($key===null || ($form!=='' && strcasecmp($form,$actor['form_id'])!==0)
            || ($plugin!=='' && strcasecmp($plugin,$actor['origin_plugin'])!==0)
            || ($label!=='' && !($playerAlias && $key===synth_rechat_actor_key($context['player'] ?? []))
                && strcasecmp($label,trim($actor['display_name'] ?? ''))!==0)) continue;
        $matches[$key]=$actor;
    }
    if (count($matches)>1) return ['availability'=>'ambiguous','listener'=>null];
    if (count($matches)!==1 || isset($matches[$speakerKey])) return $unknown;
    return ['availability'=>'addressed','listener'=>reset($matches)];
}

// Correlate text-only and voiced lines alike; conflicting IDs must never join history to another sentence.
function synth_rechat_route_utterance(array $line, array $metadata): ?string
{
    if (array_key_exists('speech',$line['payload'] ?? [])
        && (!is_string($line['payload']['speech']['utterance_id'] ?? null)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$line['payload']['speech']['utterance_id']))) {
        throw new LogicException('dialogue_route_utterance_invalid');
    }
    $ids=[];
    foreach ([$line['payload']['speech']['utterance_id'] ?? null,$metadata['utterance_id'] ?? null,
        $metadata['metadata']['utterance_id'] ?? null] as $id) {
        if ($id===null || $id==='') continue;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$id)) {
            throw new LogicException('dialogue_route_utterance_invalid');
        }
        $ids[$id]=true;
    }
    if (count($ids)>1) throw new LogicException('dialogue_route_utterance_mismatch');
    return $ids===[] ? null : strval(array_key_first($ids));
}

// Direct player replies have an authoritative initiator even when the model omits its listener.
// Keep rechat, ambiguous names, and explicit reference failures fail-closed.
function synth_response_listener_route(array $speaker, array $metadata, array $context, array $event, bool $spectating = false): array
{
    $route=synth_rechat_resolve_listener($speaker,$metadata,$context);
    // Resolve first so a shared name stays ambiguous. Never fall back to a player listener.
    if ($spectating) {
        return strcasecmp($route['listener']['form_id'] ?? '', '0x00000014') === 0
            ? ['availability'=>'unavailable','listener'=>null] : $route;
    }
    if ($route['availability']!=='unavailable'
        || !in_array($event['type'] ?? '',['input_text','input_audio'],true)
        || synth_protocol_owns_rechat($event)) return $route;
    $label=strtolower(trim(strval($metadata['listener'] ?? $metadata['metadata']['listener'] ?? '')));
    if (strlen($label)>256 || !mb_check_encoding($label,'UTF-8')) return $route;
    foreach (['listener_formid','listener_plugin'] as $field) {
        if (trim(strval($metadata[$field] ?? $metadata['metadata'][$field] ?? ''))!=='') return $route;
    }
    if (str_starts_with($label,'__') || $label==='the narrator') return $route;
    $player=$context['player'] ?? [];
    $speakerKey=synth_rechat_actor_key($speaker);
    if ($speakerKey===null || $speakerKey!==synth_rechat_actor_key($context['target'] ?? [])
        || synth_rechat_actor_key($player)===null || $speakerKey===synth_rechat_actor_key($player)
        || ($player['form_id'] ?? '')!=='0x00000014'
        || ($player['playthrough_id'] ?? null)!==($speaker['playthrough_id'] ?? null)) return $route;
    return ['availability'=>'addressed','listener'=>$player];
}

// Validate an explicit direction inside the captured scene. Never pick a bystander for a missing listener.
function synth_director_direction_verified(object $db, array $event, array $speaker, array $metadata, array $context, array $route): bool
{
    require_once __DIR__.'/synth_rechat_selection.php';
    $listener = $route['listener'] ?? [];
    $from = synth_rechat_actor_key($speaker);
    $to = synth_rechat_actor_key($listener);
    $quality = $context['audience_observation'] ?? '';
    if (!in_array('dialogue.listener_identity', $event['capabilities'] ?? [], true)
        || !in_array('dialogue.turn_ownership', $event['capabilities'] ?? [], true)
        || !in_array($quality, ['complete','partial'], true)
        || count($context['audience'] ?? []) > 16 || count($context['actor_states'] ?? []) > 16
        || ($route['availability'] ?? '') !== 'addressed' || !$from || !$to || $from === $to
        || strcasecmp($speaker['form_id'], '0x00000014') === 0 || strcasecmp($listener['form_id'], '0x00000014') === 0
        || $speaker['playthrough_id'] !== ($context['player']['playthrough_id'] ?? null)
        || $listener['playthrough_id'] !== $speaker['playthrough_id']) return false;

    $target = synth_rechat_actor_key($context['target'] ?? []);
    if (in_array($event['type'], ['input_text','input_audio'], true) && $from !== $target) return false;
    if ($event['type'] === 'action_result') {
        $owner = synth_protocol_response_actor_identity($db, $event,
            ['target' => $context['target'] ?? null, 'payload' => $context]);
        if ($owner === null || synth_rechat_actor_key($owner) !== $from) return false;
    }
    foreach (['listener','listener_formid','listener_plugin'] as $field) {
        if (!is_string($metadata[$field] ?? '') || !is_string($metadata['metadata'][$field] ?? '')) return false;
        if (isset($metadata[$field], $metadata['metadata'][$field])
            && $metadata[$field] !== $metadata['metadata'][$field]) return false;
    }
    $form = trim((string)($metadata['listener_formid'] ?? $metadata['metadata']['listener_formid'] ?? ''));
    $label = strtolower(trim((string)($metadata['listener'] ?? $metadata['metadata']['listener'] ?? '')));
    if (($quality === 'partial' && $form === '')
        || in_array($label, ['player','the player','sole survivor','the sole survivor','player character'], true)) return false;
    $present = [];
    foreach ($context['audience'] ?? [] as $actor) {
        $key = synth_rechat_actor_key($actor);
        if ($key === null || isset($present[$key])) return false;
        $present[$key] = true;
    }
    foreach ([$from, $to] as $key) {
        if ($key !== $target && !isset($present[$key])) return false;
        $matches = array_filter($context['actor_states'] ?? [],
            static fn($state) => synth_rechat_actor_key($state['actor'] ?? []) === $key);
        if (count($matches) !== 1 || !synth_rechat_state_available(reset($matches))) return false;
    }
    return true;
}

// Only negotiated clients receive the listener resolved from the request's immutable scene.
function synth_rechat_listener_wire(array $event, array $line, array $route, string $wire): string
{
    if (array_key_exists('listener',$line['payload'])) throw new LogicException('Dialogue listener must come from canonical routing');
    if (($event['protocol_version'] ?? null)!==2
        || !in_array('dialogue.listener_identity',$event['capabilities'] ?? [],true)
        || !in_array('dialogue.turn_ownership',$event['capabilities'] ?? [],true)
        || ($route['availability'] ?? '')!=='addressed') return $wire;
    $line['payload']['listener']=array_intersect_key($route['listener'],
        array_flip(['form_id','origin_plugin','playthrough_id','display_name']));
    return json_encode($line,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
}

// Cheap pre-checks before a receipt enrolment is attempted: a v2 ordinary origin that negotiated delivery receipts,
// an explicit NPC speech lane and a placed speaker other than the captured player. Narrator, generated player speech
// (speech_role player) and /talk never qualify. enrollEmittedLine repeats every check against the stored rows.
function synth_rechat_receipt_candidate(array $event, array $metadata, array $speaker, array $context): bool
{
    require_once dirname(__DIR__, 3).'/core/dbmanager/dao/UtteranceDao.php';
    if (($metadata['speech_role'] ?? null)!=='npc' || isset($speaker['kind'])
        || !\Synth\Core\DbManager\Dao\UtteranceDao::ordinaryOrigin($event,\Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS)) return false;
    $key=synth_rechat_actor_key($speaker);
    return $key!==null && $key!==synth_rechat_actor_key($context['player'] ?? []);
}

// Persist the final wire-line hash before emission; pending rows alone never prove delivered dialogue.
// An explicit claimed owner (v2 API) takes the same lock without request globals; legacy callers pass none.
function synth_rechat_record_emitted_route($db, array $event, string $wire, array $metadata, ?SYNTHClaimedRequest $claimed = null): string
{
    if ($claimed!==null && $claimed->event!==$event) throw new LogicException('Dialogue route owner mismatch');
    $line=json_decode($wire,true,flags:JSON_THROW_ON_ERROR);
    if (($line['type'] ?? '')!=='dialogue' || ($line['protocol_version'] ?? null)!==2
        || !is_array($line['payload']['speaker'] ?? null)) throw new LogicException('Invalid dialogue route line');
    foreach (['request_id','turn_id','generation','context_sequence','runtime_variant'] as $field) {
        if (($line[$field] ?? null)!==($event[$field] ?? null)) throw new LogicException('Dialogue route owner mismatch');
    }
    $record=static function($connection,array $owner) use($db,$event,$line,$wire,$metadata) {
        if ($owner!==$event) throw new LogicException('Dialogue route owner changed');
        $canonical=synth_protocol_canonical_json($event);
        $row=\Synth\Core\DbManager\Dao\RequestExecutionDao::current()->runningContext([$event['session_id'],$event['request_id'],$event['context_sequence'],$canonical,hash('sha256',$canonical),
             $event['generation'],$event['turn_id'],$event['runtime_variant']]);
        if ($row===null) throw new RuntimeException('Unable to verify dialogue route owner');
        if (!$row) throw new LogicException('Dialogue route canonical owner unavailable');
        $context=json_decode($row['context_payload'],true,flags:JSON_THROW_ON_ERROR);
        $scene=synth_rechat_response_scene_locked($connection,$event);
        if ($scene!==null) $context=$scene['payload'];
        $speaker=$line['payload']['speaker'];
        $speakerKey=synth_rechat_actor_key($speaker);
        if (synth_protocol_owns_rechat($event)) {
            require_once __DIR__.'/synth_rechat_prepare.php';
            $selection=synth_rechat_prepared_selection($db,$event);
            $allowed=$selection['role']==='npc'
                ? synth_protocol_canonical_json($speaker)===synth_protocol_canonical_json($selection['identity'])
                : ($selection['role']==='narrator' && ($speaker['kind'] ?? '')==='narrator' && ($speaker['id'] ?? '')==='narrator'
                    && !array_intersect(['form_id','origin_plugin','playthrough_id'],array_keys($speaker)));
            if (!$allowed) throw new LogicException('rechat_emission_speaker_not_selected');
        }
        if ($speakerKey===null) {
            if (($speaker['kind'] ?? '')!=='narrator' || ($speaker['id'] ?? '')!=='narrator') {
                throw new LogicException('Dialogue route speaker unavailable');
            }
        } else {
            $found=false;
            foreach (array_merge([$context['player'] ?? null,$context['target'] ?? null],$context['audience'] ?? []) as $actor) {
                if (is_array($actor) && synth_rechat_actor_key($actor)===$speakerKey) $found=true;
            }
            if (!$found) throw new LogicException('Dialogue route speaker outside captured context');
        }
        $spectating = false;
        $privateObjectSpeaker = $speakerKey !== null && synth_protocol_is_private_object_npc($db, $speaker);
        if (($event['payload']['kind'] ?? '')==='bored' && in_array('dialogue.ambient_npc',$event['capabilities'] ?? [],true)) {
            require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_ambient_npc.php';
            if (synth_ambient_npc_projection($event)===null) throw new LogicException('ambient_origin_not_prepared');
            $ambient=synth_ambient_npc_prepare($db,$event);
            if ($ambient===null || synth_protocol_canonical_json($speaker)!==synth_protocol_canonical_json($ambient['speaker']))
                throw new LogicException('ambient_emission_speaker_not_selected');
            $route=['availability'=>'addressed','listener'=>$ambient['listener']];
        } else {
            $npc = $speakerKey !== null && $speakerKey !== synth_rechat_actor_key($context['player'] ?? []);
            $projected = $npc && \Synth\Managers\ContextManager\Spectator::npcTurn();
            $spectating = $projected || ($npc && \Synth\Managers\ContextManager\Spectator::protects($db, $event));
            $routeContext = $privateObjectSpeaker ? ['player' => $context['player'] ?? null, 'target' => $context['target'] ?? null, 'audience' => []] : $context;
            // A prepared player line cannot become NPC dialogue by dropping its listener. Recover the
            // original input fallback only for turns that started outside the projected scene.
            $route = $projected ? synth_rechat_resolve_listener($speaker, $metadata, $routeContext)
                : synth_response_listener_route($speaker, $metadata, $routeContext, $event);
            $form = trim((string) ($metadata['listener_formid'] ?? $metadata['metadata']['listener_formid'] ?? ''));
            if ($spectating && (($line['payload']['native_turn'] ?? false) === true
                || strcasecmp($form, '0x00000014') === 0
                || strcasecmp($route['listener']['form_id'] ?? '', '0x00000014') === 0)) {
                throw new SYNTHProtocolCancelled('request_cancelled');
            }
        }
        // Resolve continuations from the proven root under the same owner lock as publication.
        $direct = in_array($event['type'], ['input_text','input_audio'], true)
            && ($event['payload']['control']['mode'] ?? '') === 'DIRECTOR';
        $child = synth_protocol_owns_rechat($event) || ($event['type'] ?? '') === 'action_result';
        if (($direct || $child) && ($spectating || \Synth\Managers\ContextManager\Spectator::npcTurn()
            || \Synth\Managers\ContextManager\Spectator::protects($db, $event))) {
            if (($direct || synth_rechat_inherited_policy_locked($connection, $event)['execution_mode'] === 'DIRECTOR')
                && (!$spectating || !synth_director_direction_verified($db, $event, $speaker, $metadata, $context, $route))) {
                throw new SYNTHProtocolCancelled('request_cancelled');
            }
        }
        $wire=synth_rechat_listener_wire($event,$line,$route,$wire);
        $wire=\Synth\Managers\ContextManager\Spectator::markPlayerDirected($db,$event,$wire,
            $speakerKey!==null && $speakerKey!==synth_rechat_actor_key($context['player'] ?? []),$route,$metadata);
        $utterance=synth_rechat_route_utterance($line,$metadata);
        if ($utterance!==null) {
            $existing=\Synth\Core\DbManager\Dao\DialogueRouteDao::current()->forUtterance($event['session_id'],$event['request_id'],$utterance);
            if ($existing===null) throw new RuntimeException('Unable to verify dialogue utterance uniqueness');
            if ($existing && $existing['line_id']!==$line['line_id']) throw new LogicException('dialogue_route_utterance_reused');
        }
        $persist=static function(string $wire) use($connection,$event,$line,$speaker,$route,$utterance,$spectating): void {
            $result=\Synth\Core\DbManager\Dao\DialogueRouteDao::current()->persist([$event['session_id'],$event['request_id'],$line['line_id'],hash('sha256',$wire),$event['generation'],
                 $event['context_sequence'],json_encode($speaker,JSON_THROW_ON_ERROR),$route['availability'],
                 $route['listener']===null ? null : json_encode($route['listener'],JSON_THROW_ON_ERROR),$utterance,$spectating ? 't' : 'f']);
            if ($result===null) throw new RuntimeException('Unable to persist dialogue route');
            if (!$result) throw new LogicException('Conflicting dialogue route replay');
        };
        // Ordinary delivery receipts: an NPC line of an admitted ordinary origin carries receipt_required only when
        // the marked final wire, its route and its generated utterance commit together in this transaction. Any
        // enrolment refusal (an unregistered identity, a dynamic reference, unstorable text) rolls back to the
        // savepoint. Only non-speculative lines can use the unmarked emission-time path.
        // A prepared text fallback must stay behind the receipt barrier too. Never time it.
        $voiced=in_array($line['payload']['speech']['status'] ?? null,['pending','ready'],true);
        if (($voiced || synth_rechat_preparing($event))
            && synth_rechat_receipt_candidate($event,$metadata,$speaker,$context)) {
            $marked=json_decode($wire,true,flags:JSON_THROW_ON_ERROR);
            $marked['payload']['receipt_required']=true;
            // Only the enrolled wire may carry a timing offer. Rollback leaves ordinary delivery unchanged.
            if ($voiced && !$privateObjectSpeaker && synth_protocol_owns_rechat($event) && \Synth\Managers\Conversation\ConversationManager::supportsRechatTiming($event)
                && !$spectating && !isset($marked['payload']['gesture']) && !isset($marked['payload']['drunk_until_ticks'])
                && strlen($marked['payload']['text'] ?? '') <= 160) {
                $mood = strtolower(trim(strval($metadata['metadata']['mood'] ?? '')));
                $timing = \Synth\Managers\Conversation\ConversationManager::rechatTimingFor($mood);
                if ($timing !== null) $marked['payload']['rechat_timing'] = $timing;
            }
            if (!$privateObjectSpeaker && synth_rechat_can_prepare($event) && !$spectating && !isset($marked['payload']['gesture'])
                && !isset($marked['payload']['drunk_until_ticks'])) {
                $marked['payload']['rechat_timing']='prepare';
            }
            $marked=json_encode($marked,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
            if (\Synth\Core\DbManager\Dao\SavepointDao::open($connection,'synth_delivery_receipt')===false) throw new RuntimeException('Unable to open receipt enrolment');
            $persist($marked);
            if (\Synth\Core\DbManager\Dao\UtteranceDao::enrollEmittedLine($connection,$event,$marked,'npc',
                \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS)) {
                if (\Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_delivery_receipt')===false) throw new RuntimeException('Unable to close receipt enrolment');
                return $marked;
            }
            if (\Synth\Core\DbManager\Dao\SavepointDao::rollbackTo($connection,'synth_delivery_receipt')===false
                || \Synth\Core\DbManager\Dao\SavepointDao::release($connection,'synth_delivery_receipt')===false) throw new RuntimeException('Unable to reset receipt enrolment');
        }
        if (synth_rechat_preparing($event)) throw new LogicException('rechat_preparation_unenrolled');
        $persist($wire);
        return $wire;
    };
    return $claimed!==null ? $db->withClaimedRequestLock($claimed,$record,2000) : $db->withNativeRequestLock($record,2000);
}

// Shared completion framing for dialogue parents and the requests that actually emitted their actions.
function synth_rechat_completed_lines(string $body, array $event): ?array
{
    if ($body==='' || strlen($body)>2*1024*1024 || !str_ends_with($body,"\n")) return null;
    $wireLines=explode("\n",substr($body,0,-1)); $seen=[]; $result=[];
    if (count($wireLines)<3 || count($wireLines)>1024) return null;
    foreach ($wireLines as $index=>$wireLine) {
        $line=json_decode($wireLine,true);
        if (!is_array($line) || ($line['protocol_version'] ?? null)!==2
            || ($line['game'] ?? '')!=='fo4' || ($line['schema'] ?? '')!=='synth.response.line.v2') return null;
        foreach (['request_id','turn_id','generation','context_sequence','runtime_variant'] as $field) {
            if (($line[$field] ?? null)!==($event[$field] ?? null)) return null;
        }
        $id=$line['line_id'] ?? null; $type=$line['type'] ?? '';
        if (!is_string($id) || isset($seen[$id])) return null;
        $seen[$id]=true;
        if ($index===0) { if ($type!=='response_start') return null; }
        elseif ($index===count($wireLines)-1) {
            if ($type!=='response_end' || ($line['payload']['status'] ?? '')!=='complete') return null;
        } elseif (!in_array($type,['dialogue','action','status'],true)) {
            if ($type!=='social_task' || ($event['type'] ?? '')!=='social_task_progress'
                || ($event['payload']['phase'] ?? '')!=='arrived' || ($event['runtime_variant'] ?? '')!=='flat'
                || !in_array('social.tasks.v1',$event['capabilities'] ?? [],true)
                || array_keys($line['payload'] ?? [])!==['task']
                || ($line['payload']['task']['schema'] ?? '')!=='synth.social.task.v1'
                || ($line['payload']['task']['task_id'] ?? '')!==($event['payload']['task_id'] ?? null)) return null;
        }
        $result[]=['line'=>$line,'wire'=>$wireLine."\n"];
    }
    return $result;
}

// Resolve completed evidence only. Admission must separately reserve one child and its durable chain decision.
function synth_rechat_completed_parent($db, array $event): ?array
{
    if (!synth_protocol_owns_rechat($event)
        || !in_array('dialogue.turn_ownership',$event['capabilities'] ?? [],true)) return null;
    $parent=$event['payload']['reply_to_request_id'] ?? '';
    $lineId=$event['payload']['reply_to_line_id'] ?? '';
    foreach ([$parent,$lineId] as $id) if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$id)) return null;
    if ($parent===$event['request_id']) return null;
    return $db->withNativeRequestLock(static function($connection,array $owner) use($event) {
        if ($owner!==$event) return null;
        return synth_rechat_completed_parent_evidence($connection,$event);
    },2000);
}

// Read-only evidence under a caller-held native owner lock; this does not admit a continuation.
// $ownFailed (delivery receipts only) also accepts this child's own failed, unrevoked execution.
function synth_rechat_completed_parent_evidence($connection, array $event, bool $ownFailed = false): ?array
{
    if (($event['protocol_version'] ?? null)!==2 || ($event['type'] ?? '')!=='trigger'
        || ($event['payload']['kind'] ?? '')!=='rechat'
        || !in_array('dialogue.rechat.ownership',$event['capabilities'] ?? [],true)
        || !in_array('dialogue.turn_ownership',$event['capabilities'] ?? [],true)) return null;
    $parent=$event['payload']['reply_to_request_id'] ?? '';
    $lineId=$event['payload']['reply_to_line_id'] ?? '';
    foreach ([$parent,$lineId] as $id) if (!is_string($id) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$id)) return null;
    if ($parent===$event['request_id']) return null;
    $canonical=synth_protocol_canonical_json($event);
    $row=\Synth\Core\DbManager\Dao\RequestExecutionDao::current()->completedParentEvidence([$event['session_id'],$parent,strval($event['context_sequence']),$event['generation'],$event['turn_id'],
         $event['runtime_variant'],$canonical,$event['request_id'],hash('sha256',$canonical),$ownFailed ? 't' : 'f']);
    if ($row===null) throw new RuntimeException('Unable to verify completed rechat parent');
    if (!$row) return null;
    $origin=json_decode($row['canonical_event'],true,flags:JSON_THROW_ON_ERROR);
    if (!hash_equals($row['event_sha256'],hash('sha256',synth_protocol_canonical_json($origin)))
        || ($origin['type'] ?? null)!==$row['event_type']) return null;
    foreach (['session_id','turn_id','generation','context_sequence','runtime_variant'] as $field) {
        if (($origin[$field] ?? null)!==($event[$field] ?? null)) return null;
    }
    if (($origin['request_id'] ?? null)!==$parent || !synth_protocol_owns_dialogue_turn($origin)) return null;
    if (($origin['type'] ?? '')==='social_task_progress') {
        require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_social_tasks.php';
        if (!synth_social_arrival_parent_valid($connection,$origin)) return null;
    }
    $body=synth_protocol_decode_bytea($row['response_body']);
    $lines=synth_rechat_completed_lines($body,$origin);
    if ($lines===null) return null;
    $context=json_decode($row['context_payload'],true,flags:JSON_THROW_ON_ERROR);
    $found=\Synth\Core\DbManager\Dao\DialogueRouteDao::current()->forRequest($event['session_id'],$parent,$event['generation'],$event['context_sequence']);
    if ($found===null) throw new RuntimeException('Unable to read rechat parent routes');
    $routes=[];
    foreach ($found as $route) $routes[$route['line_id']]=$route;
    $lastNpc=null; $selected=null;
    foreach ($lines as $entry) {
        $line=$entry['line']; $id=$line['line_id'];
        if ($line['type']!=='dialogue') continue;
        $route=$routes[$id] ?? null;
        if (!$route || !hash_equals($route['line_sha256'],hash('sha256',$entry['wire']))) return null;
        $speaker=json_decode($route['speaker'],true,flags:JSON_THROW_ON_ERROR);
        if (synth_protocol_canonical_json($speaker)!==synth_protocol_canonical_json($line['payload']['speaker'] ?? [])) return null;
        $key=synth_rechat_actor_key($speaker);
        if ($key!==null && $key!==synth_rechat_actor_key($context['player'])) $lastNpc=$id;
        if ($id===$lineId) $selected=['line'=>$line,'speaker'=>$speaker,'listener_state'=>$route['listener_state'],
            'listener'=>$route['listener']===null ? null : json_decode($route['listener'],true,flags:JSON_THROW_ON_ERROR)];
    }
    if ($selected===null || $lastNpc!==$lineId
        || synth_rechat_actor_key($selected['speaker'])!==synth_rechat_actor_key($event['payload']['actor'] ?? [])) return null;
    $actions=in_array('action',array_column(array_column($lines,'line'),'type'),true);
    return $selected+['has_actions'=>$actions,'request'=>$origin,'response_sha256'=>hash('sha256',$body),'bytes'=>strlen($body)];
}

<?php

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';
require_once __DIR__.'/relationship_runtime.php';
require_once __DIR__.'/relationship_response.php';
require_once __DIR__.'/synth_relationship_result_state.php';
require_once __DIR__.'/synth_relationship_policy.php';
require_once __DIR__.'/synth_relationship_control.php';
require_once __DIR__.'/synth_relationship_graph_scope.php';
require_once __DIR__.'/synth_relationship_authored.php';

// A directed pair is resolved only from the acknowledged context, never a global profile/name registry.
function synth_relationship_pair($db, array $event, string $subject): ?array
{
    $context=synth_protocol_current_context($db,$event);
    if (!$context || !is_array($context['target'])) return null;
    $historyCte=synth_protocol_history_cte($db,$event);
    try {
        $row=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->readerFrontier($historyCte);
    } catch (Throwable $error) {
        // The shared session logs the failed statement; an unreadable frontier leaves the pair unresolved, as before.
        $row=null;
    }
    if (!$row) return null;
    $payload=$context['payload'];
    $subject=trim($subject);
    if ($subject==='' || strlen($subject)>256 || !mb_check_encoding($subject,'UTF-8')) return null;
    $aliases=['player','the player','player character','the player character','sole survivor','the sole survivor',
        '#player_name#','{player_name}'];
    if (in_array(strtolower($subject),$aliases,true)) {
        $identity=$context['player'];
    } else {
        $matches=[];
        foreach (array_merge([$context['player'],$context['target']],$payload['audience'] ?? []) as $actor) {
            if (!is_array($actor) || strcasecmp(trim(strval($actor['display_name'] ?? '')),$subject)!==0) continue;
            $key=strtolower($actor['form_id'].'|'.$actor['origin_plugin'].'|'.$actor['playthrough_id']);
            $matches[$key]=$actor;
        }
        if (count($matches)!==1) return null;
        $identity=reset($matches);
    }
    // All identities already exist from context ingestion; resolving a read must not create or rename one.
    if (($identity['playthrough_id'] ?? null)!==$row['playthrough_id']) return null;
    $subjectId=\Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->idByIdentity(strval($identity['form_id']),strval($identity['origin_plugin']),strval($identity['playthrough_id']));
    if (!$subjectId || $subjectId===intval($row['reader_identity_id'])) return null;
    return ['actor_id'=>intval($row['reader_identity_id']),'subject_id'=>$subjectId,
        'playthrough_id'=>$row['playthrough_id'],'context'=>$payload];
}

// Both publication and every inherited input must be reachable from this exact actor's saved frontier.
function synth_relationship_visible_cte($db, array $event, bool $admitCurrentResponse=false, ?int $readerIdentityId=null, ?array $sourceHistoryIds=null): string
{
    if ($sourceHistoryIds!==null) {
        foreach ($sourceHistoryIds as $id) {
            if (!is_int($id) || $id<1) throw new InvalidArgumentException('Invalid relationship history source');
        }
    }
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::visible($db,$event,synth_protocol_history_cte($db,$event,'',$readerIdentityId),$admitCurrentResponse,$sourceHistoryIds);
}

// Unknown native state is explicit; the legacy name-keyed profile is never a fallback for this reader.
function synth_relationship_read($db, string $subject): array
{
    if (empty(\Synth\Bootstrap::claimedRequest())) return ['availability'=>'unclaimed','relationship'=>null];
    return $db->withNativeRequestLock(static function($connection,array $event) use ($db,$subject) {
        $pair=synth_relationship_pair($db,$event,$subject);
        if (!$pair) return ['availability'=>'context_or_subject_unavailable','relationship'=>null];
        $row=\Synth\Core\DbManager\Dao\NativeRelationshipDao::latestToward($connection,synth_relationship_visible_cte($db,$event,sourceHistoryIds:[]),$pair['subject_id']);
        return ['availability'=>$row && $row['affinity']!==null ? 'available' : 'unknown','relationship'=>$row ? [
            'revision'=>intval($row['history_event_id']),'aff'=>$row['affinity']===null ? null : intval($row['affinity']),'type'=>$row['relationship_type']]
                +json_decode($row['details'],true,flags:JSON_THROW_ON_ERROR) : null];
    },2000);
}

// Database-only groundwork: callers must supply frozen visible inputs; game-facing hooks are not cut over yet.
function synth_relationship_publish($db, string $subject, int $delta, ?string $type, ?int $expectedRevision, array $sources, ?int $evaluationResult=null, ?array $details=null): int
{
    if ($details!==null) synth_relationship_validate_details($details);
    if ($delta < -200 || $delta > 200 || ($expectedRevision!==null && $expectedRevision<1)
        || ($evaluationResult!==null && $evaluationResult<1) || !array_is_list($sources) || count($sources)<1 || count($sources)>150) {
        throw new InvalidArgumentException('Invalid native relationship proposal');
    }
    foreach ($sources as $id) if (!is_int($id) || $id<1) throw new InvalidArgumentException('Invalid native relationship source');
    $sources=array_values(array_unique($sources)); sort($sources,SORT_NUMERIC);
    if ($type!==null && preg_match('/^[a-z][a-z0-9_-]{0,49}$/D',$type)!==1) {
        throw new InvalidArgumentException('Invalid native relationship type');
    }
    if (!synthRelationshipSettingEnabled()) throw new LogicException('Relationships are disabled');
    return $db->withNativeRequestLock(static function($connection,array $event) use ($db,$subject,$delta,$type,$expectedRevision,$sources,$evaluationResult,$details) {
        $pair=synth_relationship_pair($db,$event,$subject);
        if (!$pair) throw new OutOfBoundsException('Native relationship context or subject unavailable');
        if (!synth_relationship_write_allowed($connection,$event,$pair['actor_id'])) throw new LogicException('Relationship control blocks this proposal');
        foreach (\Synth\Core\DbManager\Dao\RelationshipResponseInputDao::current($db)->responseIdsAmong($sources) as $responseId) {
            if (!synth_relationship_write_allowed($connection,$event,$pair['actor_id'],$responseId)) {
                throw new LogicException('Relationship response predates the current control');
            }
        }
        $key='synth-relationship:'.$pair['actor_id'].':'.$pair['subject_id'];
        \Synth\Core\DbManager\Dao\RelationshipRevisionDao::current($db)->lockPair($key);
        $input=['delta'=>$delta,'type'=>$type,'prior'=>$expectedRevision,'sources'=>$sources];
        if ($details!==null) $input['details']=(object)$details;
        if ($evaluationResult!==null) {
            if (!\Synth\Core\DbManager\Dao\RelationshipResultDao::current($db)->ownedByEvaluation($evaluationResult,$event['session_id'],$event['request_id'],
                $pair['actor_id'],$event['context_sequence'],$event['generation'])) throw new LogicException('Native relationship result owner mismatch');
            $input['evaluation_result']=$evaluationResult;
        }
        $input=json_encode($input,JSON_THROW_ON_ERROR);
        $hash=hash('sha256',$input);
        $row=\Synth\Core\DbManager\Dao\RelationshipRevisionDao::current($db)->replayFor($event['session_id'],$event['generation'],$event['request_id'],$pair['actor_id'],$pair['subject_id']);
        if ($row) {
            if (intval($row['context_sequence'])!==intval($event['context_sequence']) || !hash_equals($row['input_hash'],$hash)) {
                throw new LogicException('Conflicting relationship replay');
            }
            return intval($row['history_event_id']);
        }
        $state=synth_relationship_read($db,$subject)['relationship'];
        if (($state['revision'] ?? null)!==$expectedRevision) throw new LogicException('Native relationship revision changed');
        if ($type!==null && synth_relationship_canonical_type($type)!==$type) {
            // Custom types must already belong to this actor's saved state, not a mutable global profile.
            if (!\Synth\Core\DbManager\Dao\NativeRelationshipDao::typeInUse($connection,synth_relationship_visible_cte($db,$event,sourceHistoryIds:[]),$type))
                throw new InvalidArgumentException('Invalid native relationship type');
        }
        // Unsaved concurrent publication is stale. Invalid older revisions must not permanently block recovery.
        $headId=\Synth\Core\DbManager\Dao\RelationshipRevisionDao::current($db)->headAfterContext($event['session_id'],$event['generation'],$pair['actor_id'],$pair['subject_id'],
            $event['context_sequence']);
        if ($headId!==null) throw new LogicException('Native relationship proposal is stale');
        $visibleCte=synth_relationship_visible_cte($db,$event,true,sourceHistoryIds:$sources);
        try {
            $visible=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->visibleSourceCount($visibleCte,$sources);
        } catch (Throwable $error) {
            throw new OutOfBoundsException('Native relationship evidence unavailable',0,$error);
        }
        if ($visible!==count($sources)) {
            // Only this already-persisted result may use a factual gift source before its thank-you is heard. Reuse
            // full worker revalidation under the same owner/lease; never admit the raw candidate as speech evidence.
            $factEvaluation=$evaluationResult===null ? null : \Synth\Core\DbManager\Dao\RelationshipResultDao::current($db)->evaluationIdOf($evaluationResult);
            $validated=$factEvaluation!==null ? synth_relationship_evaluation_input($connection,$db,$event,intval($factEvaluation)) : null;
            $inputFact=$validated ? json_decode($validated['input_payload'],true,flags:JSON_THROW_ON_ERROR) : null;
            if (($inputFact['gift_only'] ?? null)!==true || ($inputFact['source_ids'] ?? null)!==$sources)
                throw new OutOfBoundsException('Native relationship evidence unavailable');
        }
        // The author's baseline is a prior, a re-seed or a lock (docs/AUTHORED-RELATIONSHIPS.md#precedence); never a rewrite of history.
        $authored=synth_relationship_authored_baseline($db,strval($pair['playthrough_id']),$pair['actor_id'],$pair['subject_id']);
        $applied=synth_relationship_authored_apply($state,$authored,$delta,$type);
        if ($applied===null) throw new LogicException('Authored relationship lock blocks this proposal');
        $affinity=$applied['aff'];
        $newType=$applied['type'];
        $storedDetails=$details ?? array_diff_key($state ?? [],array_flip(['revision','aff','type']));
        if ($applied['markers']!==null) $storedDetails=array_merge($storedDetails,$applied['markers']);
        $detailsJson=json_encode((object)$storedDetails,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $id=\Synth\Core\DbManager\Dao\RelationshipRevisionDao::current($db)->publish($pair['playthrough_id'],intval($pair['context']['world']['game_time_ticks'] ?? 0),time(),
            $event['session_id'],$event['generation'],$event['context_sequence'],$event['request_id'],
            $pair['actor_id'],$pair['subject_id'],$expectedRevision,$affinity,$newType,$input,$hash,$evaluationResult,$detailsJson);
        foreach ($sources as $source) \Synth\Core\DbManager\Dao\RelationshipRevisionSourceDao::current($db)->add($id,$source);
        \Synth\Managers\ExtensionManager\CommittedEvents::stored($db, 'relationship', $pair['playthrough_id'], $id);
        return $id;
    },2000);
}

// Apply accepted inline directives after completion, retaining exact saved priors and current controls.
function synth_relationship_apply_inline_response($db): array
{
    if (!synthRelationshipSettingEnabled() || synthRelationshipUsesDedicatedConnector()) return [];
    return $db->withNativeRequestLock(static function($connection,array $event) use ($db) {
        $response=\Synth\Core\DbManager\Dao\NativeRelationshipDao::ownedResponse($connection,synth_relationship_visible_cte($db,$event,true,sourceHistoryIds:[]),$event); if (!$response) return [];
        $payload=json_decode($response['response_payload'],true,flags:JSON_THROW_ON_ERROR);
        if (($payload['evaluation_mode'] ?? null)!=='inline') return [];
        $context=synth_protocol_current_context($db,$event); $target=$context['target'];
        $visibleCte=synth_relationship_visible_cte($db,$event,sourceHistoryIds:[]);
        try {
            $typeMap=\Synth\Core\DbManager\Dao\RelationshipRevisionDao::current($db)->savedCurrentTypes($visibleCte);
        } catch (Throwable $error) {
            throw new RuntimeException('Unable to load saved relationship proposal state',0,$error);
        }
        $typeMap[]=['type'=>'wary'];
        $text=[];
        foreach ($payload['entries'] as $entry) {
            $speaker=$entry['speaker'];
            if (($speaker['playthrough_id'] ?? null)===$target['playthrough_id']
                && strcasecmp($speaker['form_id'] ?? '',$target['form_id'])===0
                && strcasecmp($speaker['origin_plugin'] ?? '',$target['origin_plugin'])===0) $text[]=$entry['text'];
        }
        $commands=RelationshipManager::extractChangeCommands(implode(' ',$text),$typeMap);
        if (count($commands['affinity'])+count($commands['types'])>128) throw new LengthException('Too many native relationship commands');
        $proposals=[]; $pairs=[];
        foreach (['affinity','types'] as $kind) foreach ($commands[$kind] as $command) {
            $subject=$command['target'];
            if (!array_key_exists($subject,$pairs)) $pairs[$subject]=synth_relationship_pair($db,$event,$subject);
            $pair=$pairs[$subject]; if (!$pair) continue;
            $id=$pair['subject_id'];
            // A pair the author locked takes no inline directive; the response's other subjects still publish.
            if ((synth_relationship_authored_baseline($db,strval($pair['playthrough_id']),$pair['actor_id'],$id)['automatic_updates_locked'] ?? false)===true) continue;
            if (!isset($proposals[$id])) {
                $base=synth_relationship_read($db,$subject)['relationship'] ?? ['revision'=>null,'aff'=>0,'type'=>'neutral'];
                $proposals[$id]=['subject'=>$subject,'base'=>$base,'aff'=>$base['aff'],'type'=>$base['type']];
            }
            if ($kind==='affinity') $proposals[$id]['aff']=max(-100,min(100,$proposals[$id]['aff']+max(-200,min(200,$command['delta']))));
            else $proposals[$id]['type']=$command['type'];
        }
        // Stable directed-pair order plus the outer transaction makes a multi-subject response all-or-nothing.
        ksort($proposals,SORT_NUMERIC); $published=[];
        foreach ($proposals as $id=>$proposal) {
            $delta=$proposal['aff']-$proposal['base']['aff'];
            $type=$proposal['type']===$proposal['base']['type'] ? null : $proposal['type'];
            if ($delta===0 && $type===null) continue;
            $published[$id]=synth_relationship_publish($db,$proposal['subject'],$delta,$type,
                $proposal['base']['revision'],[intval($response['history_event_id'])]);
        }
        return $published;
    },2000);
}

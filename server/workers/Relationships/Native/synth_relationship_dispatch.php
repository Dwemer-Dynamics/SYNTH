<?php

require_once __DIR__.'/synth_relationship_worker.php';

// The two evaluation lanes have independent cooldowns; the shared actor queue still bounds their combined work.
function synth_relationship_reserve_dispatch($db, bool $interaction=false, bool $deliveryInline=false): ?array
{
    if (!$db->isTransactionIdle()) throw new LogicException('Relationship dispatch requires an idle database connection');
    $session=new \Synth\Core\DbManager\Dao\SessionControlDao($db);
    if (!$session->beginReadCommitted()) throw new RuntimeException('Unable to begin relationship dispatch');
    try {
        if (!$session->limitStatementTime()) throw new RuntimeException('Unable to bound relationship dispatch');
        $origin=\Synth\Core\DbManager\Dao\RuntimeSessionDao::current($db)->reserveRelationshipDispatch($interaction,$deliveryInline);
        if (!$session->commit()) throw new RuntimeException('Unable to reserve relationship dispatch');
    } finally {
        $session->rollbackOpen();
    }
    return $origin;
}

// A completed gift stays bound to its receipt even when automatic dialogue has advanced the turn.
function synth_relationship_dispatch_gift($db, ?callable $generate): ?int
{
    $gift=\Synth\Core\DbManager\Dao\RelationshipResponseInputDao::current($db)->pendingGift();
    if (!$gift) return null;
    $jobId=$gift['job_id']===null ? synth_worker_with_origin($db,$gift,static function() use($db,$gift) {
        $evaluationId=$gift['evaluation_id']===null
            ? synth_relationship_capture_configured_evaluation($db,intval($gift['response_id']),true)
            : intval($gift['evaluation_id']);
        return $evaluationId===null ? null : synth_relationship_enqueue_evaluation($db,$evaluationId);
    },'relationship') : intval($gift['job_id']);
    return $jobId===null ? null : synth_relationship_run_persisted_job($db,$jobId,$generate);
}

// Resume delivery-gated inline directives through the verified active-owner worker boundary.
function synth_relationship_dispatch_inline($db): ?int
{
    if (!synthRelationshipSettingEnabled() || synthRelationshipUsesDedicatedConnector()) return null;
    $origin=synth_relationship_reserve_dispatch($db,false,true);
    if (!$origin) return null;
    return synth_worker_with_origin($db,$origin,static function() use($db): ?int {
        $published=synth_relationship_apply_inline_response($db);
        return $published===[] ? null : max($published);
    },'relationship');
}

// Reserve one active completed owner fairly, recover frozen work first, and release SQL locks before providers.
function synth_relationship_dispatch($db, ?callable $generate=null, bool $playerOnly=false): ?int
{
    if (!synthRelationshipUsesDedicatedConnector()) return null;
    if ($playerOnly && ($giftResult=synth_relationship_dispatch_gift($db,$generate))!==null) return $giftResult;
    $origin=synth_relationship_reserve_dispatch($db);if (!$origin) return null;
    $jobId=synth_worker_with_origin($db,$origin,static function(array $event) use($db,$playerOnly) {
        $candidate=$db->withNativeRequestLock(static function($connection,array $event) use($db,$playerOnly) {
            $jobs=\Synth\Core\DbManager\Dao\WorkerJobDao::current($db);
            $jobs->cancelObsoleteEvaluationWork($event['session_id'],$event['generation'],$event['turn_id'],strval($event['context_sequence']));
            $jobs->failExpiredEvaluationWork($event['session_id']);
            $retry=$jobs->nextEvaluationRetry($event['session_id'],$event['generation'],$event['turn_id'],strval($event['context_sequence']),$playerOnly);
            if ($retry!==null) return ['job'=>$retry];
            $frozen=\Synth\Core\DbManager\Dao\RelationshipEvaluationDao::current($db)->unqueuedFrozen($event['session_id'],$event['generation'],$event['turn_id'],strval($event['context_sequence']),$playerOnly);
            if ($frozen) return ['evaluation'=>$frozen];
            $response=\Synth\Core\DbManager\Dao\RelationshipVisibilityDao::nextDedicatedResponse($connection,synth_relationship_visible_cte($db,$event,true,sourceHistoryIds:[]),$playerOnly,$event,
                \Synth\Managers\Relationships\RelationshipSettings::updateChance());
            return $response!==null ? ['response'=>$response] : [];
        },2000);
        if (isset($candidate['job'])) return $candidate['job'];
        if (isset($candidate['evaluation'])) {
            $input=$candidate['evaluation'];
            return synth_worker_with_origin($db,$input,static fn()=>synth_relationship_enqueue_evaluation($db,intval($input['id'])),'relationship');
        }
        if (!isset($candidate['response'])) return null;
        $input=synth_relationship_capture_configured_evaluation($db,$candidate['response'],$playerOnly);
        return $input===null ? null : synth_relationship_enqueue_evaluation($db,$input);
    },'relationship');
    return $jobId===null ? null : synth_relationship_run_persisted_job($db,$jobId,$generate);
}

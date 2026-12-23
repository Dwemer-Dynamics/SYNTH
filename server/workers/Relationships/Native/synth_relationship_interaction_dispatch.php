<?php

require_once __DIR__.'/synth_relationship_dispatch.php';
require_once __DIR__.'/synth_relationship_interaction_worker.php';

// Recover owned work before discovering one exact response/listener pair; providers never run inside reservation SQL.
function synth_relationship_dispatch_interaction($db, ?callable $generate=null): ?int
{
    if (!synthRelationshipUsesDedicatedConnector()) return null;
    $origin=synth_relationship_reserve_dispatch($db,true);if (!$origin) return null;
    $jobId=synth_worker_with_origin($db,$origin,static function(array $event) use($db) {
        $candidate=$db->withNativeRequestLock(static function($connection,array $event) use($db) {
            $context=synth_protocol_current_context($db,$event);
            $responder=$context ? synth_relationship_responder($db,$event,$context) : null;
            if (!$responder) return [];
            $jobs=\Synth\Core\DbManager\Dao\WorkerJobDao::current($db);
            $jobs->cancelObsoleteInteractionWork($event['session_id'],$event['generation'],$event['turn_id'],(string)$event['context_sequence'],
                synth_relationship_responder_sql('p.canonical_event','i.speaker_identity_id',"i.input_payload->'context'"));
            $jobs->failExpiredInteractionWork($event['session_id']);
            $retry=$jobs->nextInteractionRetry($event['session_id'],$event['generation'],$event['turn_id'],(string)$event['context_sequence']);
            if ($retry!==null) return ['job'=>$retry];
            $frozen=\Synth\Core\DbManager\Dao\RelationshipInteractionEvaluationDao::current($db)->unqueuedFrozen($event['session_id'],$event['generation'],$event['turn_id'],(string)$event['context_sequence']);
            if ($frozen) return ['input'=>$frozen];
            // Source visibility stays speaker-scoped. Addressing selects one canonical listener, not every nearby actor.
            $row=\Synth\Core\DbManager\Dao\RelationshipVisibilityDao::nextInteractionPair($connection,synth_protocol_history_cte($db,$event)
                .synth_relationship_response_evidence_cte($db,$event,true),$event,$responder['actor_identity_id']);
            return $row ? ['response'=>intval($row['history_event_id']),'entry'=>intval($row['entry_index'])] : [];
        },2000);
        if (isset($candidate['job'])) return $candidate['job'];
        if (isset($candidate['input'])) {
            $input=$candidate['input'];
            return synth_worker_with_origin($db,$input,static fn()=>synth_relationship_enqueue_interaction($db,intval($input['id'])),'relationship');
        }
        if (!isset($candidate['response'])) return null;
        $input=synth_relationship_capture_configured_interaction($db,$candidate['response'],$candidate['entry']);
        return $input===null ? null : synth_relationship_enqueue_interaction($db,$input);
    },'relationship');
    return $jobId===null ? null : synth_relationship_run_persisted_interaction($db,$jobId,$generate);
}

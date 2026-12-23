<?php

// Authored relationship precedence where evaluator state is published (docs/AUTHORED-RELATIONSHIPS.md#precedence).
// Every publication path (inline directives, the dedicated evaluator and NPC interactions) passes its proposal through
// synth_relationship_authored_apply() with the pair's core_relationship_config baseline:
// - a pair the author locked (automatic_updates_locked) publishes nothing;
// - with no evaluated value yet, the authored baseline is the prior the change starts from;
// - when the author changed a baseline after the evaluator last saw it, that field re-seeds to the authored value and the
//   in-flight change of that field is fenced (dropped); the other field is unaffected.
// The baseline revisions a published state was computed against are kept in its details as authored_affinity_revision and
// authored_type_revision, so the next publication can tell whether the author changed something since.

require_once dirname(__DIR__).'/AuthoredRelationships.php';

const SYNTH_RELATIONSHIP_AUTHORED_MARKERS=['authored_affinity_revision','authored_type_revision'];

// The pair's authored baseline (lock, both baselines and their revisions), or null when the author wrote nothing for it.
// A read failure propagates: publishing past an unread lock would break the author's lock.
function synth_relationship_authored_baseline($db, string $playthroughId, int $actorId, int $subjectId): ?array
{
    return \Synth\Core\DbManager\Dao\RelationshipConfigDao::current($db)->baseline($playthroughId,$actorId,$subjectId);
}

// One proposal ($delta, and $type or null to keep it) against the visible state $prior (aff, type and details, or null).
// Returns null when the authored lock refuses it, otherwise the state to publish: aff, type, the markers to store (null when
// there is no authored row, so the prior markers carry forward) and the resolve() source.
function synth_relationship_authored_apply(?array $prior, ?array $authored, int $delta, ?string $type): ?array
{
    $evaluated=$prior===null || ($prior['aff'] ?? null)===null ? null : $prior;
    $resolved=\Synth\Managers\Relationships\AuthoredRelationships::resolve($evaluated,$authored);
    if ($resolved['source']==='authored_locked') return null;
    $aff=$resolved['aff_source']==='authored_reseed' ? intval($resolved['aff'])
        : max(-100,min(100,intval($resolved['aff'] ?? 0)+$delta));
    $newType=$resolved['type_source']==='authored_reseed' ? strval($resolved['type'])
        : ($type ?? $resolved['type'] ?? 'neutral');
    $markers=$authored===null ? null : ['authored_affinity_revision'=>intval($authored['affinity_baseline_revision']),
        'authored_type_revision'=>intval($authored['type_baseline_revision'])];
    return ['aff'=>$aff,'type'=>$newType,'markers'=>$markers,'source'=>$resolved['source']];
}

// Applies the authored baseline to the parsed changes of one NPC interaction before they are stored. A locked pair's change is
// dropped, a re-seeded field takes the authored value, and a change that ends where its prior was is dropped too.
function synth_relationship_authored_interaction($db, array $input, array $parsed): array
{
    $playthrough=strval($input['context']['playthrough_id'] ?? '');
    $changes=[];
    foreach ($parsed['changes'] as $change) {
        $prior=$input['interaction']['relationships'][$change['role']] ?? null;
        $authored=synth_relationship_authored_baseline($db,$playthrough,intval($change['actor_id']),intval($change['subject_id']));
        if ($authored===null) {$changes[]=$change; continue;}
        $state=$change['state'];
        $priorType=$prior['type'] ?? 'neutral';
        $applied=synth_relationship_authored_apply($prior,$authored,intval($state['aff'])-intval($prior['aff'] ?? 0),
            $state['type']===$priorType ? null : $state['type']);
        if ($applied===null) continue;
        $state=array_merge($state,['aff'=>$applied['aff'],'type'=>$applied['type']],$applied['markers']);
        $base=$prior;if ($base!==null) unset($base['revision']);
        if ($state==$base) continue;
        $change['state']=$state;
        $changes[]=$change;
    }
    $parsed['changes']=$changes;
    return $parsed;
}

// The relationship state as a model may see it: the authored markers are bookkeeping, not evidence.
function synth_relationship_prompt_state(?array $state): ?array
{
    return $state===null ? null : array_diff_key($state,array_flip(SYNTH_RELATIONSHIP_AUTHORED_MARKERS));
}

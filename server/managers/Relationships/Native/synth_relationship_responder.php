<?php

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

// Relationship evidence belongs to the proven replying NPC, not the scene focus or parent speaker.
function synth_relationship_responder($db, array $event, array $context): ?array
{
    $actor=synth_protocol_response_actor_identity($db,$event,$context);
    if ($actor===null || isset($actor['kind'])) return null;
    $payload=$context['payload'] ?? null;
    if (!is_array($payload) || !is_array($payload['player'] ?? null) || !is_array($payload['target'] ?? null)) return null;
    $key=static function(array $identity): ?string {
        foreach (['form_id','origin_plugin','playthrough_id'] as $field) {
            if (!is_string($identity[$field] ?? null) || $identity[$field]==='') return null;
        }
        return strtoupper($identity['form_id']).'|'.strtolower($identity['origin_plugin']).'|'.$identity['playthrough_id'];
    };
    $actorKey=$key($actor);
    if ($actorKey===null || $actorKey===$key($payload['player'])
        || ($actor['playthrough_id'] ?? null)!==($payload['playthrough_id'] ?? null)) return null;
    if (synth_protocol_owns_rechat($event)) {
        $selection=synth_rechat_prepared_selection($db,$event);
        if ($selection['role']!=='npc' || ($selection['policy']['private'] ?? null)!==false) return null;
    } elseif ($actorKey!==$key($payload['target'])) {
        // Preserve target-only admission for non-rechat requests, including action replies.
        return null;
    }
    $matches=[];
    foreach (array_merge([$payload['target']],$payload['audience'] ?? []) as $identity) {
        if (is_array($identity) && $key($identity)===$actorKey) $matches[$actorKey]=$identity;
    }
    if (count($matches)!==1) return null;
    $identityId=\Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->idByIdentity(strval($actor['form_id']),strval($actor['origin_plugin']),strval($actor['playthrough_id']));
    if (!$identityId || $identityId<1) return null;
    return ['actor_identity_id'=>$identityId,'identity'=>$actor];
}

// Expressions are private SQL fragments supplied by readers, never client/model text.
function synth_relationship_responder_context_sql(string $event): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::responderContext($event);
}

// Historical proof uses immutable prepared identities and captured membership, never live NPC profiles.
function synth_relationship_responder_sql(string $event, string $actorId, string $context): string
{
    return \Synth\Core\DbManager\Dao\RelationshipHistorySql::responder($event,$actorId,$context);
}

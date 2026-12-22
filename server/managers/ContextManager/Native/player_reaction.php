<?php

require_once __DIR__.'/player_event.php';
require_once __DIR__.'/observation_reaction.php';
require_once dirname(__DIR__,2).'/WorldKnowledgeManager/RumorSeverity.php';

// Levels a victim must stand above the Sole Survivor for a party kill to be named in the combat_end fact.
const SYNTH_HARD_KILL_LEVELS=\Synth\Managers\WorldKnowledgeManager\RumorSeverity::HARD_KILL_LEVELS;
// Default NOTABLE_KILL_RACES: big creatures named after a party kill at any level (matched by race name or editor ID).
const SYNTH_NOTABLE_KILL_RACES='Deathclaw, Super Mutant Behemoth, Mirelurk Queen, Sentry Bot, Fog Crawler, Mirelurk King, Yao Guai';

// Resolve an ID to original acknowledged evidence, never client-provided prose or an inferred victory.
function synthBindPlayerReaction($db, array $event, array $context): ?array
{
    $eventId=synthPlayerReactionOwner($event,$context,['dialogue.player_reactions','context.player_events']);
    if (!synthObservationReactionAudienceAvailable($context)) return null;
    $transition=synthPlayerReactionEvidence($db,$event,$context,$eventId);
    // A party change is said only by a server-picked offered NPC (EventCommentSpeaker::pickParty).
    $party=($transition['kind'] ?? '')==='party_changed';
    if ($transition===null || ($party && !isset($event['payload']['candidates']))
        || !synthPlayerReactionFirstClaim($db,$event,$eventId,$context['player']['playthrough_id'])) return null;
    $values=['player'=>$context['player']['display_name'],'level'=>$transition['after']['level'],'previous'=>$transition['before']['level']];
    $names=static fn(string $field): string => implode(', ',array_column($transition[$field] ?? [],'display_name'));
    // The party fact names only the stored transition's members, never client text.
    $text=$party
        ? trim((isset($transition['joined']) ? \Synth\Managers\ContextManager\EventCommentCatalog::fact('party_changed',['names'=>$names('joined')]+$values) : '')
            .(isset($transition['left']) ? ' '.\Synth\Managers\ContextManager\EventCommentCatalog::slotted("{names} just left {player}'s party.",['names'=>$names('left')]+$values) : ''))
        : \Synth\Managers\ContextManager\EventCommentCatalog::fact($transition['kind'],$values);
    $kill=$transition['kind']==='combat_end' ? synthCombatHardKill($db,$event,$context,$transition) : null;
    if ($kill!==null) $text=str_replace(' The cause and outcome are unknown.',' '.$kill,$text);
    return ['event_id'=>$eventId,'kind'=>$transition['kind'],'input_event'=>$transition,'text'=>$text]+($kill!==null?['hard_kill'=>true]:[]);
}

/**
 * "<killer> just brought down <victim>." when stored death evidence of this combat shows the Sole Survivor or a teammate
 * killing an actor at least SYNTH_HARD_KILL_LEVELS above the player's level, or a notable one at any level: a 'Legendary '
 * enemy or a race listed in NOTABLE_KILL_RACES. Notable beats level-only, then the higher level wins. Null otherwise,
 * so the fact stays neutral.
 * The combat is the two game hours before its end (six real minutes at the default time scale), recorded in the last
 * 15 real minutes and after the previous stored combat_end, so a kill from an earlier fight is never named again.
 * Names and levels come from the death batch's own capture context, never from client prose.
 */
function synthCombatHardKill($db, array $event, array $context, array $transition): ?string
{
    $to=$transition['after']['game_time_ticks'];
    $rows=\Synth\Core\DbManager\Dao\ActorEventBatchDao::current($db)->recentDeaths(strval($event['session_id']),intval($event['generation']),
        strval($context['player']['playthrough_id']),max(1,$to-intdiv(10000000,12)),$to);
    if ($rows===false) throw new RuntimeException('combat_death_read_failed');
    $key=static fn($identity)=>is_array($identity) ? \Synth\Managers\ContextManager\EventCommentSpeaker::key($identity) : null;
    $player=$key($context['player']);
    // "Super Mutant Behemoth", "SuperMutantBehemothRace" and "supermutantbehemoth" all compare equal;
    // a DLC editor-ID prefix is dropped too ("DLC03_FogCrawlerRace" matches "Fog Crawler").
    $race=static fn($name)=>preg_replace('/^dlc\d+|race$/','',preg_replace('/[^a-z0-9]+/','',strtolower(strval($name))));
    $races=array_flip(array_filter(array_map($race,explode(',',strval(\Synth\Bootstrap::config('NOTABLE_KILL_RACES',SYNTH_NOTABLE_KILL_RACES) ?? '')))));
    $best=null;
    foreach ($rows as $row) {
        $states=[];
        foreach (json_decode((string)$row['actor_states'],true) ?: [] as $state) {
            $stateKey=$key($state['actor'] ?? null);
            if ($stateKey!==null) $states[$stateKey]=$state;
        }
        foreach (json_decode((string)$row['input_payload'],true,flags:JSON_THROW_ON_ERROR)['events'] ?? [] as $record) {
            $victimKey=$key($record['actor'] ?? null);
            $killerKey=$key($record['other_actor'] ?? null);
            $victim=$states[$victimKey ?? ''] ?? null;
            $killer=$states[$killerKey ?? ''] ?? null;
            if (($record['kind'] ?? '')!=='death' || $victim===null || $killer===null || $killerKey===$victimKey
                || ($killerKey!==$player && ($killer['teammate'] ?? false)!==true)) continue;
            $level=is_int($victim['level'] ?? null) ? $victim['level'] : null;
            $notable=\Synth\Managers\WorldKnowledgeManager\RumorSeverity::legendary(strval($victim['actor']['display_name'] ?? ''))
                || isset($races[$race($victim['race'] ?? '')]);
            if ((!$notable && ($level===null || $level<$transition['after']['level']+SYNTH_HARD_KILL_LEVELS))
                || ($best!==null && [$notable,$level ?? 0]<=[$best['notable'],$best['level']])) continue;
            $best=['notable'=>$notable,'level'=>$level ?? 0,'victim'=>strval($victim['actor']['display_name'] ?? ''),
                'killer'=>$killerKey===$player ? strval($context['player']['display_name']) : strval($killer['actor']['display_name'] ?? ''),
                'weapon'=>is_array($record['item'] ?? null) ? trim(strval($record['item']['display_name'] ?? '')) : ''];
        }
    }
    if ($best===null || trim($best['killer'])==='' || trim($best['victim'])==='') return null;
    $slots=['killer'=>str_replace('|',' ',$best['killer']),'victim'=>str_replace('|',' ',$best['victim'])];
    if ($best['weapon']!=='') return \Synth\Managers\ContextManager\EventCommentCatalog::slotted(
        '{killer} just brought down {victim} with {weapon}.',$slots+['weapon'=>str_replace('|',' ',$best['weapon'])]);
    return \Synth\Managers\ContextManager\EventCommentCatalog::slotted('{killer} just brought down {victim}.',$slots);
}

// Select only among the end's stored participant evidence; current teammate status alone never proves participation.
function synthBindCompanionCombatComment($db, array $event, array $context): ?array
{
    $eventId=synthPlayerReactionOwner($event,$context,
        ['dialogue.player_reactions','context.player_events','dialogue.companion_combat_comments']);
    $transition=synthPlayerReactionEvidence($db,$event,$context,$eventId,true);
    if ($transition===null || $transition['kind']!=='combat_end'
        || !synthCompanionCommentSpeakerAvailable($context,$transition['participants'] ?? [])
        || !synthPlayerReactionFirstClaim($db,$event,$eventId,$context['player']['playthrough_id'])) return null;
    $name=str_replace('|',' ',trim($context['player']['display_name']));
    $speaker=str_replace('|',' ',trim($context['target']['display_name']));
    $kill=synthCombatHardKill($db,$event,$context,$transition);
    return ['event_id'=>$eventId,'kind'=>'combat_end','input_event'=>$transition,'companion'=>true,
        'text'=>'Combat ended near '.$name.'. '.$speaker.' was observed in that combat as their teammate.'
            .' '.($kill ?? 'The cause and outcome are unknown.')]+($kill!==null?['hard_kill'=>true]:[]);
}

function synthPlayerReactionOwner(array $event, array $context, array $capabilities): string
{
    $target=$context['target'];$player=$context['player'];
    $eventId=$event['payload']['event_id'] ?? null;
    if (($event['protocol_version'] ?? 1)!==2 || (($event['runtime_variant'] ?? '')!=='flat' && !\Synth\Managers\ContextManager\VrPlayerEvents::admits($event))
        || count(array_diff($capabilities,$event['capabilities'] ?? []))!==0
        || !is_string($eventId) || !preg_match('/^player:[1-9][0-9]{0,15}$/D',$eventId)
        || intval(substr($eventId,7))>9007199254740991
        || $target['playthrough_id']!==$player['playthrough_id']
        || ($event['payload']['actor']['playthrough_id'] ?? null)!==$target['playthrough_id'])
        throw new DomainException('player_reaction_owner_invalid');
    return $eventId;
}

// A participant still following now: heard teammate, alive, calm and not SYNTH-held. Line of sight is not required.
function synthCompanionCommentSpeakerAvailable(array $context, array $participants): bool
{
    $target=$context['target'];
    $same=static fn($identity)=>is_array($identity)
        && strcasecmp($identity['form_id'] ?? '',$target['form_id'])===0
        && strcasecmp($identity['origin_plugin'] ?? '',$target['origin_plugin'])===0
        && ($identity['playthrough_id'] ?? '')===$target['playthrough_id'];
    if (!array_filter($participants,$same) || !array_filter($context['payload']['audience'] ?? [],$same)) return false;
    foreach ($context['payload']['actor_states'] ?? [] as $state) {
        if (!$same($state['actor'] ?? null)) continue;
        return ($state['teammate'] ?? false)===true && ($state['wait_held'] ?? false)!==true
            && ($state['alive'] ?? false)===true && ($state['disabled'] ?? true)===false
            && ($state['in_combat'] ?? true)===false && ($state['hostile_to_player'] ?? true)===false
            && ($state['talking_to_player'] ?? true)===false && ($state['life_state'] ?? '')==='alive'
            && in_array($state['posture'] ?? '',['normal','sitting'],true);
    }
    return false;
}

// Immutable acknowledged history for this exact owner, still recent, with the player now calm and alive.
function synthPlayerReactionEvidence($db, array $event, array $context, string $eventId, bool $requireQuiet = false): ?array
{
    $player=$context['player'];
    $row=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->recentPlayerEventEvidence(strval($event['session_id']),intval($event['generation']),intval($event['context_sequence']),$eventId);
    if ($row===false) throw new RuntimeException('player_reaction_history_read_failed');
    if (!$row) return null;
    $party=json_decode($row['party'],true,flags:JSON_THROW_ON_ERROR);
    $identity=array_intersect_key($player,array_flip(['form_id','origin_plugin','playthrough_id']));
    if (($party['schema'] ?? '')!=='synth.player.event.v1' || ($party['player'] ?? null)!=$identity
        || !is_int($party['capture_age_ms'] ?? null) || $party['capture_age_ms']<0
        || (float)$row['elapsed_ms']<0 || $party['capture_age_ms']+(float)$row['elapsed_ms']>60000) return null;
    if ($requireQuiet && $party['capture_age_ms']+(float)$row['elapsed_ms']<3000) return null;
    $transition=synthValidatePlayerEvent(($party['input_event'] ?? [])+['age_ms'=>$party['capture_age_ms']]);
    if ($transition['event_id']!==$eventId
        || intval($context['payload']['world']['game_time_ticks'] ?? 0)<$transition['after']['game_time_ticks']) return null;
    $playerAvailable=false;
    foreach ($context['payload']['actor_states'] ?? [] as $state) {
        if (array_intersect_key($state['actor'] ?? [],$identity)!=$identity) continue;
        $playerAvailable=($state['alive'] ?? false)===true && ($state['disabled'] ?? true)===false
            && ($state['in_combat'] ?? true)===false && intval($state['level'] ?? 0)>=$transition['after']['level'];
    }
    return $playerAvailable ? $transition : null;
}

// Admission already serializes the session and records protocol events. A fresh context cannot replay an old ID,
// and one end yields at most one remark across the generic and companion kinds.
function synthPlayerReactionFirstClaim($db, array $event, string $eventId, string $playthrough): bool
{
    $first=\Synth\Core\DbManager\Dao\ProtocolEventDao::current($db)->firstReactionRequestId(strval($event['session_id']),intval($event['generation']),$eventId,$playthrough);
    if ($first===false) throw new RuntimeException('player_reaction_claim_read_failed');
    return $first===$event['request_id'];
}

// Override legacy/custom victory cues only for a successfully bound native player reaction; retain RPG policy extras.
function synthApplyPlayerReactionPrompt(array &$prompts, array $reaction, string $template): void
{
    $type=match ($reaction['kind']) {'level_up'=>'rpg_lvlup','party_changed'=>'party_changed',default=>'combatend'};
    // The Prompts Manager wording of $key with the bound event text at its {comment} marker.
    $wording=static fn (string $key): string => \Synth\Managers\PromptManager\PromptDefaults::withComment(
        \Synth\Managers\PromptManager\PromptDefaults::effective($key),strval($reaction['text']));
    if ($reaction['kind']==='party_changed') {
        $prompts[$type]['cue']=[$wording('npc_party_change_comment').' Do not invent why they joined or left.'
            .' Do not ask a follow-up question, continue the conversation, or request an action. Output spoken dialogue only. '.$template];
        $prompts[$type]['player_request']=[$reaction['text']];
        return;
    }
    $constraint=$reaction['kind']==='level_up'
        ? 'Do not invent a perk, skill, reward, or the cause of this change.'
        : (!empty($reaction['hard_kill'])
            ? 'Do not assume victory, other defeated enemies or kills, weapons, or why combat stopped.'
            : 'Do not assume victory, defeated enemies, kills, weapons, or why combat stopped.');
    if (!empty($reaction['companion'])) {
        $prompts[$type]['cue']=[$wording('npc_combat_over_comment').' '.$constraint.' Do not describe specific moments of the fight.'
            .' Do not ask a follow-up question, continue the conversation, or request an action. Output spoken dialogue only. '.$template];
        $prompts[$type]['player_request']=[$reaction['text']];
        return;
    }
    $prompts[$type]['cue']=[$wording('npc_observation_comment')
        .' '.$constraint.' Being present now does not establish witnessing the earlier event. Do not claim you witnessed it.'
        .' Do not ask a follow-up question, continue the conversation, or request an action. Output spoken dialogue only. '.$template];
    $prompts[$type]['player_request']=[$reaction['text']];
}

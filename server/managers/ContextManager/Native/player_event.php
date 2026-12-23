<?php

// Typed sampled facts only; a transition cannot contain narration, an action, or a claimed witness.
function synthValidatePlayerEvent($event): array
{
    if (!is_array($event) || array_is_list($event)
        || count($event)!==6+count(array_intersect(array_keys($event),['participants','joined','left']))
        || array_diff(array_keys($event),['event_id','kind','before','after','interval_ms','age_ms','participants','joined','left'])
        || !is_string($event['event_id'] ?? null) || !preg_match('/^player:[1-9][0-9]{0,15}$/D',$event['event_id'])
        || intval(substr($event['event_id'],7))>9007199254740991
        || !in_array($event['kind'] ?? '',['level_up','combat_end','party_changed'],true)) {
        throw new DomainException('invalid_player_event');
    }
    foreach (['interval_ms'=>1,'age_ms'=>0] as $field=>$minimum) {
        if (!is_int($event[$field]) || $event[$field]<$minimum || $event[$field]>9007199254740991)
            throw new DomainException('invalid_player_event_time');
    }
    foreach (['before','after'] as $field) {
        $state=$event[$field];
        if (!is_array($state) || array_is_list($state) || count($state)!==3
            || array_diff(array_keys($state),['game_time_ticks','level','in_combat'])
            || !is_int($state['game_time_ticks'] ?? null) || $state['game_time_ticks']<1 || $state['game_time_ticks']>9007199254740991
            || !is_int($state['level'] ?? null) || $state['level']<1 || $state['level']>32767
            || !is_bool($state['in_combat'] ?? null)) throw new DomainException('invalid_player_event_state');
    }
    $before=$event['before'];$after=$event['after'];
    if ($after['game_time_ticks']<$before['game_time_ticks'] || $after['level']<$before['level']
        || match($event['kind']) {'level_up'=>$after['level']<=$before['level'],'combat_end'=>!$before['in_combat'] || $after['in_combat'],
            default=>false})
        throw new DomainException('unproven_player_transition');
    if (array_key_exists('participants',$event)) synthValidateCombatParticipants($event);
    if (($event['kind']==='party_changed')!==(isset($event['joined']) || isset($event['left']))) throw new DomainException('invalid_party_change');
    if ($event['kind']==='party_changed') synthValidatePartyMembers($event);
    return $event;
}

// Copied scene observations of companions who joined or left: identity and the shown name, never a claimed reason.
function synthValidatePartyMembers(array $event): void
{
    $seen=[];
    foreach (['joined','left'] as $field) {
        if (!array_key_exists($field,$event)) continue;
        $members=$event[$field];
        if (!is_array($members) || !array_is_list($members) || count($members)<1 || count($members)>16)
            throw new DomainException('invalid_party_change');
        foreach ($members as $member) {
            if (!is_array($member) || array_is_list($member) || count($member)!==4
                || array_diff(array_keys($member),['form_id','origin_plugin','playthrough_id','display_name'])
                || !is_string($member['form_id'] ?? null) || !preg_match('/^0x[0-9A-F]{8}$/D',$member['form_id'])
                || !is_string($member['origin_plugin'] ?? null) || $member['origin_plugin']==='' || strlen($member['origin_plugin'])>260
                || !is_string($member['playthrough_id'] ?? null) || $member['playthrough_id']==='' || strlen($member['playthrough_id'])>128
                || !is_string($member['display_name'] ?? null) || trim($member['display_name'])==='' || strlen($member['display_name'])>255
                || isset($seen[$member['form_id']])) throw new DomainException('invalid_party_change');
            $seen[$member['form_id']]=true;
        }
    }
}

// Copied encounter observations only: a teammate seen in combat before this end, never a claimed role or outcome.
function synthValidateCombatParticipants(array $event): void
{
    $participants=$event['participants'];
    if ($event['kind']!=='combat_end' || !is_array($participants) || !array_is_list($participants)
        || count($participants)<1 || count($participants)>8) throw new DomainException('invalid_combat_participants');
    $seen=[];
    foreach ($participants as $participant) {
        if (!is_array($participant) || array_is_list($participant) || count($participant)!==6
            || array_diff(array_keys($participant),['form_id','origin_plugin','playthrough_id','observed_game_time_ticks','in_combat','teammate'])
            || !is_string($participant['form_id'] ?? null) || !preg_match('/^0x[0-9A-F]{8}$/D',$participant['form_id'])
            || !is_string($participant['origin_plugin'] ?? null) || $participant['origin_plugin']==='' || strlen($participant['origin_plugin'])>260
            || !is_string($participant['playthrough_id'] ?? null) || $participant['playthrough_id']==='' || strlen($participant['playthrough_id'])>128
            || !is_int($participant['observed_game_time_ticks'] ?? null) || $participant['observed_game_time_ticks']<1
            || $participant['observed_game_time_ticks']>$event['after']['game_time_ticks']
            || ($participant['in_combat'] ?? null)!==true || ($participant['teammate'] ?? null)!==true
            || isset($seen[$participant['form_id']])) throw new DomainException('invalid_combat_participants');
        $seen[$participant['form_id']]=true;
    }
}

// Runs inside context admission's session lock/transaction; duplicate delivery never moves its original save frontier.
function synthPersistPlayerEvent($db, array $event): void
{
    $payload=$event['payload'];
    if (!isset($payload['player_event'])) return;
    if (($event['protocol_version'] ?? 1)!==2 || (($event['runtime_variant'] ?? '')!=='flat' && !\Synth\Managers\ContextManager\VrPlayerEvents::admits($event))
        || !in_array('context.player_events',$event['capabilities'] ?? [],true)) throw new DomainException('player_events_capability_required');
    $transition=synthValidatePlayerEvent($payload['player_event']);
    $player=array_intersect_key($payload['player'],array_flip(['form_id','origin_plugin','playthrough_id']));
    foreach ($transition['participants'] ?? [] as $participant) {
        if (!in_array('dialogue.companion_combat_comments',$event['capabilities'] ?? [],true)
            || $participant['playthrough_id']!==$payload['playthrough_id']
            || strcasecmp($participant['form_id'],$player['form_id'])===0) throw new DomainException('combat_participants_unbound');
    }
    foreach (array_merge($transition['joined'] ?? [],$transition['left'] ?? []) as $member) {
        if ($member['playthrough_id']!==$payload['playthrough_id'] || strcasecmp($member['form_id'],$player['form_id'])===0)
            throw new DomainException('party_members_unbound');
    }
    $input=$transition;unset($input['age_ms']);
    $owner=[$event['session_id'],$event['generation'],$payload['playthrough_id']];
    $partyJson=\Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->playerEventParty(strval($owner[0]),intval($owner[1]),strval($owner[2]),strval($transition['event_id']));
    if ($partyJson===false) throw new RuntimeException('player_event_history_read_failed');
    if ($partyJson!==null) {
        $previous=json_decode($partyJson,true,flags:JSON_THROW_ON_ERROR);
        if (($previous['player'] ?? null)!=$player || ($previous['input_event'] ?? null)!=$input)
            throw new DomainException('player_event_conflict');
        return;
    }
    $observed=null;
    foreach ($payload['actor_states'] ?? [] as $state) {
        $identity=array_intersect_key($state['actor'] ?? [],$player);
        if ($identity==$player) {$observed=$state;break;}
    }
    if (!$observed || $payload['player']['playthrough_id']!==$payload['playthrough_id']
        || intval($payload['world']['game_time_ticks'] ?? 0)<$transition['after']['game_time_ticks']
        || intval($observed['level'] ?? 0)<$transition['after']['level']) throw new DomainException('player_event_context_unproven');
    $name=str_replace('|',' ',trim($payload['player']['display_name']));
    $people='|'.$name.'|';
    if ($transition['kind']==='party_changed') {
        $names=static fn(array $members): string => implode(', ',array_map(static fn(array $member): string
            => str_replace('|',' ',trim(preg_replace('/[\p{C}<>{}]+/u',' ',$member['display_name']) ?? '')),$members));
        $data=trim((isset($transition['joined']) ? $names($transition['joined']).' joined '.$name.'\'s party. ' : '')
            .(isset($transition['left']) ? $names($transition['left']).' left '.$name.'\'s party.' : ''));
        foreach (array_merge($transition['joined'] ?? [],$transition['left'] ?? []) as $member)
            $people.=str_replace('|',' ',trim($member['display_name'])).'|';
    } else {
        $data=$transition['kind']==='level_up'
            ? $name.' reached level '.$transition['after']['level'].' (previous observed level '.$transition['before']['level'].').'
            : 'Combat ended near '.$name.'. This observation does not establish victory, kills, enemies or weapons.';
    }
    $metadata=['schema'=>'synth.player.event.v1','event_id'=>$transition['event_id'],'player'=>$player,
        'input_event'=>$input,'capture_age_ms'=>$transition['age_ms'],'snapshot_sequence'=>$payload['snapshot_sequence']];
    synth_protocol_persist_observation_history($db,$event,'player_event',$data,$people,'',$metadata,$transition['after']['game_time_ticks']);
    if ($transition['kind']==='party_changed') \Synth\Managers\WorldKnowledgeManager\GameplayLearning::partyChanged($db,$event,$transition);
}

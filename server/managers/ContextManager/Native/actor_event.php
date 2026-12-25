<?php

// Closed scalar contract. Source evidence cannot include prose, actions, inventory counts or witness claims.
function synthValidateActorEvents($batch): array
{
    $keys=static function($value,array $expected): bool {
        return is_array($value) && !array_is_list($value) && count($value)===count($expected)
            && !array_diff(array_keys($value),$expected);
    };
    $form=static fn($value): bool => is_string($value) && preg_match('/^0x[0-9A-Fa-f]{8}$/D',$value)
        && !in_array(strtoupper($value),['0X00000000','0XFFFFFFFF'],true);
    $plugin=static fn($value): bool => is_string($value) && strlen($value)<=255
        && !str_contains($value,"\0") && preg_match('#^[^/\\\\]+\.(esm|esp|esl)$#D',$value);
    $identity=static function($value)use($keys,$form,$plugin): bool {
        return $keys($value,['form_id','origin_plugin','playthrough_id']) && $form($value['form_id'])
            && $plugin($value['origin_plugin']) && is_string($value['playthrough_id'])
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$value['playthrough_id']);
    };
    $item=static function($value)use($keys,$form,$plugin): bool {
        return $keys($value,['form_id','origin_plugin','display_name','form_type']) && $form($value['form_id'])
            && $plugin($value['origin_plugin']) && is_string($value['display_name']) && trim($value['display_name'])!==''
            && strlen($value['display_name'])<=255 && is_int($value['form_type']) && $value['form_type']>=1 && $value['form_type']<=255;
    };
    if (!$keys($batch,['batch_id','age_ms','events']) || !is_string($batch['batch_id'])
        || !preg_match('/^actor:[1-9][0-9]{0,15}$/D',$batch['batch_id']) || intval(substr($batch['batch_id'],6))>9007199254740991
        || !is_int($batch['age_ms']) || $batch['age_ms']<0 || $batch['age_ms']>9007199254740991
        || !is_array($batch['events']) || !array_is_list($batch['events']) || count($batch['events'])<1 || count($batch['events'])>32)
        throw new DomainException('invalid_actor_events');
    foreach ($batch['events'] as $record) {
        if (!$keys($record,['kind','actor','other_form_id','other_actor','item','original_reference','unique_id','capture_delay_ms','player_knowledge'])
            || !in_array($record['kind'],['death','equipped','unequipped','resurrected'],true) || !$identity($record['actor'])
            || ($record['other_form_id']!==null && !$form($record['other_form_id']))
            || ($record['other_actor']!==null && (!$identity($record['other_actor'])
                || strcasecmp($record['other_actor']['form_id'],$record['other_form_id']??'')!==0
                || $record['other_actor']['playthrough_id']!==$record['actor']['playthrough_id']))
            || ($record['original_reference']!==null && !$form($record['original_reference']))
            || !is_int($record['unique_id']) || $record['unique_id']<0 || $record['unique_id']>65535
            || !is_int($record['capture_delay_ms']) || $record['capture_delay_ms']<0 || $record['capture_delay_ms']>2000
            || !in_array($record['player_knowledge'],['unavailable','player_equipment'],true))
            throw new DomainException('invalid_actor_event');
        if ($record['kind']==='death') {
            // A death item is only the killing blow's weapon (form type 43, WEAP).
            if (($record['item']!==null && (!$item($record['item']) || $record['item']['form_type']!==43))
                || $record['original_reference']!==null || $record['unique_id']!==0
                || $record['player_knowledge']!=='unavailable') throw new DomainException('invalid_actor_death');
        } elseif ($record['kind']==='resurrected') {
            // A dead NPC seen alive again (context.actor_events.resurrected.v1): no other actor, item or reference.
            if ($record['other_form_id']!==null || $record['other_actor']!==null || $record['item']!==null
                || $record['original_reference']!==null || $record['unique_id']!==0
                || $record['player_knowledge']!=='unavailable') throw new DomainException('invalid_actor_resurrection');
        } elseif ($record['other_form_id']!==null || $record['other_actor']!==null || !$item($record['item']))
            throw new DomainException('invalid_actor_equipment');
    }
    return $batch;
}

// Recheck identity against this owned context; only self equip/unequip can become player knowledge.
function synthBindActorEvents(array $batch,array $payload, bool $vr = false): array
{
    $identity=static fn(array $actor): array => array_intersect_key($actor,array_flip(['form_id','origin_plugin','playthrough_id']));
    $same=static fn(array $a,array $b): bool => strcasecmp($a['form_id'],$b['form_id'])===0
        && strcasecmp($a['origin_plugin'],$b['origin_plugin'])===0 && $a['playthrough_id']===$b['playthrough_id'];
    $player=$identity($payload['player']);
    $resolve=static function(array $actor)use($payload,$same): array {
        if ($actor['playthrough_id']!==$payload['playthrough_id']) throw new DomainException('actor_event_owner_mismatch');
        $matches=[];
        foreach ($payload['actor_states']??[] as $state) if ($same($actor,$state['actor'])) $matches[]=$state;
        if (count($matches)!==1 || $matches[0]['disabled']) throw new DomainException('actor_event_context_unproven');
        return $matches[0];
    };
    if ($player['playthrough_id']!==$payload['playthrough_id'] || strtoupper($player['form_id'])!=='0X00000014'
        || intval($payload['world']['game_time_ticks']??0)<1) throw new DomainException('actor_event_owner_mismatch');
    $known=[];
    foreach ($batch['events'] as $index=>$record) {
        $state=$resolve($record['actor']);
        if ($vr) \Synth\Managers\ContextManager\ActorObservations::requireLifeState($state, $record['kind']);
        if ($record['other_actor']!==null) $resolve($record['other_actor']);
        $self=$same($player,$record['actor']) && in_array($record['kind'],['equipped','unequipped'],true);
        if (($record['player_knowledge']==='player_equipment')!==$self) throw new DomainException('actor_event_knowledge_unproven');
        if ($self) $known[]=['index'=>$index,'event'=>$record,'subject_name'=>$state['actor']['display_name']??$payload['player']['display_name']];
    }
    return $known;
}

// Context admission holds the session transaction lock. Raw source batches never enter eventlog or NPC memory.
// Returns true only when this context stored a new batch (never for a retry).
function synthPersistActorEvents($db,array $event): bool
{
    $payload=$event['payload'];
    if (!isset($payload['actor_events'])) return false;
    if (($event['protocol_version']??1)!==2 || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
        || !in_array('context.actor_events',$event['capabilities']??[],true)) throw new DomainException('actor_events_capability_required');
    $batch=synthValidateActorEvents($payload['actor_events']);
    if (in_array('resurrected',array_column($batch['events'],'kind'),true)
        && !in_array('context.actor_events.resurrected.v1',$event['capabilities']??[],true))
        throw new DomainException('actor_resurrections_capability_required');
    $vr = $event['runtime_variant'] === 'vr';
    if ($vr) \Synth\Managers\ContextManager\ActorObservations::validateTransitions($event);
    $input=$batch;unset($input['age_ms']);
    $player=array_intersect_key($payload['player'],array_flip(['form_id','origin_plugin','playthrough_id']));
    $owner=[$event['session_id'],$event['generation'],$payload['playthrough_id'],$batch['batch_id']];
    $batches=\Synth\Core\DbManager\Dao\ActorEventBatchDao::current($db);
    $row=$batches->activePayloads(strval($owner[0]),intval($owner[1]),strval($owner[2]),strval($owner[3]));
    if ($row===false) throw new RuntimeException('actor_event_batch_read_failed');
    if ($row!==null) {
        // JSONB reorders object keys; canonicalize keys, never coerce scalar types or numeric-looking strings.
        if (synth_protocol_sort_keys(json_decode($row['player_payload'],true,flags:JSON_THROW_ON_ERROR))!==synth_protocol_sort_keys($player)
            || synth_protocol_sort_keys(json_decode($row['input_payload'],true,flags:JSON_THROW_ON_ERROR))!==synth_protocol_sort_keys($input))
            throw new DomainException('actor_event_batch_conflict');
        return false; // A retry never changes the original context, age or knowledge projection.
    }
    $known=synthBindActorEvents($batch,$payload,$vr);
    if (!$batches->insertForActiveContext(strval($owner[0]),intval($owner[1]),strval($owner[2]),strval($owner[3]),intval($payload['snapshot_sequence']),
        strval($event['request_id']),json_encode($player,JSON_THROW_ON_ERROR),json_encode($input,JSON_THROW_ON_ERROR),intval($batch['age_ms'])))
        throw new RuntimeException('actor_event_batch_insert_failed');
    synthPersistActorResurrections($db,$event,$batch);
    $known=synthPersistPlayerConsumption($db,$event,$batch,$known);
    if (!$known) return true;
    $descriptions=[];
    foreach ($known as $record) $descriptions[]=$record['subject_name'].' '.$record['event']['kind'].' '.$record['event']['item']['display_name'];
    $metadata=['schema'=>'synth.actor.equipment.v1','batch_id'=>$batch['batch_id'],'player'=>$player,'events'=>$known,
        'capture_age_ms'=>$batch['age_ms'],'snapshot_sequence'=>$payload['snapshot_sequence']];
    $name=str_replace('|',' ',trim($payload['player']['display_name']));
    synth_protocol_persist_observation_history($db,$event,'actor_equipment',implode('; ',$descriptions).
        '. Native equip/unequip observations; item labels describe base forms. Inventory counts, consumption and NPC witnesses are not established.',
        '|'.$name.'|','',$metadata,$payload['world']['game_time_ticks']);
    return true;
}

// One history line for each resurrected registered NPC of a new batch, for everyone present ("X has returned from the dead.").
// The player and unregistered actors leave no line; WorldKnowledge stops telling the death (GameplayLearning::actorDeaths).
function synthPersistActorResurrections($db,array $event,array $batch): void
{
    $payload=$event['payload'];
    $key=static fn(array $actor): string => strtoupper(strval($actor['form_id']??'')).'|'.strtolower(strval($actor['origin_plugin']??''));
    $names=[];
    foreach ($payload['actor_states']??[] as $state)
        if (is_array($state['actor']??null)) $names[$key($state['actor'])]=str_replace('|',' ',trim(strval($state['actor']['display_name']??'')));
    $returned=[];
    foreach ($batch['events'] as $record) {
        if ($record['kind']!=='resurrected' || strtoupper($record['actor']['form_id'])==='0X00000014') continue;
        $name=$names[$key($record['actor'])]??'';
        $owner=\Synth\Core\Entities\System\Npc::registeredEventActor($db,$payload['playthrough_id'],$record['actor']);
        if ($name!=='' && $owner!==null) $returned[$owner]=$name;
    }
    if (!$returned) return;
    $returned=array_values($returned);
    $present=[str_replace('|',' ',trim(strval($payload['player']['display_name']??'')))];
    foreach ($payload['audience']??[] as $member) $present[]=str_replace('|',' ',trim(strval($member['display_name']??'')));
    $people='|'.implode('|',array_values(array_unique(array_filter(array_merge($present,$returned),static fn(string $n): bool => $n!=='')))).'|';
    $text=implode(' ',array_map(static fn(string $name): string => $name.' has returned from the dead.',$returned));
    synth_protocol_persist_observation_history($db,$event,'actor_resurrection',$text,$people,strval($payload['world']['location']??''),
        ['schema'=>'synth.actor.resurrection.v1','batch_id'=>$batch['batch_id'],'actors'=>$returned,'snapshot_sequence'=>$payload['snapshot_sequence']],
        intval($payload['world']['game_time_ticks']??0)>0 ? intval($payload['world']['game_time_ticks']) : intval($payload['snapshot_sequence']));
}

// Aid use (Fallout 4 reports chems, food and Stimpaks as an equip of an ALCH form, type 48) becomes one 'player_consume'
// history line for the player and everyone present ("Sole Survivor uses Jet."); returns the other known records, which
// keep the player-only actor_equipment line. An ALCH unequip (the engine sends one after use) is dropped. Gated by
// PLAYER_CONSUME_HISTORY and SMALL_GAMEPLAY_EVENTS (both default on); either off leaves every record on the actor_equipment
// line as before.
function synthPersistPlayerConsumption($db,array $event,array $batch,array $known): array
{
    $enabled=\Synth\Bootstrap::config('PLAYER_CONSUME_HISTORY');
    if (!$known || ($enabled!==null && !filter_var($enabled,FILTER_VALIDATE_BOOLEAN))
        || !\Synth\Managers\ContextManager\WorldEventHistory::enabled()) return $known;
    $payload=$event['payload'];
    $rest=[];
    $items=[];
    foreach ($known as $record) {
        $item=$record['event']['item'];
        if ($item['form_type']!==48) { $rest[]=$record; continue; }
        if ($record['event']['kind']!=='equipped') continue;
        $key=strtoupper($item['form_id']).'|'.strtolower($item['origin_plugin']);
        $items[$key]??=['form_id'=>$item['form_id'],'origin_plugin'=>$item['origin_plugin'],
            'display_name'=>str_replace('|',' ',trim($item['display_name'])),'count'=>0];
        $items[$key]['count']++;
    }
    if (!$items) return $rest;
    // Repeat window: an item already told for this playthrough in the last PLAYER_CONSUME_REPEAT_SECONDS real seconds (0 = no
    // window) is not told again.
    $seconds=max(0,min(3600,intval(\Synth\Bootstrap::config('PLAYER_CONSUME_REPEAT_SECONDS')??30)));
    $recent=$seconds===0 ? [] : \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->recentPlayerConsumeItems(strval($payload['playthrough_id']),$seconds);
    if ($recent===false) throw new RuntimeException('player_consume_history_read_failed');
    $items=array_values(array_diff_key($items,array_flip($recent)));
    if (!$items) return $rest;
    $player=str_replace('|',' ',trim(strval($payload['player']['display_name']??'')));
    $present=[$player];
    foreach ($payload['audience']??[] as $member) $present[]=str_replace('|',' ',trim(strval($member['display_name']??'')));
    $people='|'.implode('|',array_values(array_unique(array_filter($present,static fn(string $n): bool => $n!=='')))).'|';
    $formatItem=static function(array $i): string {
        $label=\Synth\Managers\ContextManager\WorldEventComment::consumableCategoryLabel($i['display_name']);
        $text=$i['display_name'].($label!==null ? ' ['.$label.']' : '');
        return $i['count']>1 ? $text.' x'.$i['count'] : $text;
    };
    if (count($items)===1) {
        $label=\Synth\Managers\ContextManager\WorldEventComment::consumableCategoryLabel($items[0]['display_name']);
        $used=$items[0]['display_name'].($label!==null ? ' ['.$label.']' : '').($items[0]['count']>1 ? ' ('.$items[0]['count'].' times)' : '');
    } else {
        $used=implode(', ',array_map($formatItem,$items));
    }
    $notable=\Synth\Managers\ContextManager\WorldEventComment::notableConsumables($items);
    $categories=[];
    foreach ($items as $i) {
        $cat=\Synth\Managers\ContextManager\WorldEventComment::consumableCategory($i['display_name']);
        if ($cat!==null && !in_array($cat,$categories,true)) $categories[]=$cat;
    }
    synth_protocol_persist_observation_history($db,$event,'player_consume',($player!==''?$player:'Player').' uses '.$used.'.',$people,
        strval($payload['world']['location']??''),['schema'=>'synth.player.consume.v1','batch_id'=>$batch['batch_id'],'items'=>$items,
        'notable_consumables'=>$notable,'consumable_categories'=>$categories,
        'capture_age_ms'=>$batch['age_ms'],'snapshot_sequence'=>$payload['snapshot_sequence']],intval($payload['world']['game_time_ticks']));
    return $rest;
}

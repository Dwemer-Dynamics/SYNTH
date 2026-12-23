<?php

// This file performs no work at include time. Model dialogue never authorizes a player debit.
function synth_player_item_same_actor(array $left, array $right): bool
{
    foreach (['form_id','origin_plugin','playthrough_id'] as $field) {
        if (!is_string($left[$field] ?? null) || !is_string($right[$field] ?? null)
            || ($field==='playthrough_id' ? $left[$field]!==$right[$field] : strcasecmp($left[$field],$right[$field])!==0)) return false;
    }
    return true;
}

// Parse the player's offer independently of the model's proposed action.
function synth_player_item_offer_terms(string $text, ?string $addressedNpcName = null): ?array
{
    if (strlen($text)>8192 || preg_match('//u',$text)!==1
        || preg_match('/\b(?:don[\x27\x{2019}]?t|do not|never|not|stop|if|suppose|pretend|borrow|loan|trade|sell|buy|said|says|asked|told|say|repeat|quote|example)\b/iu',$text)) return null;
    $text=trim($text);
    if ($addressedNpcName!==null && trim($addressedNpcName)!=='') {
        $npc=preg_quote(trim($addressedNpcName),'/');
        $text=preg_replace('/^'.$npc.'\s*[:,]\s*|\s*,\s*'.$npc.'[.!]?\s*$/iu','',$text);
    }
    $text=preg_replace('/^(?:(?:ok(?:ay)?|please|try again)\s*[,;]?\s+(?:and\s+)?)+/iu','',$text);
    $tail=synth_player_gift_statement_tail($text);
    if ($tail!==null) {
        if (synth_player_gift_statement_kind($text,$addressedNpcName)!=='named') return null;
        $phrase=$tail;
    } elseif (preg_match('/^(?:take|grab|accept|keep|help yourself to|I give you|I am giving you|I[\'’]m giving you|you can have|I (?:want|would like) you to have)\s+(.+)$/iuD',$text,$match)) {
        $phrase=$match[1];
    } elseif (preg_match('/^this\s+(.+)\s+is for you[.!]?$/iuD',$text,$match)) {
        $phrase=$match[1];
    } else {
        return null;
    }

    $phrase=rtrim(trim($phrase),'.!');
    $literalNames=[$phrase,preg_replace('/^(?:my|the|this|that|these|those|an?)\s+/iu','',$phrase)];
    $phrase=preg_replace('/(?:\s+(?:from (?:me|(?:my|the) (?:pack|backpack|inventory))|as a gift|for you|please))+$/iu','',$phrase);
    $phrase=preg_replace('/^(?:my|the|this|that|these|those)\s+/iu','',$phrase);
    $numberWords=['zero'=>0,'one'=>1,'two'=>2,'three'=>3,'four'=>4,'five'=>5,'six'=>6,'seven'=>7,
        'eight'=>8,'nine'=>9,'ten'=>10,'eleven'=>11,'twelve'=>12,'thirteen'=>13,'fourteen'=>14,
        'fifteen'=>15,'sixteen'=>16,'seventeen'=>17,'eighteen'=>18,'nineteen'=>19,'twenty'=>20,
        'thirty'=>30,'forty'=>40,'fifty'=>50,'sixty'=>60,'seventy'=>70,'eighty'=>80,'ninety'=>90];
    $amount=1;
    if (preg_match('/^(\S+)\s+(.+)$/uD',$phrase,$match)) {
        $token=mb_strtolower($match[1],'UTF-8');
        if (ctype_digit($token) || isset($numberWords[$token])) {
            $amount=$numberWords[$token] ?? (int)$token;
            if (!preg_match('/^of\s+/iu',$match[2])) {
                $literalNames[]=$phrase;
                if (ctype_digit($token)) $literalNames[]='.'.$phrase;
            }
            $phrase=preg_replace('/^(?:of\s+)?(?:(?:my|the|this|that|these|those)\s+)?/iu','',$match[2]);
            if (preg_match('/^(\p{L}+)(?:\s|$)/u',$phrase,$next)
                && (isset($numberWords[mb_strtolower($next[1],'UTF-8')]) || preg_match('/^(?:hundred|thousand|million)$/iuD',$next[1]))) return null;
        } elseif (preg_match('/^(?:[+-]\d+|\d+[.,]\d+)$/D',$token)
            || (str_contains($token,'-') && isset($numberWords[explode('-',$token,2)[0]]))) {
            return null;
        }
    }
    $selector=trim(preg_replace('/^an?\s+/iu','',$phrase));
    if ($selector==='' || $amount<1 || $amount>1000000 || preg_match('/[,;!?\r\n]|\bfrom\b/iu',$selector)
        || preg_match('/^(?:it|one|that one|this one|other one|them|his|her|their|someone else[\'’]s)(?:\s|$)/iu',$selector)) return null;
    return ['selector'=>$selector,'amount'=>$amount,'literal_names'=>array_diff(array_unique($literalNames),[$selector])];
}

function synth_player_item_offer(string $text, ?string $addressedNpcName = null): bool
{
    return synth_player_item_offer_terms($text,$addressedNpcName)!==null;
}

// Audio consent is frozen before optional respeech and bound to this exact input hash, never a global last line.
function synth_player_item_request_text(array $event, $db=null): ?string
{
    if (!in_array($event['type'] ?? '',['input_text','input_audio'],true)) return null;
    if ($event['type']==='input_text') return is_string($event['payload']['text'] ?? null) ? $event['payload']['text'] : null;
    $frozen=\Synth\Bootstrap::config('SYNTH_PLAYER_ITEM_INPUT') ?? [];
    if (isset($frozen['owner_sha256'],$frozen['text']) && hash_equals($frozen['owner_sha256'],hash('sha256',synth_protocol_canonical_json($event)))) return $frozen['text'];
    return null;
}

function synth_player_item_request_allowed(array $event, $db=null, ?array $context=null): bool
{
    if (!synth_protocol_supports_player_items($event) || ($event['payload']['control']['mode'] ?? '')==='NARRATOR'
        || ($text=synth_player_item_request_text($event,$db))===null) return false;
    if ($context===null && is_object($db) && (strpbrk($text,',:')!==false || synth_player_gift_statement_tail($text)!==null)) {
        $context=synth_protocol_current_context($db,$event);
    }
    return synth_player_item_offer($text,$context['target']['display_name'] ?? null);
}

// Mirror the native selector: exact unique name, or exact BaseID with optional exact instance name.
function synth_player_item_select(array $view, string $selector): ?array
{
    if (!in_array($view['inventory_observation'] ?? '',['complete','partial'],true) || $selector==='' || strlen($selector)>255) return null;
    $id=null;$name=$selector;
    if (preg_match('/^(?:0x)?([0-9a-f]{8})(?::(.+))?$/Di',$selector,$m)) {
        $id='0x'.$m[1];$name=$m[2] ?? '';
    } elseif (strncasecmp($selector,'0x',2)===0) return null;
    if ($id===null && $view['inventory_observation']!=='complete') return null;
    $matches=[];
    foreach ($view['items'] ?? [] as $item) {
        if (($id===null || strcasecmp($item['form_id'] ?? '',$id)===0) && ($name==='' || ($item['display_name'] ?? '')===$name)) $matches[]=$item;
    }
    return count($matches)===1 ? $matches[0] : null;
}

function synth_player_item_offer_matches(array $view, string $selector): array
{
    if (preg_match('/^(?:0x)?[0-9a-f]{8}(?::.+)?$/Di',$selector)) {
        $item=synth_player_item_select($view,$selector);
        return $item===null ? [] : [$item];
    }
    if (($view['inventory_observation'] ?? '')!=='complete') return [];
    $normalize=static fn(string $name): string => mb_strtolower(preg_replace('/\s+/u',' ',trim($name)),'UTF-8');
    $spoken=$normalize($selector);
    $exact=[];
    $short=[];
    foreach ($view['items'] ?? [] as $item) {
        $name=$normalize($item['display_name']);
        if ($spoken===$name || $spoken===$name.'s') $exact[]=$item;
        elseif (str_ends_with($name,' '.$spoken) || str_ends_with($name.'s',' '.$spoken)) $short[]=$item;
    }
    return $exact ?: $short;
}

function synth_player_item_validate($db, array $event, array $action, array $context, bool $acceptedAudio=false): array
{
    $text=synth_player_item_request_text($event,$db);
    // A later audio receipt has the already-authorized stored action, but no raw transcript in this process.
    $storedAudioIntent=$acceptedAudio && $text===null && ($event['type'] ?? '')==='input_audio';
    $offer=$text===null ? null : synth_player_item_offer_terms($text,$context['target']['display_name'] ?? null);
    if (!synth_protocol_supports_player_items($event) || ($event['payload']['control']['mode'] ?? '')==='NARRATOR'
        || (!$storedAudioIntent && $offer===null)
        || !synth_player_item_same_actor($action['actor'] ?? [],$context['target'] ?? [])
        || !synth_player_item_same_actor($action['target'] ?? [],$context['player'] ?? [])) throw new DomainException('player_item_explicit_request_required');
    $args=(array)($action['arguments'] ?? []);
    $view=synth_protocol_inventory_action_context($context,$context['player'],'');
    $item=synth_player_item_select($view,$args['item'] ?? '');
    $quantity=$args['amount'] ?? 1;
    if (!$item || ($item['equipped'] ?? null)!==false || !is_int($quantity) || $quantity<1 || $quantity>1000000
        || !is_int($item['count'] ?? null) || $item['count']<$quantity
        || (strcasecmp($item['form_id'] ?? '','0x0000000F')===0 && strcasecmp($item['origin_plugin'] ?? '','Fallout4.esm')===0))
        throw new DomainException('player_item_inventory_unavailable');
    if (!$storedAudioIntent) {
        if ($quantity!==$offer['amount'] || synth_player_item_offer_matches($view,$offer['selector'])!==[$item])
            throw new DomainException('player_item_offer_mismatch');
        // Quantity and politeness words can also be part of a literal inventory name.
        foreach ($offer['literal_names'] as $literal) {
            $matches=synth_player_item_offer_matches($view,$literal);
            if ($matches && ($quantity!==1 || $matches!==[$item])) throw new DomainException('player_item_offer_mismatch');
        }
    }
    return $item;
}

function synth_player_gift_count(array $view, array $selected): ?int
{
    if (($view['inventory_observation'] ?? $view['observation'] ?? '')!=='complete') return null;
    $count=0;
    foreach ($view['items'] ?? [] as $item) {
        if (strcasecmp($item['form_id'] ?? '',$selected['form_id'])!==0 || strcasecmp($item['origin_plugin'] ?? '',$selected['origin_plugin'])!==0
            || ($item['display_name'] ?? '')!==$selected['display_name'] || ($item['form_type'] ?? null)!==$selected['form_type']) continue;
        if (!is_int($item['count'] ?? null) || $item['count']<1 || $item['count']>2147483647) return null;
        $count+=$item['count'];
    }
    return $count;
}

// A gift exists only for an accepted terminal result and a conserved, paired inventory change.
function synth_player_gift_proof(array $parent, array $action, array $context, array $result, $db=null, bool $acceptedAudio=false): ?array
{
    if (($result['schema'] ?? '')!=='synth.action.transfer-result.v2' || ($result['status'] ?? '')!=='succeeded') return null;
    try { $item=synth_player_item_validate($db,$parent,$action,$context,$acceptedAudio); }
    catch (DomainException $e) { return null; }
    $donor=$result['inventory'] ?? [];$recipient=$result['recipient_inventory'] ?? [];
    if (!synth_player_item_same_actor($donor['actor'] ?? [],$action['target']) || !synth_player_item_same_actor($recipient['actor'] ?? [],$action['actor'])) return null;
    $donorBefore=synth_player_gift_count(synth_protocol_inventory_action_context($context,$action['target'],''),$item);
    $recipientBefore=synth_player_gift_count(synth_protocol_inventory_action_context($context,$action['actor'],''),$item);
    $donorAfter=synth_player_gift_count($donor,$item);$recipientAfter=synth_player_gift_count($recipient,$item);
    $quantity=((array)$action['arguments'])['amount'] ?? 1;
    if ($donorBefore===null || $recipientBefore===null || $donorAfter===null || $recipientAfter===null
        || $donorBefore-$donorAfter!==$quantity || $recipientAfter-$recipientBefore!==$quantity) return null;
    return ['schema'=>'synth.player-gift.v1','action_id'=>$result['action_id'],'donor'=>$action['target'],'recipient'=>$action['actor'],
        'item'=>array_intersect_key($item,array_flip(['form_id','origin_plugin','display_name','form_type','value','weight'])),
        'amount'=>$quantity,'meaning'=>'gift','valuation'=>'recipient_decides'];
}

function synth_player_gift_for_event($db, array $event): ?array
{
    if (($event['type'] ?? '')!=='action_result' || (!synth_protocol_supports_player_items($event) && !synth_protocol_supports_gift_menu($event))) return null;
    $result=$event['payload']['result'] ?? [];
    if (($result['status'] ?? '')!=='succeeded' || empty($result['action_id']) || empty($result['idempotency_key'])) return null;
    try { $row=\Synth\Core\DbManager\Dao\ActionIntentDao::current($db)->giftProof(strval($result['action_id']),strval($result['idempotency_key']),strval($event['session_id']),
        strval($event['turn_id']),intval($event['generation']),synth_protocol_canonical_json($result),synth_protocol_canonical_json($event)); }
    catch (Throwable $failure) { return null; }
    if (!$row) return null;
    $parent=synth_protocol_decode_json($row['canonical_event']);
    foreach (['session_id','turn_id','generation','context_sequence','runtime_variant'] as $field) if (($parent[$field] ?? null)!==($event[$field] ?? null)) return null;
    $context=synth_protocol_current_context($db,$parent);
    if (!$context) return null;
    $action=['actor'=>['form_id'=>$row['full_form_id'],'origin_plugin'=>$row['origin_plugin'],'playthrough_id'=>$row['playthrough_id']],
        'target'=>['form_id'=>$row['player_form_id'],'origin_plugin'=>$row['player_plugin'],'playthrough_id'=>$row['player_playthrough']],
        'arguments'=>synth_protocol_decode_json($row['arguments'])];
    if ($row['action_name']==='OpenInventory') return synth_gift_menu_proof($parent,
        $action+['name'=>'open_inventory','capability'=>'action.open_inventory','server_code'=>'OpenInventory'],$context,$result,true);
    return synth_player_gift_proof($parent,$action,$context,$result,$db,true);
}

// Capture the recipient's actual save-scoped personality once; providers never read a mutable global NPC.
function synth_player_gift_perspective($db, array $event, int $actorId): ?array
{
    require_once dirname(__DIR__, 3).'/workers/Profiles/Native/synth_profile_state.php';
    $rows=\Synth\Core\DbManager\Dao\NpcDao::current($db)->profileRowsByActor($actorId);
    if (count($rows ?: [])!==1) return null;
    $profile=$rows[0];$saved=synth_profile_visible($db,$event,$actorId);
    $fields=$saved['fields'] ?? synth_profile_fields($profile);
    $bio=$profile['npc_static_bio'] ?? '';
    if (!is_string($bio) || strlen($bio)>32768 || !preg_match('//u',$bio)) return null;
    return ['actor_identity_id'=>$actorId,'profile_id'=>intval($profile['id']),'name'=>$profile['npc_name'],
        'biography'=>$bio,'profile_revision'=>$saved['revision'] ?? null,'fields'=>$fields];
}

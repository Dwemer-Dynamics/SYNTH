<?php

require_once dirname(__DIR__, 3).'/lib'.'/autoload.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_jev_actions.php';

require_once(dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_command_payload.php');
require_once(dirname(__DIR__, 3).'/managers/TtsStudio/Native/npc_tts_status.php');
require_once __DIR__.'/synth_protocol_state.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_combat_target.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_attack_actions.php';
require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_social_contract.php';
require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/synth_location.php';

// An explicit validated wire event gives request-local context; otherwise the legacy request globals do.
function synth_protocol_response_context(?array $wire = null): array
{
    if ($wire !== null) {
        return ['session_id' => strval($wire['session_id']), 'request_id' => strval($wire['request_id']),
            'turn_id' => strval($wire['turn_id']), 'generation' => intval($wire['generation']),
            'runtime_variant' => strval($wire['runtime_variant']), 'protocol_version' => intval($wire['protocol_version']),
            'context_sequence' => intval($wire['context_sequence'] ?? 0)];
    }
    $event = is_array(\Synth\Bootstrap::requestEvent() ?? null) ? \Synth\Bootstrap::requestEvent() : [];
    return [
        'session_id' => strval($event['json']['session_id'] ?? $event['session_id'] ?? ''),
        'request_id' => strval($event['request_id'] ?? \Synth\Bootstrap::config('SYNTH_REQUEST_ID') ?? ''),
        'turn_id' => strval($event['turn_id'] ?? \Synth\Bootstrap::config('SYNTH_TURN_ID') ?? ''),
        'generation' => intval($event['generation'] ?? \Synth\Bootstrap::config('SYNTH_GENERATION') ?? 0),
        'runtime_variant' => strval($event['runtime_variant'] ?? \Synth\Bootstrap::config('SYNTH_RUNTIME_VARIANT') ?? 'flat'),
        'protocol_version' => intval($event['protocol_version'] ?? 1),
        'context_sequence' => intval($event['context_sequence'] ?? 0),
    ];
}

function synth_protocol_encode_response_line(string $type, array $payload, string $suffix, ?array $wire = null): string
{
    $context = synth_protocol_response_context($wire);
    $line = [
        'schema' => 'synth.response.line.v' . $context['protocol_version'],
        'protocol_version' => $context['protocol_version'],
        'type' => $type,
        'line_id' => ($context['request_id'] !== '' ? $context['request_id'] : 'response') . ':' . $suffix,
        'request_id' => $context['request_id'],
        'turn_id' => $context['turn_id'],
        'generation' => $context['generation'],
        'game' => 'fo4',
        'runtime_variant' => $context['runtime_variant'],
        'payload' => $payload,
    ];
    if ($context['protocol_version'] === 2) $line['context_sequence'] = $context['context_sequence'];
    // action.before_reply.v1: CombatDecideFirst::send() marks its one action line so the client starts it while the reply streams.
    if ($type === 'action' && $context['protocol_version'] === 2 && !empty(\Synth\Bootstrap::config('SYNTH_ACTION_BEFORE_REPLY'))) {
        $line['delivery'] = 'before_reply';
    }
    if ($type === 'dialogue') {
        // A companion order names the exact NPC reply line it rides on.
        \Synth\Managers\ActionsManager\CompanionOrders::noteReplyLine($line);
    }
    return json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
}

function synth_protocol_write_response_line(string $type, array $payload, string $suffix, array $routeMetadata = []): void
{
    $wire = synth_protocol_encode_response_line($type, $payload, $suffix);
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    $ownedRechat=synth_protocol_owns_rechat($event);
    if ($ownedRechat && in_array($type,['dialogue','action'],true)) {
        if (empty(\Synth\Bootstrap::claimedRequest())) throw new LogicException('rechat_emission_claim_required');
        $line=json_decode($wire,true,flags:JSON_THROW_ON_ERROR);
        foreach (['request_id','turn_id','generation','context_sequence','runtime_variant','protocol_version'] as $field) {
            if (($line[$field] ?? null)!==($event[$field] ?? null)) throw new LogicException('rechat_emission_owner_mismatch');
        }
        if ($type==='action' && !synth_rechat_preparing($event)) {
            require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_emission.php';
            synth_rechat_assert_action_emission(\Synth\Bootstrap::db(),$event,$payload['action'] ?? [],true);
        }
    }
    // An owned rechat dialogue line has already required the claim above.
    $wire = synth_protocol_prepare_line(\Synth\Bootstrap::db() ?? null, $event, !empty(\Synth\Bootstrap::claimedRequest()),
        $type, $wire, $routeMetadata);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', (\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_BODY') ?? '') . $wire);
    echo $wire;
    if ($type==='action' && is_array($payload['action']??null)) {
        $issued=$payload['action'];$policy=synth_jev_action_policy();
        $code=match($issued['name']??'') {'wait_here'=>'WaitHere','release_wait'=>'ReleaseWait',default=>null};
        if($code!==null){
            $trace=['action_code'=>$code,'action_id'=>$issued['action_id']??'',
                'status'=>'dispatched','reason'=>'emitted','route'=>$policy===null?'ordinary_llm':
                    ((\Synth\Bootstrap::config('SYNTH_JEV_WAIT_HANDOFF')??'')===synth_jev_action_owner($event)?'jev_handoff':'jev_narrowed')];
            if($policy!==null){$trace['selected_code']=$policy['code'];$trace['confidence']=$policy['confidence']??null;}
            if(is_numeric(\Synth\Bootstrap::config('SYNTH_TURN_START_TIME')??null))
                $trace['elapsed_ms']=round((microtime(true)-(float)\Synth\Bootstrap::config('SYNTH_TURN_START_TIME'))*1000,2);
            try { synth_jev_action_trace('dispatch',$event,$trace); }
            catch(Throwable) { /* Logging cannot invalidate an already emitted command. */ }
        }
    }
    synth_protocol_flush_output();
}

// Records the speaker/utterance route of a claimed owned-rechat or v2 turn-owned dialogue line before it is
// buffered or sent. Shared by the legacy writer and request-local protocol output (which passes its explicit
// claimed owner); returns the bytes to deliver.
function synth_protocol_prepare_line($db, array $event, bool $claimed, string $type, string $wire, array $routeMetadata = [],
    ?SYNTHClaimedRequest $owner = null): string
{
    if ($claimed && in_array($type, ['action', 'social_task'], true)) {
        if (synth_rechat_preparing($event)) {
            if ($type !== 'action' || !synth_protocol_owns_rechat($event)
                || !in_array('speech.rechat_actions.v1', $event['capabilities'] ?? [], true)) {
                throw new LogicException('rechat_preparation_action');
            }
            // Check the actual wire, including callers that bypass the legacy writer.
            require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_emission.php';
            $buffered = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
            if (($buffered['type'] ?? '') !== 'action') throw new LogicException('rechat_preparation_action');
            foreach (['request_id','turn_id','generation','context_sequence','runtime_variant','protocol_version'] as $field) {
                if (($buffered[$field] ?? null) !== ($event[$field] ?? null)) {
                    throw new LogicException('rechat_emission_owner_mismatch');
                }
            }
            synth_rechat_assert_action_emission($db, $event, $buffered['payload']['action'] ?? [], true);
        }
        \Synth\Managers\ContextManager\Spectator::assertDelivery($db, $event);
    }
    if ($type === 'dialogue' && $claimed && (synth_protocol_owns_rechat($event) || (($event['protocol_version'] ?? 1) === 2
        && intval($event['context_sequence'] ?? 0) > 0
        && in_array('dialogue.turn_ownership', $event['capabilities'] ?? [], true)))) {
        require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_routes.php';
        $wire = synth_rechat_record_emitted_route($db, $event, $wire, $routeMetadata, $owner);
        $line = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
        $utterance = $line['payload']['speech']['utterance_id'] ?? $routeMetadata['utterance_id']
            ?? $routeMetadata['metadata']['utterance_id'] ?? null;
        synth_receipt_note_route(is_string($utterance) ? $utterance : null, !empty($line['payload']['receipt_required']));
    } elseif ($type === 'dialogue') {
        if (in_array($event['type'] ?? '', ['input_text','input_audio'], true)
            && ($event['payload']['control']['mode'] ?? '') === 'DIRECTOR'
            && (\Synth\Managers\ContextManager\Spectator::npcTurn()
                || \Synth\Managers\ContextManager\Spectator::enabled($db))) {
            throw new SYNTHProtocolCancelled('request_cancelled');
        }
        \Synth\Managers\ContextManager\Spectator::assertUnroutedDelivery($db, $routeMetadata);
    }
    return $wire;
}

// Ordinary delivery receipts, request-local. An enrolled NPC line's emission-time prechat and chat rows are never
// written: only an accepted heard receipt inserts its history. A held row is written once the line's route shows it
// was not enrolled (or its line never reached a route), so no row is ever inserted and later rewritten. Streaming
// lines are routed before returnLines logs them; buffered lines are routed later, at emission. Diagnostics stay.
function synth_receipt_history_owner(): bool
{
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
    if (empty(\Synth\Bootstrap::claimedRequest()) || !is_array($event)) return false;
    require_once dirname(__DIR__, 3).'/core/dbmanager/dao/UtteranceDao.php';
    return \Synth\Core\DbManager\Dao\UtteranceDao::ordinaryOrigin($event, \Synth\Core\DbManager\Dao\UtteranceDao::DELIVERY_RECEIPTS);
}

function synth_receipt_note_route(?string $utterance, bool $enrolled): void
{
    if ($utterance === null || $utterance === '') return;
    \Synth\Bootstrap::setAt('SYNTH_RECEIPT_ROUTED', $utterance, $enrolled);
    if (!$enrolled) synth_receipt_release_history($utterance);
    else \Synth\Bootstrap::unsetPath('SYNTH_RECEIPT_HELD_HISTORY', [$utterance]);
}

// True when the caller must not log these rows now: they belong to an enrolled line or wait for its route.
function synth_receipt_hold_history(string $utterance, array $rows): bool
{
    if (synth_rechat_preparing(\Synth\Bootstrap::requestEvent()['json'] ?? [])) return true;
    if ($utterance === '' || !synth_receipt_history_owner()) return false;
    if (array_key_exists($utterance, \Synth\Bootstrap::config('SYNTH_RECEIPT_ROUTED') ?? [])) return \Synth\Bootstrap::config('SYNTH_RECEIPT_ROUTED')[$utterance];
    \Synth\Bootstrap::setAt('SYNTH_RECEIPT_HELD_HISTORY', $utterance, array_merge(
        \Synth\Bootstrap::config('SYNTH_RECEIPT_HELD_HISTORY')[$utterance] ?? [], $rows));
    return true;
}

// Null releases every held row whose line never reached a route (an unresolved speaker), as before receipts.
function synth_receipt_release_history(?string $utterance = null): void
{
    $held = \Synth\Bootstrap::config('SYNTH_RECEIPT_HELD_HISTORY') ?? [];
    foreach ($utterance === null ? array_keys($held) : [$utterance] as $key) {
        $rows = $held[$key] ?? [];
        \Synth\Bootstrap::unsetPath('SYNTH_RECEIPT_HELD_HISTORY', [$key]);
        foreach ($rows as $row) logEvent($row);
    }
}

function synth_protocol_flush_output(): void
{
    if (ob_get_level()) {
        @ob_flush();
    }
    @flush();
}

// Streaming responses are uncached and unbuffered by proxies; single-shot terminal bodies are never stored.
function synth_protocol_ndjson_headers(bool $streaming): void
{
    if ($streaming) {
        @ini_set("display_errors", "0");
        @ini_set("output_buffering", "0");
        @ini_set("zlib.output_compression", "0");
    }
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header('Content-Type: application/x-ndjson; charset=utf-8');
    if ($streaming) {
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        return;
    }
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

// The configured server version, else 'source', opens every response.
function synth_protocol_start_payload(?array $event = null): array
{
    $payload = ['server_version' => strval(\Synth\Bootstrap::config('SYNTH_SERVER_VERSION') ?? 'source')];
    // Every response to a request that carried a conversation_id echoes it unchanged, on both dialogue lanes.
    $conversation = \Synth\Managers\Conversation\ConversationManager::idOf($event ?? (\Synth\Bootstrap::requestEvent()['json'] ?? null));
    if ($conversation !== null) $payload['conversation_id'] = $conversation;
    return $payload;
}

function synth_protocol_ensure_response_started(): void
{
    if (!empty(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_STARTED'))) {
        return;
    }
    // A direct status can start the real response before the buffered lines are drained.
    synth_discard_json_response_buffer();
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_STARTED', true);
    synth_protocol_write_response_line('response_start', synth_protocol_start_payload(), 'start');
}

function synth_protocol_next_line_suffix(string $kind): string
{
    $next = intval(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_SEQUENCE') ?? 0) + 1;
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', $next);
    return $kind . ':' . $next;
}

// An explicit event and connection replace the request globals (durable speech admission passes both).
function synth_protocol_response_speaker(string $speaker, ?string $speechRole = null, ?array $event = null, $explicitDb = null): ?array
{
    $event=$event ?? \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (function_exists('synth_protocol_owns_rechat') && synth_protocol_owns_rechat($event)) {
        $db=$explicitDb ?? \Synth\Bootstrap::db() ?? null;
        $identity=$db ? synth_protocol_resolve_speaker_identity($db,$speaker) : null;
        $requestedRole=$speechRole ?? \Synth\Bootstrap::config('SYNTH_SPEECH_ROLE') ?? null;
        // A temporary lane cannot impersonate the selected rechat responder, even with the same label.
        if ($identity!==null && $requestedRole!==null
            && $requestedRole!==(isset($identity['kind']) ? 'narrator' : 'npc')) return null;
        return $identity;
    }
    $speechRole = $speechRole ?? synth_protocol_current_speech_role($speaker);
    if (!in_array($speechRole,['npc','player','narrator'],true)) return null;
    if (($event['protocol_version'] ?? 1)===2) {
        $db=$explicitDb ?? \Synth\Bootstrap::db() ?? null;
        $context=$db ? synth_protocol_current_context($db,$event) : null;
        if (!$context) return null;
        if ($speechRole==='player') return $context['player'];
        if ($speechRole==='npc') {
            $actor=synth_protocol_response_actor_identity($db,$event,$context);
            return $actor!==null && strcasecmp(trim($actor['display_name'] ?? ''),trim($speaker))===0 ? $actor : null;
        }
    }
    if ($speechRole==='narrator') {
        return [
            'kind' => 'narrator',
            'id' => 'narrator',
            'display_name' => function_exists('synthGetNarratorRoleplayName')
                ? synthGetNarratorRoleplayName()
                : strval(\Synth\Bootstrap::config('NARRATOR_ROLEPLAY_NAME') ?? 'The Narrator'),
        ];
    }
    $db = \Synth\Bootstrap::db() ?? null;
    return $db && function_exists('synth_protocol_resolve_speaker_identity')
        ? synth_protocol_resolve_speaker_identity($db, $speaker)
        : null;
}

function synth_protocol_action_from_legacy_line(array $line): ?array
{
    $db = \Synth\Bootstrap::db() ?? null;
    if (!$db || !function_exists('synth_protocol_record_action_intent')) {
        return null;
    }
    $serverCode = trim(strval($line['command_name'] ?? $line['text'] ?? ''));
    if ($serverCode === '') {
        return null;
    }
    if (function_exists('getFunctionCodeName')) {
        $resolved = getFunctionCodeName($serverCode);
        if (is_string($resolved) && $resolved !== '') {
            $serverCode = $resolved;
        }
    }
    if (!synth_jev_action_code_allowed($serverCode)) return null;
    $pluginAction = \Synth\Managers\ActionsManager\PluginActions::find($db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $serverCode);
    if ($pluginAction !== null) return synth_protocol_plugin_action_from_legacy_line($db, $line, $serverCode, $pluginAction);
    $capability = function_exists('synthActionCapabilityForCode')
        ? synthActionCapabilityForCode($serverCode)
        : 'action.' . strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $serverCode));
    $capabilities = is_array(\Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES')
        : [];
    if (!in_array($capability, $capabilities, true)) {
        return null;
    }
    $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    if ($serverCode==='ReleaseWait' || ($serverCode==='WaitHere' && ($event['protocol_version'] ?? 1)===2)) {
        require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_wait_actions.php';
        if (!synth_wait_action_supported($event,$serverCode) || !synth_wait_action_legacy_empty($line)) return null;
    }
    $order = in_array($serverCode,['FollowPlayer','StopFollowing','TakeASeat','SetPace','EnterPowerArmor','ExitPowerArmor'],true);
    $pace = null;
    if ($order) {
        if (!\Synth\Managers\ActionsManager\CompanionOrders::supported($event,$serverCode)) return null;
        // Set Pace carries one closed pace word in its target slot and nothing else; the other orders carry nothing.
        if ($serverCode==='SetPace') {
            $pace = \Synth\Managers\ActionsManager\CompanionOrders::legacyPace($line);
            if ($pace === null) return null;
        } elseif (!synth_wait_action_legacy_empty($line)) return null;
    }
    // Follow names one other nearby actor (FollowActorOrder); a player target becomes Follow Player below.
    $followActor = $serverCode===\Synth\Managers\ActionsManager\FollowActorOrder::CODE && ($event['protocol_version'] ?? 1)===2;
    if ($followActor && !\Synth\Managers\ActionsManager\FollowActorOrder::supported($event)) return null;
    if ($capability==='action.attack' && ($event['protocol_version'] ?? 1)===2 && !synth_attack_supported($event)) return null;
    if ($capability==='action.read_quests' && !synth_protocol_player_journal_action_allowed()) return null;
    if (($event['protocol_version'] ?? 1)===2 && ($event['type'] ?? '')==='trigger'
        && ($event['payload']['kind'] ?? '')==='rechat' && !synth_rechat_action_code_allowed($serverCode)) return null;
    if ($capability==='action.consume' && ($event['protocol_version'] ?? 1)===2
        && !synth_protocol_supports_consumption($event)) return null;
    if ($capability==='action.give_item_to' && !synth_protocol_supports_transfer($event)) return null;
    if ($capability==='action.give_caps_to' && ($event['protocol_version'] ?? 1)===2
        && (!synth_protocol_supports_caps_transfer($event) || synth_protocol_owns_rechat($event))) return null;
    if ($capability==='action.take_caps_from_player' && ($event['protocol_version'] ?? 1)===2
        && (!synth_protocol_supports_player_caps($event) || synth_protocol_owns_rechat($event))) return null;
    if ($capability==='action.take_item_from_player' && !synth_player_item_request_allowed($event,$db)) return null;
    if ($capability==='action.barter') {
        if (!\Synth\Managers\ActionsManager\TradeOffer::requestAllowed($event)) return null;
    }
    if ($capability==='action.open_inventory' && ($event['protocol_version'] ?? 1)===2 && !synth_gift_menu_request_allowed($event,$db)) return null;
    // Use PipVision publishes with no target only on an owned flat player line while it is switched on (UsePipVision).
    if ($capability==='action.use_pipvision' && !\Synth\Managers\ActionsManager\UsePipVision::offered($event)) return null;
    // Take Held Item publishes with no target only while the captured scene holds exactly one item the player holds.
    if ($capability===\Synth\Managers\ActionsManager\TakeHeldItem::CAPABILITY
        && !\Synth\Managers\ActionsManager\TakeHeldItem::offered($db,$event)) return null;
    // Interact Recipe publishes only on a described wheel action while a recipe is switched on.
    if ($capability===\Synth\Managers\ActionsManager\InteractRecipe::CAPABILITY
        && !\Synth\Managers\ActionsManager\InteractRecipe::offered($db,$event)) return null;
    $actor = synth_protocol_response_speaker(strval($line['speaker'] ?? ''));
    // A group wait order (WAIT_GROUP_COMMANDS) names each planned member in turn; Wait validation re-checks the order.
    if (($serverCode==='WaitHere' || $serverCode==='ReleaseWait') && ($event['protocol_version'] ?? 1)===2)
        $actor = synth_wait_group_line_actor($event,$serverCode,strval($line['speaker'] ?? ''),$actor);
    // A group companion order (GROUP_ORDER_COMMANDS) names one planned member; it rides the addressed speaker's reply line.
    $speakerActor = $actor;
    $group = $order && array_key_exists('order_group_member', $line);
    if ($group) $actor = \Synth\Managers\ActionsManager\CompanionOrders::groupMember($event,$serverCode,$line['order_group_member']);
    // A player-confirmed action (managers/ActionsManager: the narrator's cheat actions) is carried out by the game for
    // the player once the player says Yes, so its actor is the captured player; nobody else may send one.
    $declared = \Synth\Managers\ActionsManager\ActionRegistry::find($serverCode);
    $playerConfirm = $declared !== null && $declared->needsPlayerConfirm();
    if ($playerConfirm) {
        $captured = is_array($actor) && ($actor['kind'] ?? '') === 'narrator' ? synth_protocol_current_context($db,$event) : null;
        $actor = is_array($captured['player'] ?? null) ? $captured['player'] : null;
    }
    if (!$actor || isset($actor['kind'])) {
        return null;
    }
    $targetName = trim(strval($line['target'] ?? $line['metadata']['target'] ?? ''));
    if ($serverCode === 'DirectorCommand') {
        // The director takes free text; its legacy target slot carries the instruction, never an actor.
        $instruction = trim(strval($line['instruction'] ?? $line['metadata']['instruction'] ?? ''));
        if ($instruction === '') $line['instruction'] = $targetName;
        $targetName = '';
    }
    $nativeTarget = ($event['protocol_version'] ?? 1)===2;
    $consumeItem = null;
    if ($nativeTarget && $capability === 'action.consume') {
        // Consume's legacy target is the item, never another actor. Reject conflicting model selectors.
        $consumeItem = trim(strval($line['item'] ?? $line['metadata']['item'] ?? ''));
        if ($consumeItem !== '' && $targetName !== '' && $consumeItem !== $targetName) return null;
        if ($consumeItem === '') $consumeItem = $targetName;
        if ($consumeItem === '' || strlen($consumeItem) > 255) return null;
        $targetName = '';
        // If the acting NPC has a complete inventory observation and carries nothing matching the named item,
        // refuse the impossible Consume action and record an item_missing receipt for the next prompt (#245).
        $captured = $captured ?? synth_protocol_current_context($db, $event);
        if (is_array($captured)) {
            $actorKey = \Synth\Managers\ActionsManager\TradeOffer::actorKey($actor);
            foreach ($captured['payload']['actor_states'] ?? [] as $actorState) {
                if (!is_array($actorState)
                    || \Synth\Managers\ActionsManager\TradeOffer::actorKey($actorState['actor'] ?? []) !== $actorKey) {
                    continue;
                }
                if (($actorState['inventory_observation'] ?? '') === 'complete') {
                    $missing = \Synth\Managers\ActionsManager\ConsumeAction::missingItem(
                        $consumeItem,
                        \Synth\Managers\ActionsManager\ConsumeAction::offeredForms($actorState)
                    );
                    if ($missing !== null) {
                        \Synth\Bootstrap::set('SYNTH_CONSUME_MISSING_ITEM', $missing);
                        $scope = is_string($event['session_id'] ?? null) && is_string($event['request_id'] ?? null)
                            && $event['session_id'] !== '' && $event['request_id'] !== ''
                            ? ['request_id' => $event['request_id'], 'session_id' => $event['session_id'], 'generation' => max(0, intval($event['generation'] ?? 0))]
                            : null;
                        if ($scope !== null) {
                            $now = max(0, intval(\Synth\Bootstrap::gameRequest()[2] ?? 0));
                            \Synth\Managers\ActionsManager\ActionReceipt::record(
                                $db,
                                \Synth\Managers\ActionsManager\ActionReceipt::refusal(
                                    $scope,
                                    trim(strval($actor['display_name'] ?? $line['speaker'] ?? '')),
                                    is_string($actor['form_id'] ?? null) ? $actor['form_id'] : null,
                                    \Synth\Managers\ActionsManager\ConsumeAction::CODE,
                                    \Synth\Managers\ActionsManager\ConsumeAction::RECEIPT_REASON_NOT_CARRIED,
                                    $now
                                )
                            );
                        }
                        if (class_exists('Logger')) {
                            Logger::info('[CONSUME] Action refused: named item is not carried by the NPC.');
                        }

                        return null;
                    }
                }
                break;
            }
        }
    }
    // These NPC actions take no target and no argument; the model's blank target placeholder is ignored. Pickup names
    // only its exact world item.
    $bare = in_array($capability, ['action.come_closer', 'action.surrender', 'action.return_home', 'action.sleep', 'action.make_follower', 'action.use_pipvision', 'action.take_held_item'], true);
    // Go_To_Place names one of the NPC's remembered places; the game gets that place's location, never a free name.
    $place = $capability === 'action.go_to_place'
        ? \Synth\Managers\NpcTaskManager\NpcTaskActions::wireArguments($db, $actor, $targetName) : null;
    if ($capability === 'action.go_to_place' && $place === null) return null;
    // Send_To_Settlement names one settlement the player owns in this turn's context; the game gets its location, never a
    // free name, and checks ownership and the settler rules again itself.
    if ($capability === \Synth\Managers\WorldManager\SettlementContext::ACTION_CAPABILITY) {
        if (!\Synth\Managers\WorldManager\SettlementContext::actionSupported($event)) return null;
        $captured = $captured ?? synth_protocol_current_context($db, $event);
        $place = \Synth\Managers\WorldManager\SettlementContext::wireArguments(
            is_array($captured['payload'] ?? null) ? $captured['payload'] : null, $targetName);
        if ($place === null) return null;
    }
    // Interact_Recipe names one switched-on recipe; the game gets that recipe's stored steps, never a free effect.
    $recipe = $capability === \Synth\Managers\ActionsManager\InteractRecipe::CAPABILITY
        ? \Synth\Managers\ActionsManager\InteractRecipe::wireArguments($db, $targetName) : null;
    if ($capability === \Synth\Managers\ActionsManager\InteractRecipe::CAPABILITY && $recipe === null) return null;
    // Go_Through names one attested nearby load door; the game gets its exact door label and optional door_ref.
    $goThrough = null;
    if ($capability === \Synth\Managers\ActionsManager\GoThroughAction::CAPABILITY) {
        if (!\Synth\Managers\ActionsManager\GoThroughAction::supported($event)) return null;
        $captured = $captured ?? synth_protocol_current_context($db, $event);
        $ownerRid = is_string($actor['form_id'] ?? null) ? $actor['form_id'] : '';
        $entrances = is_array($captured)
            ? \Synth\Managers\ActionsManager\GoThroughAction::candidates($captured, $ownerRid)
            : [];
        $goThrough = \Synth\Managers\ActionsManager\GoThroughAction::wireArguments(['target' => $targetName], $entrances);
        if ($goThrough === null) return null;
    }
    // Travel_To names a resolved destination location on flat v2; never emit an unresolved free name.
    $travelTo = null;
    if ($capability === 'action.travel_to') {
        if (($event['protocol_version'] ?? 1) !== 2 || ($event['runtime_variant'] ?? '') !== 'flat') return null;
        $captured = $captured ?? synth_protocol_current_context($db, $event);
        if (!\Synth\Managers\ActionsManager\TurnActionScope::travelToAllowed($event, is_array($captured) ? $captured : [])) return null;
        $travelName = trim(strval($line['location'] ?? $line['metadata']['location'] ?? $targetName));
        if ($travelName === '' || strlen($travelName) > 128) return null;
        $resolvedTravel = \Synth\Managers\NpcTaskManager\NpcTaskActions::wireArguments($db, $actor, $travelName);
        if ($resolvedTravel === null) {
            try {
                $playthrough = is_string($actor['playthrough_id'] ?? null) ? $actor['playthrough_id'] : '';
                if ($playthrough !== '') {
                    $manifest = \Synth\Managers\ReferenceResolver\ReferenceResolver::over($db)->currentManifest($playthrough);
                    if ($manifest !== null) {
                        $plugins = array_column($manifest->toList(), 'name');
                        $found = \Synth\Core\DbManager\Dao\LocationDao::current($db)->discoveredByName($playthrough, $travelName, $plugins);
                        if ($found !== null) {
                            $encoded = $manifest->encode($found['plugin'], dechex($found['baseid']));
                            if (is_string($encoded) && $encoded !== '') {
                                $resolvedTravel = [
                                    'location' => $travelName,
                                    'location_form_id' => '0x' . strtoupper($encoded),
                                    'location_origin_plugin' => $found['plugin'],
                                ];
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                $resolvedTravel = null;
            }
        }
        if ($resolvedTravel === null
            || preg_match('/\A0x[0-9A-Fa-f]{8}\z/', (string) ($resolvedTravel['location_form_id'] ?? '')) !== 1
            || strcasecmp((string) $resolvedTravel['location_form_id'], '0x00000000') === 0
            || preg_match('/\A[^\/\\\\]+\.(?:esm|esp|esl)\z/', (string) ($resolvedTravel['location_origin_plugin'] ?? '')) !== 1) {
            return null;
        }
        $travelTo = [
            'destination' => substr((string) $resolvedTravel['location'], 0, 128),
            'location_form_id' => (string) $resolvedTravel['location_form_id'],
            'location_origin_plugin' => (string) $resolvedTravel['location_origin_plugin'],
        ];
        if (($captured['payload']['world']['interior'] ?? null) === true) {
            $travelTo['anywhere'] = true;
        }
    }
    if ($bare || $place !== null || $recipe !== null || $pace !== null || $goThrough !== null || $travelTo !== null || $capability === 'action.pickup_item') $targetName = '';
    $target = $targetName === '' || $nativeTarget
        ? null : synth_protocol_resolve_speaker_identity($db, $targetName);
    // CheckInventory's legacy target slot is an item filter, not an actor to resolve.
    if ($targetName!=='' && $nativeTarget && $capability==='action.attack') {
        $captured=synth_protocol_current_context($db,$event);
        $target=$captured ? synth_attack_target_named($captured,$actor,$targetName) : null;
        if ($target===null) return null;
    } elseif ($targetName!=='' && $nativeTarget && $capability!=='action.check_inventory') {
        // An action target is not another response speaker; resolve only an unambiguous captured actor.
        require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_routes.php';
        $captured=synth_protocol_current_context($db,$event);
        $matches=[];
        foreach (array_merge([$captured['player'] ?? null,$captured['target'] ?? null],$captured['payload']['audience'] ?? []) as $candidate) {
            if (is_array($candidate) && strcasecmp(trim($candidate['display_name'] ?? ''),$targetName)===0) {
                $matches[synth_rechat_actor_key($candidate)]=$candidate;
            }
        }
        if (in_array(strtolower($targetName),['player','sole survivor','the sole survivor'],true) && is_array($captured['player'] ?? null)) {
            $matches[synth_rechat_actor_key($captured['player'])]=$captured['player'];
        }
        $target=count($matches)===1 ? reset($matches) : null;
        if ($target===null) return null;
    }
    if ($capability === 'action.inspect_actor' && $target === null) {
        return null;
    }
    $arguments = [];
    foreach (['item', 'location', 'message', 'instruction', 'speed'] as $key) {
        $value = trim(strval($line[$key] ?? $line['metadata'][$key] ?? ''));
        if ($value !== '') {
            $arguments[$key] = substr($value, 0, in_array($key, ['message', 'instruction'], true) ? 1024 : 255);
        }
    }
    $amount = $line['amount'] ?? $line['metadata']['amount'] ?? null;
    if ($consumeItem !== null && $amount !== null && trim(strval($amount)) !== '') return null;
    if (is_numeric($amount) && intval($amount) > 0) {
        $arguments['amount'] = min(1000000, intval($amount));
    }
    if ($targetName !== '') {
        $arguments['target_name'] = substr($targetName, 0, 255);
    }
    if ($bare) $arguments = [];
    if ($place !== null) $arguments = $place;
    if ($recipe !== null) $arguments = $recipe;
    if ($pace !== null) $arguments = ['pace' => $pace];
    if ($goThrough !== null) $arguments = $goThrough;
    if ($travelTo !== null) $arguments = $travelTo;
    if ($capability === 'action.pickup_item') {
        if (!isset($arguments['item'])) return null;
        $arguments = ['item' => $arguments['item']];
    }
    if ($consumeItem !== null) {
        // This native contract consumes exactly one item; do not silently discard amount or unrelated arguments.
        if (array_diff(array_keys($arguments), ['item']) !== []) return null;
        $arguments = ['item' => $consumeItem];
    }
    if ($nativeTarget && $capability==='action.open_inventory') {
        require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_wait_actions.php';
        if (!synth_wait_action_legacy_empty($line)) return null;
        $captured=synth_protocol_current_context($db,$event);
        if (!$captured) return null;
        $target=$captured['player'];$arguments=[];
        try {synth_gift_menu_validate($event,['name'=>'open_inventory','capability'=>$capability,'actor'=>$actor,'target'=>$target,'arguments'=>[]],$captured);}
        catch(DomainException $error){return null;}
    }
    if ($capability === 'action.give_item_to' || ($nativeTarget && in_array($capability,['action.give_caps_to','action.take_caps_from_player','action.take_item_from_player'],true))) {
        // Preserve the canonical target separately; never round, truncate or discard conflicting transfer arguments.
        $item = $line['item'] ?? $line['metadata']['item'] ?? null;
        $taking = in_array($capability,['action.take_caps_from_player','action.take_item_from_player'],true);
        $caps = $capability === 'action.take_caps_from_player' || $capability === 'action.give_caps_to';
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        foreach (['item','amount','target'] as $key)
            if (array_key_exists($key,$line) && array_key_exists($key,$metadata) && $line[$key]!==$metadata[$key]) return null;
        $hasAmount = array_key_exists('amount', $line) || array_key_exists('amount', $metadata);
        if (!$target || ($caps ? (!$hasAmount || array_key_exists('item',$line) || array_key_exists('item',$metadata))
            : (!is_string($item) || trim($item)==='' || strlen(trim($item))>255))
            || array_diff(array_keys($arguments), $caps ? ['amount','target_name'] : ['item','amount','target_name']) !== []) return null;
        // The legacy command buffer represents an omitted third argument as an empty string.
        $quantity = !$caps && (!$hasAmount || $amount === '') ? 1 : $amount;
        // Legacy command fields are text; accept only a canonical positive decimal integer before producing JSON integer data.
        if (is_string($quantity) && preg_match('/^[1-9][0-9]{0,6}$/D', $quantity) === 1) $quantity = intval($quantity);
        if (!is_int($quantity) || $quantity<1 || $quantity>1000000) return null;
        if (isset($metadata['command_args'])) {
            $ordered=$metadata['command_args'];
            if (!is_array($ordered) || !array_is_list($ordered) || count($ordered)<2 || count($ordered)>($caps?2:3)
                || ($ordered[0] ?? '')!==$targetName || ($ordered[1] ?? '')!==($caps?$amount:trim($item))
                || (!$caps && array_key_exists(2,$ordered) && $ordered[2]!==(!$hasAmount ? '' : $amount))) return null;
        }
        $arguments = $caps ? ['amount'=>$quantity] : ['item'=>trim($item),'amount'=>$quantity];
        if (!synth_protocol_valid_transfer_intent(['name'=>substr($capability,7),'capability'=>$capability,
            'actor'=>$actor,'target'=>$target,'arguments'=>$arguments])) return null;
        if ($capability==='action.take_item_from_player') {
            try { synth_player_item_validate($db,$event,['actor'=>$actor,'target'=>$target,'arguments'=>$arguments],$captured ?? []); }
            catch (DomainException $e) { return null; }
        }
        if ($caps && !synth_protocol_caps_inventory_allows($captured ?? [],$taking?$target:$actor,$quantity)) return null;
    }
    if ($nativeTarget && $capability==='action.attack') {
        if (!$target || array_diff(array_keys($arguments),['target_name'])!==[]) return null;
        $arguments=[];
    }
    if ($capability==='action.move_to') {
        // Move To walks to one named captured NPC: never the player (that is ComeCloser) and never the NPC itself.
        // A native target was resolved above from the captured scene, which also loaded the actor-key helper.
        if (!$nativeTarget || !is_array($target) || !is_array($captured['player'] ?? null)) return null;
        $key=synth_rechat_actor_key($target);
        if ($key===null || $key===synth_rechat_actor_key($captured['player']) || $key===synth_rechat_actor_key($actor)
            || strcasecmp(strval($target['form_id']),'0x00000014')===0) return null;
        $arguments=[];
    }
    if ($followActor) {
        // Follow resolves its target exactly like Move To: one captured actor, never the NPC itself, and no other argument.
        // The player is Follow Player, the companion order, with its own receipt.
        if (!$nativeTarget || !is_array($target) || !is_array($captured['player'] ?? null)
            || array_diff(array_keys($arguments),['target_name'])!==[]) return null;
        $key=synth_rechat_actor_key($target);
        if ($key===null || $key===synth_rechat_actor_key($actor)) return null;
        if ($key===synth_rechat_actor_key($captured['player']) || strcasecmp(strval($target['form_id']),'0x00000014')===0) {
            if (!in_array('action.follow_player',$capabilities,true)
                || !\Synth\Managers\ActionsManager\CompanionOrders::supported($event,'FollowPlayer')) return null;
            $serverCode='FollowPlayer';$capability='action.follow_player';$order=true;$followActor=false;$target=null;
            $declared=\Synth\Managers\ActionsManager\ActionRegistry::find($serverCode);
        }
        $arguments=[];
    }
    if ($capability === 'action.unequip_item') {
        $arguments = \Synth\Managers\ActionsManager\WornGear::resolve($db, $event, $actor, $arguments,
            trim(strval($line['item'] ?? $line['metadata']['item'] ?? '')));
        if ($arguments === null) return null;
    }
    if ($capability==='action.barter') {
        // The sale is an offer only: the captured player is its buyer and the client asks before anything moves.
        $captured=$captured ?? synth_protocol_current_context($db,$event);
        if (!is_array($captured) || !is_array($captured['player'] ?? null)) return null;
        $target=$captured['player'];
        $arguments=\Synth\Managers\ActionsManager\TradeOffer::arguments($captured,$actor,$target,$line);
        if ($arguments===null) return null;
    }
    $context = synth_protocol_response_context();
    $ordinal = intval(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_SEQUENCE') ?? 0) + 1;
    $seed = $context['session_id'] . '|' . $context['generation'] . '|' . $context['request_id']
        . '|' . $context['turn_id'] . '|' . $serverCode . '|' . $ordinal;
    $action = [
        'schema' => 'synth.action.v1',
        'action_id' => 'action:' . substr(hash('sha256', $seed), 0, 32),
        'idempotency_key' => 'idem:' . substr(hash('sha256', $seed . '|v1'), 0, 32),
        'name' => substr($capability, 7),
        'capability' => $capability,
        'actor' => $actor,
        'arguments' => (object)$arguments,
        'deadline_ms' => $nativeTarget && $capability==='action.open_inventory' ? 120000 : ($nativeTarget && $capability==='action.attack' ? 5000 : (in_array($capability, ['action.barter', 'action.take_caps_from_player'], true) ? \Synth\Managers\ActionsManager\TradeOffer::DEADLINE_MS : 30000)),
        'server_code' => $serverCode,
    ];
    if ($target !== null) {
        if (\Synth\Managers\ContextManager\Spectator::npcTurn() && strcasecmp($target['form_id'] ?? '', '0x00000014') === 0) return null;
        $action['target'] = $target;
    }
    if ($serverCode==='ReleaseWait' || ($serverCode==='WaitHere' && ($event['protocol_version'] ?? 1)===2)) {
        if (($event['runtime_variant'] ?? '') === 'vr') {
            $replyLine = \Synth\Managers\ActionsManager\CompanionOrders::claimReplyLine($context['request_id'],$actor);
            if ($replyLine === null) return null;
            $action['reply_line_id'] = $replyLine;
        }
        try { synth_wait_action_validate($db,$event,$action); }
        catch (DomainException) { return null; }
    }
    if ($capability==='action.barter') {
        // Bound to the NPC's own first reply line in this response, and at most one offer per response.
        $replyLine = \Synth\Managers\ActionsManager\TradeOffer::claimReplyLine($context['request_id'],$actor);
        if ($replyLine === null) return null;
        $action['reply_line_id'] = $replyLine;
    }
    if ($order) {
        // Bound to the NPC's own first reply line in this response (a group member: the addressed speaker's); the game
        // applies it, never the server.
        $replyLine = \Synth\Managers\ActionsManager\CompanionOrders::claimReplyLine($context['request_id'],$actor,$group ? $speakerActor : null);
        if ($replyLine === null) return null;
        $action['reply_line_id'] = $replyLine;
        if ($group) $action['group'] = true;
        try { \Synth\Managers\ActionsManager\CompanionOrders::validate($db,$event,$action); }
        catch (DomainException) { return null; }
    }
    if ($followActor) {
        // Bound to the NPC's own first reply line; it shares the one-order-per-request claim with the other orders.
        $replyLine = \Synth\Managers\ActionsManager\CompanionOrders::claimReplyLine($context['request_id'],$actor);
        if ($replyLine === null) return null;
        $action['reply_line_id'] = $replyLine;
        try { \Synth\Managers\ActionsManager\FollowActorOrder::validate($db,$event,$action); }
        catch (DomainException) { return null; }
    }
    if ($goThrough !== null || $travelTo !== null) {
        // Bound to the NPC's own first reply line; shares the one-order-per-request claim with companion orders.
        $replyLine = \Synth\Managers\ActionsManager\CompanionOrders::claimReplyLine($context['request_id'], $actor);
        if ($replyLine === null) return null;
        $action['reply_line_id'] = $replyLine;
    }
    if ($nativeTarget && $capability==='action.attack') {
        try { synth_attack_validate($db,$event,$action); } catch (DomainException) { return null; }
    }
    if ($declared !== null) {
        // Eligibility: a game-time cooldown, or a confirmation the game cannot ask for, sends nothing.
        $admission = \Synth\Managers\ActionsManager\ActionResolver::admit($serverCode,
            $playerConfirm ? (function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator')
                : strval($actor['display_name'] ?? ''),
            $playerConfirm ? null : (isset($actor['form_id']) ? strval($actor['form_id']) : null), $db);
        if (!$admission['admitted']) return null;
    }
    if ($playerConfirm) {
        foreach (['item_baseid' => 'item_form_id', 'location_refid' => 'location_form_id'] as $legacyKey => $wireKey) {
            $formId = trim(strval($line[$legacyKey] ?? $line['metadata'][$legacyKey] ?? ''));
            if (preg_match('/^0x[0-9A-Fa-f]{8}$/D', $formId) === 1) $arguments[$wireKey] = $formId;
        }
        $action['arguments'] = (object)$arguments;
        $action['confirmation'] = \Synth\Managers\ActionsManager\ActionResolver::confirmation($declared, $arguments, $targetName);
        $action['deadline_ms'] = \Synth\Managers\ActionsManager\ActionResolver::CONFIRM_DEADLINE_MS;
    }
    synth_protocol_record_action_intent($db, $action);
    if (synth_jev_action_policy() !== null) \Synth\Bootstrap::setAt('SYNTH_JEV_ACTION_POLICY', 'emitted', true);
    unset($action['server_code']);
    return $action;
}

// An action another mod registered (ActionsManager\PluginActions). The speaking NPC is its actor; the game hands the
// action to the registering mod, so only the action id and the declared argument cross the wire.
function synth_protocol_plugin_action_from_legacy_line($db, array $line, string $serverCode, array $declaration): ?array
{
    $capabilities = is_array(\Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') : [];
    if (!in_array(\Synth\Managers\ActionsManager\PluginActions::CAPABILITY, $capabilities, true)) return null;
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['type'] ?? '') === 'trigger' && ($event['payload']['kind'] ?? '') === 'rechat'
        && !synth_rechat_action_code_allowed($serverCode)) return null;
    $actor = synth_protocol_response_speaker(strval($line['speaker'] ?? ''));
    if (!$actor || isset($actor['kind'])) return null;
    $arguments = \Synth\Managers\ActionsManager\PluginActions::arguments($declaration,
        strval($line['target'] ?? $line['metadata']['target'] ?? ''));
    if ($arguments === null) return null;
    $context = synth_protocol_response_context();
    $ordinal = intval(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_SEQUENCE') ?? 0) + 1;
    $seed = $context['session_id'] . '|' . $context['generation'] . '|' . $context['request_id']
        . '|' . $context['turn_id'] . '|' . $serverCode . '|' . $ordinal;
    $action = [
        'schema' => 'synth.action.v1',
        'action_id' => 'action:' . substr(hash('sha256', $seed), 0, 32),
        'idempotency_key' => 'idem:' . substr(hash('sha256', $seed . '|v1'), 0, 32),
        'name' => \Synth\Managers\ActionsManager\PluginActions::WIRE_NAME,
        'capability' => \Synth\Managers\ActionsManager\PluginActions::CAPABILITY,
        'actor' => $actor,
        'arguments' => (object) $arguments,
        'deadline_ms' => \Synth\Managers\ActionsManager\PluginActions::DEADLINE_MS,
        'server_code' => $serverCode,
    ];
    synth_protocol_record_action_intent($db, $action);
    if (synth_jev_action_policy() !== null) \Synth\Bootstrap::setAt('SYNTH_JEV_ACTION_POLICY', 'emitted', true);
    unset($action['server_code']);
    return $action;
}

// The catalog sync verdict for an init that was granted the location catalog, judged against that init's own plugin list.
// Null (and the init acknowledged without it) when no database is bound or the catalog state table is not installed; the
// read never fails inside the admission transaction, because the table is checked first.
function synth_location_sync_verdict(array $event): ?array
{
    if (!\Synth\Bootstrap::has('db') || !is_object(\Synth\Bootstrap::db())) return null;
    $db = \Synth\Bootstrap::db();
    try {
        if (!\Synth\Core\DbManager\Dao\LocationCatalogStateDao::current($db)->installed()) return null;
        $names = [];
        foreach (is_array($event['payload']['plugins'] ?? null) ? $event['payload']['plugins'] : [] as $plugin) {
            if (is_array($plugin) && is_string($plugin['plugin_name'] ?? null)) $names[] = $plugin['plugin_name'];
        }
        return (new \Synth\Managers\LocationManager\LocationStore($db))->syncStatus($names);
    } catch (\Throwable) {
        return null;
    }
}

// Separate encoding allows admission to persist its acknowledgment atomically with durable work.
function synth_protocol_encode_ack(string $status, array $detail = [], ?array $wire = null): string
{
    // Explicit opt-in support, bound to the admitted init; older clients keep their original acknowledgement.
    $event = $wire ?? \Synth\Bootstrap::requestEvent()['json'] ?? [];
    // Inventory and quest negotiation specialize the success code below.
    $playerMood = $status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && \Synth\Managers\ContextManager\PlayerMood::supported($event);
    $pairedMenuRoutes = $status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? null) === 'flat'
        && in_array('menu.profile_scene.v1', $event['capabilities'] ?? [], true);
    $combatTargets = $status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && ($event['protocol_version'] ?? 1) === 2
        && in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
        && in_array('context.combat_targets', $event['capabilities'] ?? [], true);
    $rechatScene = $status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && ($event['protocol_version'] ?? 1) === 2
        && in_array($event['runtime_variant'] ?? '', ['flat','vr'], true)
        && count(array_diff(['dialogue.turn_ownership','dialogue.rechat.ownership','dialogue.rechat.scene'],
            $event['capabilities'] ?? [])) === 0;
    $ambientNpc=$rechatScene && count(array_diff(['dialogue.ambient_npc','dialogue.listener_identity'],
        $event['capabilities'] ?? []))===0;
    // Native typed turns and speech receipts are granted only to the init that asked for both contracts.
    $nativeTurn=$status==='init_accepted' && ($event['type'] ?? '')==='init' && ($event['protocol_version'] ?? 1)===2
        && in_array($event['runtime_variant'] ?? '',['flat','vr'],true)
        && count(array_diff(['dialogue.turn_ownership','dialogue.native_turn'],$event['capabilities'] ?? []))===0;
    // Ordinary NPC delivery receipts are a separate grant; /talk receipts never imply them and they never select /talk.
    $deliveryReceipts=$status==='init_accepted' && ($event['type'] ?? '')==='init' && ($event['protocol_version'] ?? 1)===2
        && in_array($event['runtime_variant'] ?? '',['flat','vr'],true)
        && count(array_diff(['dialogue.turn_ownership','dialogue.delivery_receipts'],$event['capabilities'] ?? []))===0;
    $actorStats=$status==='init_accepted' && ($event['type'] ?? '')==='init'
        && in_array($event['runtime_variant'] ?? '',['flat','vr'],true)
        && in_array('context.actor_stats',$event['capabilities'] ?? [],true) && ($event['protocol_version'] ?? 1)===2;
    $actorCondition=$status==='init_accepted' && ($event['type'] ?? '')==='init'
        && in_array($event['runtime_variant'] ?? '',['flat','vr'],true)
        && in_array('context.actor_condition',$event['capabilities'] ?? [],true) && ($event['protocol_version'] ?? 1)===2;
    $privateNarrator=false;
    if ($status==='init_accepted' && ($event['type'] ?? '')==='init') {
        require_once dirname(__DIR__, 3).'/lib'.'/synth_private_narrator.php';
        $privateNarrator=synth_private_narrator_supported($event) && \Synth\Bootstrap::has('db')
            && synth_private_narrator_schema_ready(\Synth\Bootstrap::db());
    }
    // Participant-bound postcombat remarks are granted only to a flat init, or a VR init with its player event token, that
    // asked for every prerequisite.
    $companionComments=$status==='init_accepted' && ($event['type'] ?? '')==='init' && ($event['protocol_version'] ?? 1)===2
        && (($event['runtime_variant'] ?? '')==='flat' || \Synth\Managers\ContextManager\VrPlayerEvents::offered($event))
        && count(array_diff(['context.player_events','dialogue.player_reactions','dialogue.companion_combat_comments'],
            $event['capabilities'] ?? []))===0;
    $socialTasks=$status==='init_accepted' && ($event['type'] ?? '')==='init'
        && synth_social_supported($event) && in_array('context.location_identity',$event['capabilities'] ?? [],true);
    $locationAncestry=$status==='init_accepted' && ($event['type'] ?? '')==='init' && synth_location_ancestry_supported($event);
    $locationCatalog=$status==='init_accepted' && ($event['type'] ?? '')==='init' && \Synth\Managers\LocationManager\LocationCatalog::isAcknowledged($event);
    // Runtime (0xFF) actor registration and typed references: only an init that asked with turn ownership is granted it.
    $runtimeActors=$status==='init_accepted' && \Synth\Managers\NpcRegistration\RuntimeActorWire::isAcknowledged($event);
    // First-observed vanilla dialogue is flat-only; VR and older clients never receive the acknowledgement.
    $observedDialogue=$status==='init_accepted' && ($event['type'] ?? '')==='init' && ($event['protocol_version'] ?? 1)===2
        && ($event['runtime_variant'] ?? '')==='flat' && in_array('context.observed_dialogue',$event['capabilities'] ?? [],true);
    // VR can offer only magazine titles through its additional observation capability.
    require_once dirname(__DIR__, 3).'/lib'.'/../managers/ReadingManager/ReadingEvent.php';
    $readingEvents=$status==='init_accepted' && \Synth\Managers\ReadingManager\ReadingEvent::isOffered($event);
    // VR negotiates rest outcomes separately from furniture and activator events.
    require_once dirname(__DIR__, 3).'/managers/ContextManager/WorldEvent.php';
    $worldEvents=$status==='init_accepted' && \Synth\Managers\ContextManager\WorldEvent::isOffered($event);
    // Small deeds (lock picked, terminal hacked, items crafted, location cleared): only for a client that listed them, since
    // older clients refuse the unknown status key.
    $detailEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isDetailOffered($event);
    $vrDetailEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isVrDetailOffered($event);
    // Settlement work and gathering (settlement_built, items_harvested): only for a client that listed detail.v2.
    $detailEventsV2=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isDetailV2Offered($event);
    // The player getting addicted (player_addicted): only for a client that listed detail.v3.
    $detailEventsV3=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isDetailV3Offered($event);
    // Activator use (object_activated): only for a client that listed activation.v1.
    $activationEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isActivationOffered($event);
    // A perk the player took (player_perk_gained): only for a client that listed perk.v1.
    $perkEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isPerkOffered($event);
    // A survival illness (player_illness): only for a client that listed illness.v1.
    $illnessEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isIllnessOffered($event);
    // A perk magazine the player read (player_magazine_read): only for a client that listed magazine.v1.
    $magazineEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isMagazineOffered($event);
    // A speech challenge result (player_speech_challenge): only for a client that listed speech.v1.
    $speechEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isSpeechOffered($event);
    // A place the player discovered (location_discovered): only for a client that listed discovery.v1.
    $discoveryEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isDiscoveryOffered($event);
    // A radstorm starting or ending, and world.radstorm: only for a flat client that listed radstorm.v1.
    $radstormEvents=$worldEvents && \Synth\Managers\ContextManager\WorldEvent::isRadstormOffered($event);
    // Record Pickups Worth At Least: only for a client that listed context.pickup_minimum.v1.
    $pickupMinimum=$worldEvents ? \Synth\Managers\ContextManager\WorldEvent::pickupMinimumFor($event) : null;
    // Actions other mods registered with the client (PluginActions): any v2 lane that listed the capability.
    $pluginActions=$status==='init_accepted' && \Synth\Managers\ActionsManager\PluginActions::isOffered($event);
    // Combat orders decided first may start while the reply streams: only for a client that listed action.before_reply.v1.
    require_once dirname(__DIR__, 3).'/managers/ActionsManager/CombatDecideFirst.php';
    $actionBeforeReply=$status==='init_accepted' && ($event['type'] ?? '') === 'init'
        && \Synth\Managers\ActionsManager\CombatDecideFirst::isBeforeReplyOffered($event);
    // Server-picked event comment speakers and world reactions are flat-only.
    $eventComments=$status==='init_accepted' && \Synth\Managers\ContextManager\EventCommentSpeaker::isOffered($event);
    // Party join/leave remarks: only for a client that lists dialogue.party_reactions (older clients reject the unknown
    // status key), with server-picked speakers and player reactions, and only while the party chance is above 0.
    $partyReactions=$eventComments && count(array_diff(['context.player_events','dialogue.player_reactions','dialogue.party_reactions'],$event['capabilities'] ?? []))===0
        && \Synth\Managers\ContextManager\EventCommentChance::partyOffered();
    // Overheard remarks need observed dialogue topics and event comments, and are granted only while their chance is above 0.
    $overheardReactions=$eventComments && $observedDialogue && in_array('context.dialogue_topic',$event['capabilities'],true)
        && in_array('dialogue.overheard_reactions',$event['capabilities'],true)
        && \Synth\Managers\ContextManager\EventCommentChance::overheardPercent()>0;
    // Readable notes: only an exact audited flat init with its plugin manifest, on a migrated schema.
    $readableNotes=$status==='init_accepted' && \Synth\Bootstrap::has('db')
        && \Synth\Managers\ReadingManager\ReadableNotes::isOffered(\Synth\Bootstrap::db(),$event);
    // In-game Hypnosis: a flat init that listed it, only while NPC_HYPNOSIS_ENABLED is on.
    // Object NPCs: a flat init that listed npc.object.v1, on a schema with the object NPC binding.
    $objectNpcs=$status==='init_accepted'
        && \Synth\Managers\NpcRegistration\ObjectNpcWire::isOffered(\Synth\Bootstrap::has('db') ? \Synth\Bootstrap::db() : null,$event);
    $npcHypnosis=$status==='init_accepted'
        && \Synth\Managers\CharacterManager\NpcHypnosisWire::isOffered(\Synth\Bootstrap::has('db') ? \Synth\Bootstrap::db() : null,$event);
    // Gesture idles (speech.gesture.v1): a flat init that listed it, only while DIALOGUE_GESTURES is on.
    $speechGesture=$status==='init_accepted' && \Synth\Managers\DialogueManager\GestureCatalog::isOffered($event);
    // Voice name addressing (speech.name_targeting.v1): a flat init that listed it, only while SPEECH_NAME_TARGETING is on.
    $textOrigin=$status==='init_accepted' && \Synth\Managers\ListenerManager\TurnAdmission::textOriginOffered($event);
    $nameTargeting=$status==='init_accepted' && \Synth\Managers\ListenerManager\TurnAdmission::nameTargetingOffered($event);
    // A dead NPC seen alive again (context.actor_events.resurrected.v1): a v2 init that listed it beside context.actor_events.
    $actorResurrections=$status==='init_accepted' && ($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
        && \Synth\Managers\ContextManager\ActorObservations::supported($event)
        && in_array('context.actor_events', $event['capabilities'] ?? [], true)
        && in_array('context.actor_events.resurrected.v1', $event['capabilities'] ?? [], true);
    if ($status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat') {
        $quests = in_array('context.quest_events', $event['capabilities'] ?? [], true);
        $tracking = in_array('context.quest_tracking', $event['capabilities'] ?? [], true);
        if (synth_protocol_supports_gift_menu($event))
            $status='init_gift_menu_inventory_accepted';
        elseif (synth_protocol_supports_player_items($event))
            $status = 'init_player_item_inventory_accepted';
        elseif (synth_protocol_supports_player_caps($event))
            $status = 'init_player_caps_inventory_accepted';
        elseif (synth_protocol_supports_caps_transfer($event))
            $status = 'init_caps_inventory_accepted';
        elseif (synth_protocol_supports_transfer($event))
            $status = 'init_transfer_inventory_accepted';
        elseif (synth_protocol_supports_consumption($event))
            $status = 'init_consume_inventory_accepted';
        elseif (in_array('action.inventory_observation', $event['capabilities'] ?? [], true)
            && in_array('dialogue.turn_ownership', $event['capabilities'] ?? [], true))
            $status = 'init_action_inventory_accepted';
        elseif (in_array('context.inventory_512', $event['capabilities'] ?? [], true))
            $status = 'init_inventory_512_accepted';
        elseif (in_array('context.actor_events', $event['capabilities'] ?? [], true))
            $status = 'init_actor_events_accepted';
        elseif (in_array('context.player_events', $event['capabilities'] ?? [], true)
            && in_array('dialogue.player_reactions', $event['capabilities'] ?? [], true))
            $status = 'init_player_reactions_accepted';
        elseif (in_array('context.player_events', $event['capabilities'] ?? [], true))
            $status = 'init_player_events_accepted';
        elseif ($tracking && in_array('dialogue.quest_reactions', $event['capabilities'] ?? [], true))
            $status = 'init_quest_reactions_accepted';
        elseif ($quests && $tracking) $status = 'init_quest_events_tracking_accepted';
        elseif ($quests) $status = 'init_quest_events_accepted';
        elseif ($tracking) $status = 'init_quest_tracking_accepted';
    }
    $body = synth_protocol_encode_response_line('response_start', synth_protocol_start_payload($wire), 'start', $wire);
    $statusPayload = ['code' => $status];
    if ($status === 'init_accepted' && \Synth\Managers\ActionsManager\ActionEligibility::vrEquipmentAvailable($event)) {
        $statusPayload['code'] = \Synth\Managers\ActionsManager\ActionEligibility::vrExchangeAvailable($event)
            ? 'init_vr_exchange_inventory_accepted' : 'init_action_inventory_accepted';
    }
    if (($event['type'] ?? '') === 'init' && str_starts_with($status, 'init_') && str_ends_with($statusPayload['code'], '_inventory_accepted')
        && \Synth\Managers\ActionsManager\WornGear::supported($event)) $statusPayload['worn_gear'] = true;
    if ($status === 'init_accepted' && ($event['type'] ?? '') === 'init'
        && ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
        && ($event['runtime_version'] ?? '') === '1.2.72'
        && in_array('dialogue.vr_suggestions.v1', $event['capabilities'] ?? [], true)
        && in_array('control.menu', $event['capabilities'], true)) {
        $statusPayload['chat_suggestions'] = true;
    }
    if ($pairedMenuRoutes) {
        $statusPayload['paired_menu_routes'] = true;
        if (in_array('dialogue.suggestions.v1', $event['capabilities'], true)) {
            $statusPayload['chat_suggestions'] = true;
        }
        if (in_array('menu.known_profiles.v2', $event['capabilities'], true)) $statusPayload['menu_known_profiles'] = true;
        if (in_array('menu.known_profiles.v2', $event['capabilities'], true)
            && in_array('menu.known_cards.v3', $event['capabilities'], true)) $statusPayload['menu_known_cards'] = true;
        if (in_array('menu.portrait.v1', $event['capabilities'], true)) $statusPayload['menu_portraits'] = true;
    }
    if ($rechatScene && ($event['runtime_variant'] ?? '') === 'flat'
        && in_array('dialogue.manual_group.v1', $event['capabilities'], true)) $statusPayload['manual_group'] = true;
    if ($rechatScene) $statusPayload['rechat_scene'] = true;
    if ($ambientNpc) $statusPayload['ambient_npc'] = true;
    if ($socialTasks) $statusPayload['social_tasks'] = true;
    if ($locationAncestry) $statusPayload['location_ancestry'] = true;
    if ($locationCatalog) $statusPayload['location_catalog'] = true;
    if ($runtimeActors) $statusPayload['runtime_actors'] = true;
    // With the catalog granted, the init also says whether the game should export now; the client never polls for it.
    if ($locationCatalog) {
        $locationSync = synth_location_sync_verdict($event);
        if ($locationSync !== null) $statusPayload['location_sync'] = $locationSync;
    }
    // The wake-up channel is acknowledged only to a v2 init that asked for it and only while it is running, so a
    // client never tries to connect to a channel that is not there.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array('notify.wake', $event['capabilities'] ?? [], true)) {
        $notifyPort = \Synth\Managers\Notification\NotifyPublisher::acknowledgedPort();
        if ($notifyPort !== null) $statusPayload['notify_wake'] = ['port' => $notifyPort];
        // Game RPC rides the same connection, so it needs the channel and its own opt-in; the token binds that connection to this session.
        if ($notifyPort !== null && in_array('rpc.game', $event['capabilities'] ?? [], true) && is_string($event['session_id'] ?? null)) {
            $rpcToken = \Synth\Managers\GameRpc\RpcLoopback::mintSessionToken($event['session_id']);
            if ($rpcToken !== null) $statusPayload['rpc_game'] = ['token' => $rpcToken];
            // `/place` reads the position over game RPC, so it is granted with the token (LocationManager\LocationPlaceWire),
            // and so are the Custom Location card's look, create, update and remove (place_editor).
            if ($rpcToken !== null) $statusPayload['place_names'] = $statusPayload['place_editor'] = true;
        }
    }
    // The 256-entry capability list: advertised only to a v2 init that listed protocol.capabilities_max.v1, because older
    // clients refuse an unknown status key. The client then sends up to 256 capabilities from its next init.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array('protocol.capabilities_max.v1', $event['capabilities'] ?? [], true)) $statusPayload['capabilities_max'] = 256;
    // Persistent manual NPC deactivation (agents.deactivate.v1): flat and VR v2 clients that listed it.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array('agents.deactivate.v1', $event['capabilities'] ?? [], true)) $statusPayload['agents_deactivate'] = true;
    // Queued replies (ResponseOutbox): only to a v2 init that asked, while the server's queue is on.
    if (($event['type'] ?? '') === 'init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\MessageHandler\ResponseOutbox::negotiated($event)) $statusPayload['message_outbox'] = true;
    if ($observedDialogue) {
        $statusPayload['observed_dialogue'] = true;
        if (in_array('context.dialogue_topic',$event['capabilities'],true)) $statusPayload['dialogue_topic'] = true;
    }
    if ($readingEvents) $statusPayload['reading_events'] = true;
    // VR book and magazine text (context.vr_reading_text.v1), only with the reading grant.
    if ($readingEvents && \Synth\Managers\ReadingManager\ReadingEvent::isVrTextOffered($event)) $statusPayload['vr_reading_text'] = true;
    if ($worldEvents) $statusPayload['world_events'] = true;
    if ($detailEvents) $statusPayload['detail_events'] = true;
    if ($vrDetailEvents) $statusPayload['vr_detail_events'] = true;
    if ($detailEventsV2) $statusPayload['detail_events_v2'] = true;
    if ($detailEventsV3) $statusPayload['detail_events_v3'] = true;
    if (($event['type'] ?? '') === 'init' && in_array($status, ['init_accepted','init_action_inventory_accepted'], true)
        && \Synth\Managers\QuestManager\VrQuestStage::offered($event)) {
        $statusPayload['vr_quest_stage'] = true;
        if (in_array('context.vr_journal.v1', $event['capabilities'], true)) {
            $statusPayload['vr_journal'] = true;
            if (in_array('context.vr_journal.v2', $event['capabilities'], true)) {
                $statusPayload['vr_journal_v2'] = true;
                if (in_array('dialogue.quest_reactions', $event['capabilities'], true)) {
                    $statusPayload['vr_quest_reactions'] = true;
                }
            }
        }
    }
    if ($activationEvents) $statusPayload['activation_events'] = true;
    if ($perkEvents) $statusPayload['perk_events'] = true;
    // The player's live faction standing (context.player_standing.v1): any accepted flat or VR init that listed it.
    if (($event['type'] ?? '')==='init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\ContextManager\PlayerStanding::isOffered($event)) $statusPayload['player_standing'] = true;
    // Live merchant vendor-chest stock & caps (context.merchant_stock.v1): any accepted flat or VR init that listed it.
    if (($event['type'] ?? '')==='init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\ContextManager\MerchantStock::isOffered($event)) $statusPayload['merchant_stock'] = true;
    // Detailed player Power Armor telemetry (context.power_armor_detail.v1): any accepted flat or VR init that listed it.
    if (($event['type'] ?? '')==='init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\ContextManager\PowerArmorDetail::isOffered($event)) $statusPayload['power_armor_detail'] = true;
    // Real Fallout 4 career Pip-Boy misc stats (context.player_stats.v1): any accepted init that listed it.
    if (($event['type'] ?? '')==='init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\ContextManager\PlayerCareerStats::isOffered($event)) $statusPayload['player_stats'] = true;
    if ($illnessEvents) $statusPayload['illness_events'] = true;
    if ($magazineEvents) $statusPayload['magazine_events'] = true;
    if ($speechEvents) $statusPayload['speech_events'] = true;
    if ($discoveryEvents) $statusPayload['discovery_events'] = true;
    if ($radstormEvents) $statusPayload['radstorm_events'] = true;
    if ($pickupMinimum !== null) $statusPayload['pickup_min_caps'] = $pickupMinimum;
    if ($pluginActions) $statusPayload['plugin_actions'] = true;
    if ($actionBeforeReply) $statusPayload['action_before_reply'] = true;
    if ($eventComments) $statusPayload['event_comments'] = true;
    if ($partyReactions) $statusPayload['party_reactions'] = true;
    if ($overheardReactions) $statusPayload['overheard_reactions'] = true;
    if ($readableNotes) $statusPayload['readable_notes'] = true;
    if ($npcHypnosis) $statusPayload['npc_hypnosis'] = true;
    if ($objectNpcs) $statusPayload['object_npcs'] = true;
    if ($speechGesture) $statusPayload['speech_gesture'] = true;
    if ($textOrigin) $statusPayload['text_origin'] = true;
    if ($nameTargeting) $statusPayload['name_targeting'] = true;
    if ($actorResurrections) $statusPayload['actor_resurrections'] = true;
    if ($actorResurrections && $event['runtime_variant'] === 'vr'
        && in_array('context.actor_events.observed_death.v1', $event['capabilities'], true)) {
        $statusPayload['observed_deaths'] = true;
    }
    // VR player events (context.vr_player_events.v1): level, combat end and party changes, and the reactions on them.
    if ($status === 'init_accepted' && \Synth\Managers\ContextManager\VrPlayerEvents::offered($event)) {
        $statusPayload['vr_player_events'] = true;
    }
    // Nearby equipment (context.nearby_equipment.v1): a flat v2 init that listed it, only while its prompt subsection is on.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array('context.nearby_equipment.v1', $event['capabilities'] ?? [], true)
        && function_exists('synthPromptContextOptionEnabled')
        && synthPromptContextOptionEnabled('enabled_appearance_subsections', 'nearby_equipment')) $statusPayload['nearby_equipment'] = true;
    // Fitted mod effects (context.item_effects.v1): a flat v2 init that listed it may add mod_form_ids to equipped gear.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array('context.item_effects.v1', $event['capabilities'] ?? [], true)) $statusPayload['item_effects'] = true;
    // The player's settlements (context.settlements.v1): a flat or VR v2 init that listed it may add them to later contexts.
    if (($event['type'] ?? '') === 'init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\WorldManager\SettlementContext::supported($event)) $statusPayload['settlements'] = true;
    if (\Synth\Managers\VisualContext\CaptureProcessor::supportsIsolatedRender($event, $status)) {
        $statusPayload['isolated_render'] = true;
    }
    // Background place looks (vision.place_background.v1): a flat v2 init that listed it, only while VISION_BACKGROUND_PLACES is on.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array(\Synth\Managers\VisualContext\VisionLooks::PLACE_CAPABILITY, $event['capabilities'] ?? [], true)
        && \Synth\Managers\VisualContext\VisionLooks::backgroundPlacesEnabled()) {
        $statusPayload['place_vision'] = true;
        // The places that already have a look, so the game captures only new ones; none when the read failed.
        $knownPlaces = \Synth\Managers\VisualContext\VisionLooks::knownPlaceKeys();
        if ($knownPlaces !== null) $statusPayload['place_vision_known'] = $knownPlaces;
    }
    // Background NPC looks (vision.npc_background.v1): the same rule, while VISION_BACKGROUND_NPCS is on.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array(\Synth\Managers\VisualContext\VisionLooks::NPC_CAPABILITY, $event['capabilities'] ?? [], true)
        && \Synth\Managers\VisualContext\VisionLooks::backgroundNpcsEnabled()) {
        $statusPayload['npc_vision'] = true;
        // The NPCs that already have a look, each keyed with its playthrough; none when the read failed.
        $knownNpcs = \Synth\Managers\VisualContext\VisionLooks::knownNpcKeys();
        if ($knownNpcs !== null) $statusPayload['npc_vision_known'] = $knownNpcs;
    }
    // NPC view pictures (vision.npc_view.v1): the same rule, while NPC_VIEW_PICTURE_MODE is shared.
    if (($event['type'] ?? '') === 'init' && ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && in_array(\Synth\Managers\VisualContext\NpcView::CAPABILITY, $event['capabilities'] ?? [], true)
        && \Synth\Managers\VisualContext\NpcView::enabled()) {
        $statusPayload['npc_view'] = true;
    }
    // The terminal answer to a voice turn whose transcript opened with another offered candidate's name.
    if ($status === 'speech_retarget' && is_array($detail['retarget'] ?? null)) $statusPayload['retarget'] = $detail['retarget'];
    // The Custom Location card's answer: the place at the player's spot and the playthrough's count (LocationPlaceWire).
    if ($status === 'place_result' && is_array($detail['place_state'] ?? null)) $statusPayload['place_state'] = $detail['place_state'];
    // dialogue.spectator.v1: SessionEvents passes the grant only for an init that asked for it.
    if (is_array($detail['spectator'] ?? null) && ($event['type'] ?? '') === 'init'
        && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')) $statusPayload['spectator'] = $detail['spectator'];
    if ($nativeTurn) $statusPayload['native_turn'] = true;
    if ($nativeTurn && $event['runtime_variant'] === 'vr' && in_array('action.vr_wait_verified.v1', $event['capabilities'], true)) {
        require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_wait_actions.php';
        if (synth_wait_runtime_supported($event)) $statusPayload['vr_wait'] = true;
    }
    if ($nativeTurn && in_array('dialogue.filler.v1', $event['capabilities'], true)) $statusPayload['filler_media'] = true;
    if ($deliveryReceipts && \Synth\Managers\Conversation\ConversationManager::supportsRechatTiming($event)) $statusPayload['rechat_timing_enabled'] = true;
    if ($deliveryReceipts) $statusPayload['delivery_receipts'] = true;
    if (str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && ($tuning = \Synth\Managers\Conversation\ConversationManager::tuningGrant($event)) !== null) $statusPayload['conversation_tuning'] = $tuning;
    if (str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && ($timing = \Synth\Managers\Conversation\SpeechTiming::grant($event)) !== null) $statusPayload['speech_timing'] = $timing;
    if (str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && ($openMic = \Synth\Managers\Conversation\OpenMicSettings::grant($event)) !== null) $statusPayload['open_mic'] = $openMic;
    if (str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && ($silentLines = \Synth\Managers\Conversation\SilentLineVoice::grant($event)) !== null) $statusPayload['silent_lines'] = $silentLines;
    if ($status === 'init_accepted' && \Synth\Managers\Conversation\ConversationManager::initGranted($event)) $statusPayload['conversation'] = true;
    if ($actorStats) $statusPayload['actor_stats'] = true;
    if ($actorCondition) $statusPayload['actor_condition'] = true;
    if ($actorCondition && \Synth\Managers\ContextManager\ActorConditionValidator::survivalSupported($event)) $statusPayload['survival_needs'] = true;
    // Confirmed NPC sales: granted only to a flat or VR init that negotiated the whole contract.
    if (($event['type'] ?? '')==='init' && \Synth\Managers\ActionsManager\TradeOffer::supported($event)) $statusPayload['trade_confirmation'] = true;
    // Any accepted init: a flat init with inventory capabilities is acknowledged under a higher init_*_accepted status.
    if (($event['type'] ?? '')==='init' && str_starts_with($status, 'init_') && str_ends_with($status, '_accepted')
        && \Synth\Managers\ActionsManager\ActionEligibility::confirmAvailable($event, $event['capabilities'] ?? [])) $statusPayload['player_confirm'] = true;
    if ($privateNarrator) $statusPayload['private_narrator'] = true;
    // Talking objects ride on the private narrator grant, whose storage check covers the object columns.
    if ($privateNarrator && in_array(\Synth\Managers\Narrator\NarratorObjectIdentity::CAPABILITY, $event['capabilities'] ?? [], true))
        $statusPayload['narrator_object'] = true;
    if ($companionComments) $statusPayload['companion_combat_comments'] = true;
    if ($combatTargets) $statusPayload['combat_targets'] = true;
    if ($combatTargets && synth_combat_contacts_supported($event)) $statusPayload['combat_contacts'] = true;
    if ($combatTargets && synth_enemy_awareness_supported($event)) $statusPayload['enemy_awareness'] = true;
    if (isset($detail['detail']) && trim(strval($detail['detail'])) !== '') {
        $statusPayload['detail'] = substr(trim(strval($detail['detail'])), 0, 1024);
    } elseif ($status === 'activate_accepted' && ($event['type'] ?? '') === 'activate'
        && \Synth\Bootstrap::config('SYNTH_ACTIVATION_REFUSED_REASON') === 'manual_off') {
        \Synth\Bootstrap::forget('SYNTH_ACTIVATION_REFUSED_REASON');
        $statusPayload['detail'] = 'manual_off';
    }
    if ($playerMood) {
        $statusPayload['player_mood'] = true;
    }
    if ($status === 'control_state' && \Synth\Managers\CharacterManager\ChatModes::supported($event)) {
        $statusPayload['chat_modes'] = \Synth\Managers\CharacterManager\ChatModes::state();
    }
    // Only an init or control_state of a session that negotiated Everyone carries the closed audience object.
    $audience = $detail['control_audience'] ?? null;
    if (is_array($audience) && ($status === 'control_state' || ($event['type'] ?? '') === 'init')) {
        require_once dirname(__DIR__, 3).'/managers/ContextManager/Native/synth_control.php';
        if (synth_control_everyone_supported($event) && in_array($audience['intent'] ?? null, ['normal','everyone'], true)
            && is_int($audience['reset_epoch'] ?? null) && $audience['reset_epoch'] >= 0)
            $statusPayload['control_audience'] = ['intent'=>$audience['intent'], 'reset_epoch'=>$audience['reset_epoch']];
    }
    // A flat game that applies daily routines gets the playthrough's whole list with every accepted context (NpcTaskManager).
    if ($status === 'context_accepted') {
        $routines = \Synth\Managers\NpcTaskManager\NpcSchedules::forStatus(\Synth\Bootstrap::db() ?? null, $event);
        if ($routines !== null) $statusPayload['npc_schedules'] = $routines;
        // Recent authored AI quest events for the flat HUD (QuestManager); a hint only, never part of the turn.
        $questNotices = \Synth\Managers\QuestManager\AuthoredQuestNotices::forStatus(\Synth\Bootstrap::db() ?? null, $event);
        $questNotices = \Synth\Managers\NpcTaskManager\PlanNotices::prepend(\Synth\Bootstrap::db() ?? null, $event, $questNotices);
        if ($questNotices !== null) $statusPayload['authored_quest_notices'] = $questNotices;
        if (function_exists('synth_protocol_deactivated_actors_for_status')) {
            $deactivatedActors = synth_protocol_deactivated_actors_for_status(\Synth\Bootstrap::db() ?? null, $event);
            if ($deactivatedActors !== null) $statusPayload['deactivated_actors'] = $deactivatedActors;
        }
    }
    $body .= synth_protocol_encode_response_line('status', $statusPayload, 'status', $wire);
    if ($status==='social_task_accepted' && in_array($event['type'] ?? '',['input_text','input_audio'],true)
        && synth_social_supported($event) && is_string(\Synth\Bootstrap::config('SYNTH_SOCIAL_INPUT_TEXT') ?? null)
        && is_array(\Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY') ?? null)) {
        $body .= synth_protocol_encode_response_line('dialogue',['speaker'=>\Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY'),
            'text'=>\Synth\Bootstrap::config('SYNTH_SOCIAL_INPUT_TEXT')],'player_input',$wire);
    }
    if (synth_social_supported($event) && in_array($status,
            ['context_accepted','social_task_accepted','social_task_progress_accepted'],true)) {
        $tasks=\Synth\Bootstrap::config('SYNTH_SOCIAL_ACK_TASKS') ?? [];
        if (!is_array($tasks) || !array_is_list($tasks) || count($tasks)>8)
            throw new LogicException('social_task_ack_invalid');
        foreach ($tasks as $index=>$task)
            $body .= synth_protocol_encode_response_line('social_task',['task'=>$task],'social_task_'.$index,$wire);
    }
    $body .= synth_protocol_encode_response_line('response_end', ['status' => 'complete'], 'end', $wire);
    return $body;
}

function synth_protocol_emit_ack(string $status, array $detail = []): void
{
    synth_protocol_ndjson_headers(false);
    synth_protocol_send_terminal('complete', synth_protocol_encode_ack($status, $detail));
}

function synth_protocol_emit_replay(array $claim): void
{
    synth_discard_json_response_buffer();
    $body = strval($claim['body'] ?? '');
    if ($body === '') {
        synth_reject_json_request(409, 'Completed request has no replayable response', [
            'code' => strval($claim['error_code'] ?? 'replay_unavailable'),
            'retryable' => false,
        ]);
    }
    $contentType = strval($claim['content_type'] ?? 'application/x-ndjson');
    // A failed reply's stored prefix may hold speech the client revoked. Replay only its non-speech lines.
    if (($claim['state'] ?? '') === 'failed' && $contentType === 'application/x-ndjson') {
        $body = implode('', array_filter(preg_split('/(?<=\n)/', $body, -1, PREG_SPLIT_NO_EMPTY),
            static fn(string $line): bool => (json_decode($line, true)['type'] ?? '') !== 'dialogue'));
    }
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Content-Type: ' . $contentType);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $body;
}

function synth_protocol_encode_terminal_error(string $code, string $detail = '', ?array $wire = null, bool $started = false): string
{
    $payload = ['code' => $code];
    if ($detail !== '') {
        $payload['detail'] = substr($detail, 0, 1024);
    }
    $body = $started ? '' : synth_protocol_encode_response_line('response_start', synth_protocol_start_payload($wire), 'start', $wire);
    $body .= synth_protocol_encode_response_line('status', $payload, $started ? synth_protocol_next_line_suffix('status') : 'status', $wire);
    return $body . synth_protocol_encode_response_line('response_end', ['status' => 'error'], 'end', $wire);
}

function synth_protocol_emit_terminal_error(string $code, string $detail = ''): void
{
    synth_protocol_ndjson_headers(false);
    $started = !empty(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_STARTED'));
    synth_protocol_send_terminal('failed', synth_protocol_encode_terminal_error($code, $detail, started: $started), $code);
}

function synth_json_response_enabled(): bool
{
    return (\Synth\Bootstrap::config("SYNTH_RESPONSE_FORMAT") ?? "json") === "json";
}

function synth_response_stream_requested(): bool
{
    return !empty(\Synth\Bootstrap::config('SYNTH_RESPONSE_STREAMING'));
}

function synth_json_streaming_enabled(): bool
{
    return synth_json_response_enabled() && synth_response_stream_requested();
}

function synth_should_generate_npc_tts_before_emit(): bool
{
    return !synth_response_stream_requested();
}

// Native player speech may share the durable queue; legacy and process-local plans stay synchronous.
function synth_should_defer_speech_tts(?array $plan): bool
{
    if (!synth_json_response_enabled()) return false;
    if (synth_protocol_current_speech_role() !== 'player') return true;
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    return !empty(\Synth\Bootstrap::claimedRequest())
        && synth_protocol_owns_dialogue_turn($event)
        && !empty($plan['portable'])
        && in_array($plan['inputs']['TTSFUNCTION'] ?? '',
            ['xtts-fastapi', 'chatterbox', 'pockettts', 'cartesia', 'inworld'], true);
}

function synth_emit_json_response_envelope(array $lines, bool $close = false): void
{
    if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
    synth_protocol_ensure_response_started();
    // A buffered batch shows its command lines; GestureCatalog reads the model's reply for the rest.
    $gestureStreamed = synth_json_streaming_enabled();
    $batchHasCommand = in_array('rolecommand', array_map(static fn ($line) => strtolower(trim(strval($line['action'] ?? ''))), $lines), true);
    $lines = array_values($lines);
    $lastNpcSayIndex = -1;
    foreach ($lines as $idx => $candidateLine) {
        $candidateAction = strtolower(trim(strval($candidateLine['action'] ?? '')));
        if ($candidateAction === 'say' && ($candidateLine['speech_role'] ?? '') === 'npc'
            && trim(strval($candidateLine['subtitle'] ?? $candidateLine['text'] ?? '')) !== '') {
            $lastNpcSayIndex = $idx;
        }
    }
    if ($lastNpcSayIndex >= 0) {
        // Tag directly on the line array so mid-loop array_splice() cannot shift the closing NPC line.
        $lines[$lastNpcSayIndex]['_synth_last_npc_say'] = true;
    }
    // Pre-check ONLY Consume rolecommands for uncarried items so SYNTH_CONSUME_MISSING_ITEM is ready
    // before the closing NPC dialogue line emits without touching reply-line-bound actions (Follow/Barter/etc.).
    foreach ($lines as $idx => $candidateLine) {
        if (strtolower(trim(strval($candidateLine['action'] ?? ''))) !== 'rolecommand') {
            continue;
        }
        $missing = synth_precheck_consume_missing_item($candidateLine);
        if ($missing !== null) {
            $lines[$idx]['_synth_consume_missing_item'] = $missing;
            \Synth\Bootstrap::set('SYNTH_CONSUME_MISSING_ITEM', $missing);
        }
    }
    for ($index = 0; $index < count($lines); $index++) {
        $line = $lines[$index];
        if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
        $action = strtolower(trim(strval($line['action'] ?? '')));
        if ($action==='social_task') {
            $event=\Synth\Bootstrap::requestEvent()['json'] ?? [];
            $task=$line['metadata']['task'] ?? null;
            if (!synth_social_supported($event) || !is_array($task)
                || ($task['schema'] ?? '')!=='synth.social.task.v1')
                throw new LogicException('social_task_response_unavailable');
            synth_protocol_write_response_line('social_task',['task'=>$task],synth_protocol_next_line_suffix('social_task'));
            continue;
        }
        if ($action === 'say') {
            $speaker = synth_protocol_response_speaker(strval($line['speaker'] ?? ''),$line['speech_role'] ?? null);
            if ($speaker === null) {
                synth_protocol_write_response_line('status', [
                    'code' => 'speaker_identity_unresolved',
                    'detail' => substr('No canonical identity is available for ' . strval($line['speaker'] ?? ''), 0, 1024),
                ], synth_protocol_next_line_suffix('status'));
                continue;
            }
            $text = trim(strval($line['subtitle'] ?? $line['text'] ?? ''));
            if ($text !== '') {
                $payload = [
                    'speaker' => $speaker,
                    'text' => substr($text, 0, 4096),
                ];
                $turnEvent = \Synth\Bootstrap::requestEvent()['json'] ?? [];
                $musicCapable = is_array($turnEvent) && \Synth\Managers\ActionsManager\PerformSongAction::eventHasCapability($turnEvent);
                if ($musicCapable && !empty($line['metadata']['music_song_intro'])) {
                    $payload['music_song_intro'] = true;
                }
                if ($musicCapable && !empty($line['metadata']['music_song'])) {
                    $payload['music_song'] = true;
                }
                $prebuiltSpeech = ($musicCapable && is_array($line['metadata']['prebuilt_speech'] ?? null)) ? $line['metadata']['prebuilt_speech'] : null;
                if ($prebuiltSpeech !== null) {
                    $payload['speech'] = $prebuiltSpeech;
                }
                $textOnly = $prebuiltSpeech !== null || !empty($line['text_only']) || !empty($line['metadata']['text_only']);
                $cacheKey = $textOnly ? '' : synth_npc_tts_status_key(strval($line['tts_cache_key'] ?? ''));
                $autoMessage = $line['metadata']['autochat_message_id'] ?? null;
                if ($cacheKey !== '' && ($line['speech_role'] ?? '') === 'player' && is_int($autoMessage)
                    && $autoMessage > 0 && ($line['utterance_id'] ?? '') === (synth_autochat_line()['utterance_id'] ?? null)) {
                    // This message owns the result, even if another request already populated the same cache key.
                    $payload['speech'] = ['schema' => 'synth.speech.v1', 'utterance_id' => $line['utterance_id'],
                        'cache_key' => $cacheKey, 'status' => 'pending', 'deadline_ms' => 30000, 'message_id' => $autoMessage];
                } elseif ($cacheKey !== '') {
                    $ttsStatus = synth_read_npc_tts_status($cacheKey, dirname(__DIR__, 3));
                    if (isset($ttsStatus['_job_id'])) {
                        require_once dirname(__DIR__, 3).'/managers/TtsStudio/Native/synth_tts_worker.php';
                        $ttsStatus=synth_tts_resolve_job_status(\Synth\Bootstrap::db(),$ttsStatus);
                    }
                    if (($ttsStatus['status'] ?? '')==='ready' && is_array($ttsStatus['media'] ?? null)) {
                        try { synth_media_require_ready(\Synth\Bootstrap::db() ?? null,$ttsStatus['media']); }
                        catch (SynthMediaException) {
                            $ttsStatus['status']='failed';
                            unset($ttsStatus['media']);
                        }
                    }
                    $state = strval($ttsStatus['status'] ?? 'unknown');
                    if (!in_array($state, ['ready', 'failed'], true)) {
                        $state = 'pending';
                    }
                    $utteranceId = trim(strval($line['utterance_id'] ?? $line['metadata']['utterance_id'] ?? ''));
                    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $utteranceId) !== 1) {
                        $utteranceId = 'utterance:' . substr(hash('sha256', $cacheKey . '|' . $text), 0, 32);
                    }
                    $payload['speech'] = [
                        'schema' => 'synth.speech.v1',
                        'utterance_id' => $utteranceId,
                        'cache_key' => $cacheKey,
                        'status' => $state,
                        'deadline_ms' => 30000,
                    ];
                    if ($state === 'ready' && is_array($ttsStatus['media'] ?? null)) {
                        $payload['speech']['media'] = $ttsStatus['media'];
                    }
                }
                // speech.gesture.v1: one per direct reply without an action, on its first NPC line whose mood is known.
                $gesture = \Synth\Managers\DialogueManager\GestureCatalog::forLine($turnEvent,
                    $line, $gestureStreamed, $batchHasCommand, $speaker);
                if ($gesture !== null) $payload['gesture'] = $gesture;
                // Server-resolved facial expression from mood + emotion_intensity on protocol v2 dialogue lines (#233).
                $isProtocolV2 = is_array($turnEvent) && intval($turnEvent['protocol_version'] ?? 1) === 2;
                if ($isProtocolV2 && ($line['speech_role'] ?? '') === 'npc') {
                    $resolvedExpression = \Synth\Managers\CharacterManager\SpeechExpression::resolve(
                        $line['metadata']['mood'] ?? '',
                        $line['metadata']['emotion_intensity'] ?? ''
                    );
                    if ($resolvedExpression !== null) {
                        $payload['expression'] = $resolvedExpression;
                    }
                }
                // Closing-line notice on protocol v2 when Consume named an item the NPC does not carry (#245).
                $consumeMissing = \Synth\Bootstrap::config('SYNTH_CONSUME_MISSING_ITEM');
                if ($isProtocolV2 && is_string($consumeMissing) && $consumeMissing !== ''
                    && ($line['speech_role'] ?? '') === 'npc' && !empty($line['_synth_last_npc_say'])) {
                    $payload['action_feedback'] = \Synth\Managers\ActionsManager\ConsumeAction::FEEDBACK;
                    $payload[\Synth\Managers\ActionsManager\ConsumeAction::FEEDBACK_ITEM_FIELD] = $consumeMissing;
                    \Synth\Bootstrap::forget('SYNTH_CONSUME_MISSING_ITEM');
                }
                $until = \Synth\Managers\CharacterManager\DrunkState::stumbleUntil(
                    $turnEvent, $line, $speaker
                );
                if ($until !== null) $payload['drunk_until_ticks'] = $until;
                synth_protocol_write_response_line('dialogue', $payload, synth_protocol_next_line_suffix('dialogue'), $line);
                // A group companion order's lines follow the addressed NPC's first reply line (never for a private object NPC).
                if (\Synth\Bootstrap::config('SYNTH_PRIVATE_OBJECT_TURN') !== true) {
                    array_splice($lines, $index + 1, 0, \Synth\Managers\ActionsManager\CompanionOrders::groupLines($speaker));
                }
                \Synth\Managers\DialogueManager\TurnState::current()->timing?->published(
                    $line['speech_role'] ?? '', $payload['speech']['status'] ?? null);
            }
            continue;
        }
        if ($action === 'rolecommand') {
            $precheckedMissing = is_string($line['_synth_consume_missing_item'] ?? null)
                ? $line['_synth_consume_missing_item']
                : '';
            if ($precheckedMissing !== '') {
                \Synth\Bootstrap::forget('SYNTH_CONSUME_MISSING_ITEM');
                synth_protocol_write_response_line('status', [
                    'code' => 'action_item_missing',
                    'detail' => substr('Consume was not emitted because the NPC does not carry: ' . $precheckedMissing, 0, 1024),
                ], synth_protocol_next_line_suffix('status'));
                continue;
            }
            $typedAction = synth_protocol_action_from_legacy_line($line);
            if ($typedAction !== null) {
                synth_protocol_write_response_line('action', ['action' => $typedAction], synth_protocol_next_line_suffix('action'));
            } else {
                $streamedMissing = \Synth\Bootstrap::config('SYNTH_CONSUME_MISSING_ITEM');
                if (is_string($streamedMissing) && $streamedMissing !== '') {
                    \Synth\Bootstrap::forget('SYNTH_CONSUME_MISSING_ITEM');
                    synth_protocol_write_response_line('status', [
                        'code' => 'action_item_missing',
                        'detail' => substr('Consume was not emitted because the NPC does not carry: ' . $streamedMissing, 0, 1024),
                    ], synth_protocol_next_line_suffix('status'));
                } else {
                    synth_protocol_write_response_line('status', [
                        'code' => 'action_capability_unavailable',
                        'detail' => substr('Action was not emitted because its exact actor, target, or negotiated capability was unavailable: ' . strval($line['command_name'] ?? $line['text'] ?? ''), 0, 1024),
                    ], synth_protocol_next_line_suffix('status'));
                }
            }
        }
    }
}

/**
 * Checks whether a protocol v2 Consume rolecommand names an item absent from the NPC's complete inventory.
 * Records the item_missing ActionReceipt once and returns the plain item name on refusal, or null otherwise.
 * Never touches non-Consume actions or carried consumables.
 */
function synth_precheck_consume_missing_item(array $line): ?string
{
    $db = \Synth\Bootstrap::db() ?? null;
    if (!$db || !function_exists('synth_protocol_record_action_intent')) {
        return null;
    }
    $serverCode = trim(strval($line['command_name'] ?? $line['metadata']['command_name'] ?? $line['text'] ?? ''));
    if ($serverCode === '') {
        return null;
    }
    if (function_exists('getFunctionCodeName')) {
        $resolved = getFunctionCodeName($serverCode);
        if (is_string($resolved) && $resolved !== '') {
            $serverCode = $resolved;
        }
    }
    if ($serverCode !== \Synth\Managers\ActionsManager\ConsumeAction::CODE) {
        return null;
    }
    if (!synth_jev_action_code_allowed($serverCode)) {
        return null;
    }
    $clientCaps = is_array(\Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES')
        : [];
    if (!in_array('action.consume', $clientCaps, true)) {
        return null;
    }
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
    if (!is_array($event) || intval($event['protocol_version'] ?? 1) !== 2) {
        return null;
    }
    if (($event['type'] ?? '') === 'trigger'
        && ($event['payload']['kind'] ?? '') === 'rechat'
        && !synth_rechat_action_code_allowed($serverCode)) {
        return null;
    }
    if (!synth_protocol_supports_consumption($event)) {
        return null;
    }
    $targetName = trim(strval($line['target'] ?? $line['metadata']['target'] ?? ''));
    $consumeItem = trim(strval($line['item'] ?? $line['metadata']['item'] ?? ''));
    if ($consumeItem !== '' && $targetName !== '' && $consumeItem !== $targetName) {
        return null;
    }
    if ($consumeItem === '') {
        $consumeItem = $targetName;
    }
    if ($consumeItem === '' || strlen($consumeItem) > 255) {
        return null;
    }
    $actor = synth_protocol_response_speaker(strval($line['speaker'] ?? ''));
    if (!is_array($actor) || isset($actor['kind'])) {
        return null;
    }
    $captured = synth_protocol_current_context($db, $event);
    if (!is_array($captured)) {
        return null;
    }
    $actorKey = \Synth\Managers\ActionsManager\TradeOffer::actorKey($actor);
    foreach ($captured['payload']['actor_states'] ?? [] as $actorState) {
        if (!is_array($actorState)
            || \Synth\Managers\ActionsManager\TradeOffer::actorKey($actorState['actor'] ?? []) !== $actorKey) {
            continue;
        }
        if (($actorState['inventory_observation'] ?? '') === 'complete') {
            $missing = \Synth\Managers\ActionsManager\ConsumeAction::missingItem(
                $consumeItem,
                \Synth\Managers\ActionsManager\ConsumeAction::offeredForms($actorState)
            );
            if ($missing !== null) {
                $scope = is_string($event['session_id'] ?? null) && is_string($event['request_id'] ?? null)
                    && $event['session_id'] !== '' && $event['request_id'] !== ''
                    ? ['request_id' => $event['request_id'], 'session_id' => $event['session_id'], 'generation' => max(0, intval($event['generation'] ?? 0))]
                    : null;
                if ($scope !== null) {
                    $now = max(0, intval(\Synth\Bootstrap::gameRequest()[2] ?? 0));
                    \Synth\Managers\ActionsManager\ActionReceipt::record(
                        $db,
                        \Synth\Managers\ActionsManager\ActionReceipt::refusal(
                            $scope,
                            trim(strval($actor['display_name'] ?? $line['speaker'] ?? '')),
                            is_string($actor['form_id'] ?? null) ? $actor['form_id'] : null,
                            \Synth\Managers\ActionsManager\ConsumeAction::CODE,
                            \Synth\Managers\ActionsManager\ConsumeAction::RECEIPT_REASON_NOT_CARRIED,
                            $now
                        )
                    );
                }
                if (class_exists('Logger')) {
                    Logger::info('[CONSUME] Action refused: named item is not carried by the NPC.');
                }

                return $missing;
            }
        }
        break;
    }

    return null;
}

function synth_buffer_response_close(): void
{
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_CLOSE', true);
}

function synth_abort_json_response(): void
{
    if (class_exists(\Synth\Managers\SpeechManager\StreamedSpeech::class, false)) {
        \Synth\Managers\SpeechManager\StreamedSpeech::cancelAll();
    }
    synth_buffer_response_close();
    if (function_exists("terminate")) {
        terminate();
    }
    synth_emit_buffered_json_response();
    die();
}

function synth_buffer_response_line(string $speaker, string $action, string $text, array $metadata = [], ?string $speechRole = null): void
{
    $speaker = trim($speaker);
    $action = trim($action);
    $text = trim($text);
    // Final delivery boundary also covers direct acknowledgements which bypass
    // returnLines. Never retain an audio key for rejected or replaced speech.
    if (strcasecmp($action,'say')===0
        && ($speechRole ?? synth_protocol_current_speech_role($speaker))==='npc') {
        require_once dirname(__DIR__, 3).'/managers/CharacterManager/Native/synth_character_forms.php';
        $policy=synth_character_current_speech_policy();
        if ($policy!=='') {
            $emitted=(bool)(\Synth\Bootstrap::config('SYNTH_CANONICAL_SPEECH_BUFFERED') ?? false);
            $constrained=synth_character_constrain_lines([$text],$policy,$emitted);
            \Synth\Bootstrap::set('SYNTH_CANONICAL_SPEECH_BUFFERED', $emitted);
            if ($constrained===[]) return;
            if ($text!==$constrained[0]) unset($metadata['tts_cache_key']);
            $text=$constrained[0];
        }
    }
    if ($speaker === "" && $action === "" && $text === "") {
        return;
    }
    if (strcasecmp($action, "rolecommand") === 0 && $text === "" &&
        trim(strval($metadata["command_name"] ?? $metadata["command"] ?? "")) === "") {
        if (class_exists('Logger')) {
            Logger::warn('[plugin-response] Dropped empty rolecommand response line');
        }
        return;
    }

    $line = [
        "schema" => "synth.response.line.v1",
        "speaker" => $speaker,
        "action" => $action,
        "text" => $text,
    ];

    if (strtolower($action)==='say') {
        // Freeze the producer lane now; buffered emission may happen after its voice/profile is restored.
        // Listener/model metadata must not grant a different speaker role.
        $line['speech_role']=$speechRole ?? synth_protocol_current_speech_role($speaker);
        if (!in_array($line['speech_role'],['npc','player','narrator'],true)) throw new LogicException('invalid_speech_role');
    }
    if (($line['speech_role'] ?? null)==='narrator') {
        $line["display_name"] = function_exists('synthGetNarratorRoleplayName')
            ? synthGetNarratorRoleplayName()
            : 'The Narrator';
    }

    if (strtolower($action) === "say") {
        $listener = strtolower(trim(strval($metadata["listener"] ?? "")));
        // Player producers select their own connector or explicitly emit text-only output.
        // Do not infer that lane from a display name: an NPC can also be named Player.
        $playerSpeech = in_array($listener, ['__player_tts', '__player_menu_tts'], true);
        $textOnly = $listener === '__player_text_only' || !empty($metadata['text_only']) ||
            (!$playerSpeech && strtolower(trim(strval(\Synth\Bootstrap::config('TTSFUNCTION') ?? ''))) === 'none');
        $line["action"] = "say";
        $line["text"] = $text;
        $line["subtitle"] = $text;
        // Freeze the selected profile's decision before another profile can replace the globals.
        $line['text_only'] = $textOnly;
        if ($textOnly) {
            $metadata['text_only'] = true;
            unset($metadata['tts_cache_key']);
        }
        if (!$textOnly) {
            $line["tts_text"] = $text;
            if (function_exists("synth_tts_cache_key")) {
                $line["tts_cache_key"] = synth_tts_cache_key(dirname(__DIR__, 3), $speaker, $text);
            }
            $explicitTtsCacheKey = trim(strval($metadata["tts_cache_key"] ?? ""));
            if ($explicitTtsCacheKey !== "") {
                $line["tts_cache_key"] = $explicitTtsCacheKey;
            }
        }
    }

    $requestId = class_exists('Logger') ? Logger::getRequestId() : (\Synth\Bootstrap::config("SYNTH_REQUEST_ID") ?? "");
    if ($requestId !== "") {
        $line["request_id"] = $requestId;
        $metadata["request_id"] = $requestId;
    }

    $metadata = array_filter($metadata, static function ($value) {
        return $value !== null && $value !== "";
    });
    if (!empty($metadata)) {
        $topLevelMetadataKeys = [
            "listener",
            "listener_formid",
            "rechat_target",
            "rechat_target_formid",
            "utterance_id",
            "message",
            "target",
            "item",
            "amount",
            "location",
            "npc",
            "speaker_refid",
            "speaker_formid",
            "target_refid",
            "target_formid",
            "item_refid",
            "item_baseid",
            "item_plugin",
            "item_stable_key",
            "location_refid",
            "baseid",
            "command",
            "command_name",
            "payload",
            "model",
            "setting",
            "value",
            "refid",
            "name",
            "character",
            "instruction",
            "task_id",
            "speech",
            "request_type",
            "action_source",
            "authority",
            "display_name",
        ];
        foreach ($topLevelMetadataKeys as $metadataKey) {
            if (isset($metadata[$metadataKey]) && trim(strval($metadata[$metadataKey])) !== "") {
                $line[$metadataKey] = trim(strval($metadata[$metadataKey]));
            }
        }
        if (isset($metadata["command_args"]) && is_array($metadata["command_args"])) {
            $line["command_args"] = array_values(array_map("strval", $metadata["command_args"]));
        }
        $line["metadata"] = $metadata;
    }

    \Synth\Bootstrap::append('SYNTH_JSON_RESPONSE_LINES', $line);
    \Synth\Managers\DialogueManager\TurnState::current()->timing?->buffered($line['speech_role'] ?? '');

    if (synth_json_streaming_enabled()) {
        $holdForAsync = strtolower($action) === 'say'
            && empty($line['text_only'])
            && !empty($line['tts_cache_key'])
            && ($line['speech_role'] ?? '') !== 'player'
            && \Synth\Managers\SpeechManager\StreamedSpeech::canStreamCurrentConfig();
        if ($holdForAsync && \Synth\Managers\SpeechManager\StreamedSpeech::holdLine($line)) {
            if (class_exists('Logger')) {
                Logger::debug('[plugin-response] held streamed speech line for async in-process TTS' . Logger::formatContext([
                    'speaker' => $line['speaker'] ?? '',
                    'utterance_id' => $line['utterance_id'] ?? ($line['metadata']['utterance_id'] ?? ''),
                    'tts_cache_key' => $line['tts_cache_key'] ?? '',
                ]));
            }
            return;
        }
        if (\Synth\Managers\SpeechManager\StreamedSpeech::hasPendingSlots()) {
            \Synth\Managers\SpeechManager\StreamedSpeech::flush();
        }
        if (class_exists('Logger')) {
            $elapsedMs = null;
            if (\Synth\Bootstrap::has('SYNTH_TURN_START_TIME') && is_numeric(\Synth\Bootstrap::config("SYNTH_TURN_START_TIME"))) {
                $elapsedMs = round((microtime(true) - (float)\Synth\Bootstrap::config("SYNTH_TURN_START_TIME")) * 1000, 2);
            }
            Logger::info("[plugin-response] streamed JSON envelope" . Logger::formatContext([
                "elapsed_ms" => $elapsedMs,
                "speaker" => $line["speaker"] ?? "",
                "action" => $line["action"] ?? "",
                "utterance_id" => $line["utterance_id"] ?? ($line["metadata"]["utterance_id"] ?? ""),
                "tts_cache_key" => $line["tts_cache_key"] ?? "",
                "chars" => strlen((string)($line["text"] ?? "")),
            ]));
        }
        synth_emit_json_response_envelope([$line], false);
    }
}

function synth_buffer_speech_response_line(
    string $speaker,
    string $subtitle,
    string $expression = "",
    string $listener = "",
    string $animation = "",
    string $phonetic = "",
    $volume = null,
    string $rechatTarget = "",
    string $utteranceId = "",
    string $ttsCacheKey = "",
    ?string $speechRole = null,
    string $mood = ""
): void {
    if (function_exists('synth_protocol_assert_request_active')) synth_protocol_assert_request_active();
    $lastLlm = \Synth\Bootstrap::config('LAST_LLM_RESPONSE');
    $emotionIntensity = is_array($lastLlm) && is_string($lastLlm['emotion_intensity'] ?? null)
        ? trim($lastLlm['emotion_intensity'])
        : '';
    $metadata = [
        // The line's own mood and intensity; gesture and SpeechExpression derive from them.
        "mood" => trim($mood),
        "emotion_intensity" => $emotionIntensity,
        "expression" => trim($expression),
        "listener" => trim($listener),
        "animation" => trim($animation),
        "phonetic" => trim($phonetic),
        "volume" => $volume,
        "rechat_target" => trim($rechatTarget),
        "utterance_id" => trim($utteranceId),
        "tts_cache_key" => trim($ttsCacheKey),
    ];
    $speakerFormId = trim((string)(\Synth\Bootstrap::config("SYNTH_RESPONSE_SPEAKER_FORMID") ?? ""));
    $activeSpeaker = trim((string)(\Synth\Bootstrap::config("SYNTH_NAME") ?? ""));
    if ($speakerFormId !== "" && $activeSpeaker !== "" && strcasecmp($speaker, $activeSpeaker) === 0) {
        $metadata["speaker_formid"] = $speakerFormId;
        $metadata["speaker_refid"] = $speakerFormId;
    }
    if ((\Synth\Bootstrap::gameRequest()[0] ?? "") === "rechat") {
        $previousSpeakerFormId = trim((string)(\Synth\Bootstrap::config("RECHAT_REQUEST_PAYLOAD")["speaker_formid"] ?? ""));
        if ($previousSpeakerFormId !== "") {
            $metadata["listener_formid"] = $previousSpeakerFormId;
            $metadata["rechat_target_formid"] = $previousSpeakerFormId;
        }
    }
    synth_buffer_response_line($speaker, "say", $subtitle, $metadata, $speechRole);
}

// True when the command was buffered for the game or carried out by the server; false when dropped or refused.
function synth_buffer_command_response_line(string $speaker, string $command, array $args = []): bool
{
    $decodedCommand = synthDecodeCommandAction($command, $args);
    $metadata = $decodedCommand["metadata"];
    $commandPayload = $decodedCommand["command_payload"];
    $commandName = $decodedCommand["command_name"];
    $commandArgs = $decodedCommand["command_args"];
    if (trim($commandName) === "") {
        if (class_exists('Logger')) {
            Logger::warn('[plugin-response] Dropped command response without a command name');
        }
        return false;
    }
    // ReadBook is read aloud by the server (ReadingManager), never sent to the game.
    if (\Synth\Managers\ReadingManager\ReadBookAction::consume($speaker, $commandName, strval($args['target'] ?? $commandArgs[0] ?? ''))) {
        return true;
    }
    // Create_Task, Resolve_Task, Remember_Place and Set_Schedule are the server's own (NpcTaskManager), never sent to the game.
    if (\Synth\Managers\NpcTaskManager\NpcTaskActions::consume($speaker, $commandName, $args, strval($commandArgs[0] ?? ''), $applied)) {
        return $applied;
    }
    if ($commandPayload !== "") {
        $metadata["command"] = $commandPayload;
    }
    if ($commandName !== "") {
        $metadata["command_name"] = $commandName;
    }
    if (!empty($commandArgs)) {
        $metadata["command_args"] = $commandArgs;
    }

    $normalizedCommand = strtolower($commandName);
    if (!empty($commandArgs)) {
        if (in_array($normalizedCommand, ["attack", "follow", "moveto", "inspect", "travelto"], true)) {
            $metadata["target"] = $metadata["target"] ?? $commandArgs[0];
            if ($normalizedCommand === "travelto") {
                $metadata["location"] = $metadata["location"] ?? $commandArgs[0];
            }
        } elseif ($normalizedCommand === "givecapsto") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[1] ?? "");
        } elseif ($normalizedCommand === "takecapsfromplayer") {
            if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
                $metadata['target'] = $metadata['target'] ?? ($commandArgs[0] ?? '');
                $metadata['amount'] = $metadata['amount'] ?? ($commandArgs[1] ?? '');
            } else $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[0] ?? "");
        } elseif ($normalizedCommand === "giveitemto") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["item"] = $metadata["item"] ?? ($commandArgs[1] ?? "");
            $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[2] ?? "");
        } elseif (in_array($normalizedCommand, ["pickupitem", "consume", "equipitem", "unequipitem"], true)) {
            $metadata["item"] = $metadata["item"] ?? ($commandArgs[0] ?? "");
        } elseif ($normalizedCommand === "spawncaps") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[1] ?? "");
        } elseif ($normalizedCommand === "spawnitem") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["item"] = $metadata["item"] ?? ($commandArgs[1] ?? "");
            $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[2] ?? "");
        } elseif ($normalizedCommand === "teleportactor") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["location"] = $metadata["location"] ?? ($commandArgs[1] ?? "");
        } elseif ($normalizedCommand === "killtarget") {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
        } elseif ($normalizedCommand === "debugnotification") {
            $metadata["message"] = $metadata["message"] ?? ($commandArgs[0] ?? "");
        } elseif ($normalizedCommand === "refreshnpcvoice") {
            $metadata["npc"] = $metadata["npc"] ?? ($commandArgs[0] ?? "");
        } else {
            $metadata["target"] = $metadata["target"] ?? ($commandArgs[0] ?? "");
            $metadata["item"] = $metadata["item"] ?? ($commandArgs[1] ?? "");
            $metadata["amount"] = $metadata["amount"] ?? ($commandArgs[2] ?? "");
        }
    }

    foreach ([
        "message",
        "target",
        "item",
        "amount",
        "location",
        "npc",
        "speaker_refid",
        "speaker_formid",
        "target_refid",
        "target_formid",
        "item_refid",
        "item_baseid",
        "item_plugin",
        "item_stable_key",
        "location_refid",
        "baseid",
        "request_type",
        "action_source",
        "authority",
    ] as $key) {
        if (array_key_exists($key, $args) && is_scalar($args[$key]) && trim(strval($args[$key])) !== "") {
            $metadata[$key] = trim(strval($args[$key]));
        }
    }
    synth_buffer_response_line($speaker, "rolecommand", $commandName, $metadata);
    return true;
}

function synth_capture_response_output(string $chunk): string
{
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_RAW', (\Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_RAW") ?? "") . $chunk);
    return "";
}

function synth_start_json_response_buffer(): void
{
    // The social arrival path restarts capture after admission. Do not nest two capture callbacks.
    synth_discard_json_response_buffer();
    \Synth\Bootstrap::forget('SYNTH_NATIVE_PLAYER_TRANSCRIPT_OWNER');
    \Synth\Bootstrap::forget('SYNTH_CONSUME_MISSING_ITEM');
    \Synth\Bootstrap::set('SYNTH_CANONICAL_SPEECH_EMITTED', false);
    \Synth\Bootstrap::set('SYNTH_CANONICAL_SPEECH_BUFFERED', false);
    if (!synth_json_response_enabled()) {
        return;
    }

    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', []);
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_RAW', "");
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_CLOSE', false);
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED', false);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_STARTED', false);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', 0);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', '');

    $streamingEnabled = synth_json_streaming_enabled();
    if ($streamingEnabled) {
        synth_protocol_ndjson_headers(true);
    } elseif (PHP_SAPI !== "cli" && !headers_sent()) {
        header("Content-Type: application/x-ndjson; charset=utf-8");
        header("Cache-Control: no-store");
    }

    if ($streamingEnabled) {
        return;
    }

    ob_start("synth_capture_response_output");
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_BUFFER_LEVEL', ob_get_level());
}

// Drop captured legacy output before sending any real response bytes, including one-shot replies and replays.
function synth_discard_json_response_buffer(): void
{
    $level = intval(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_BUFFER_LEVEL') ?? 0);
    if ($level < 1) return;
    \Synth\Bootstrap::forget('SYNTH_JSON_RESPONSE_BUFFER_LEVEL');
    while (ob_get_level() >= $level && @ob_end_clean()) {}
}

function synth_protocol_cancelled_tail(): string
{
    $head = !empty(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_STARTED')) ? ''
        : synth_protocol_encode_response_line('response_start', synth_protocol_start_payload(), 'start');
    return $head.synth_protocol_encode_response_line('response_end', ['status' => 'cancelled'], 'end');
}

// Send only the selected tail. A second close has no outcome or bytes of its own.
function synth_protocol_send_terminal(string $state, string $tail, string $errorCode = ''): ?string
{
    if (!empty(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED'))) return null;
    synth_discard_json_response_buffer();
    $prefix = strval(\Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_BODY') ?? '');
    if (!empty(\Synth\Bootstrap::claimedRequest())) {
        $db = \Synth\Bootstrap::db();
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
        if ($db && isset($event['session_id'], $event['request_id'], $event['turn_id'], $event['generation'],
            $event['runtime_variant'], $event['protocol_version'])
            && synth_protocol_response_context($event) === synth_protocol_response_context()) {
            $stored = \Synth\Managers\ContextManager\Spectator::withoutGrant($tail);
            [$state, $resolved] = synth_protocol_resolve_terminal($db, $event, $state, $errorCode, $prefix, $stored);
            if ($resolved !== $stored) $tail = $resolved;
        } else {
            $state = 'failed';
            $tail = synth_protocol_encode_terminal_error('backend_request_failed', started: $prefix !== '');
        }
    }
    \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED', true);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_STARTED', true);
    \Synth\Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', $prefix.\Synth\Managers\ContextManager\Spectator::withoutGrant($tail));
    echo $tail;
    synth_protocol_flush_output();
    $timing = \Synth\Managers\DialogueManager\TurnState::current()->timing;
    if ($state === 'complete' && $prefix === '') $timing?->mark('acknowledged');
    else $timing?->terminal($state);
    return $state;
}

// Only the writer that actually completed this reply may run its deferred work.
function synth_emit_buffered_json_response(): bool
{
    if (!synth_json_response_enabled() || !empty(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED'))) return false;
    synth_protocol_assert_request_active();
    if (synth_json_streaming_enabled()) {
        if (class_exists(\Synth\Managers\SpeechManager\StreamedSpeech::class, false)
            && \Synth\Managers\SpeechManager\StreamedSpeech::hasPendingSlots()) {
            \Synth\Managers\SpeechManager\StreamedSpeech::flush();
        }
        synth_protocol_ensure_response_started();
    } else {
        synth_emit_json_response_envelope(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_LINES') ?? []);
        synth_protocol_assert_request_active();
    }
    synth_receipt_release_history();
    $tail = synth_protocol_encode_response_line('response_end', ['status' => 'complete'], 'end');
    $state = synth_protocol_send_terminal('complete', $tail);
    // Stop the success path (including deferred work). MainEntry cannot reopen the sealed response.
    if ($state === 'cancelled') throw new SYNTHProtocolCancelled('request_cancelled');
    if ($state === 'failed') throw new RuntimeException('Unable to complete protocol response.');
    if ($state !== 'complete') return false;
    if (empty(\Synth\Bootstrap::claimedRequest())) return true;

    return true;
}

// Discard any captured legacy output and close an interrupted response exactly once.
function synth_emit_cancelled_json_response(): void
{
    if (class_exists(\Synth\Managers\SpeechManager\StreamedSpeech::class, false)) {
        \Synth\Managers\SpeechManager\StreamedSpeech::cancelAll();
    }
    if (!empty(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED'))) return;
    synth_protocol_send_terminal('cancelled', synth_protocol_cancelled_tail(), 'request_cancelled');
}

// A failed context/prompt read must close the same stream, without reflecting
// exception text or replacing an already delivered response with a second one.
function synth_emit_failed_json_response(string $code = 'backend_request_failed', string $detail = ''): void
{
    if (class_exists(\Synth\Managers\SpeechManager\StreamedSpeech::class, false)) {
        \Synth\Managers\SpeechManager\StreamedSpeech::cancelAll();
    }
    if (!empty(\Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED'))) return;
    synth_protocol_ensure_response_started();
    synth_protocol_emit_terminal_error($code, $detail);
}

?>

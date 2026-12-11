<?php

/* Definitions and main includes */
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

@define("STOPALL_MAGIC_WORD", "/wake up/i");

@define("MAXIMUM_SENTENCE_SIZE", 125);
@define("MINIMUM_SENTENCE_SIZE", 75);

date_default_timezone_set('America/Los_Angeles');

if (!function_exists('mb_scrub')) {
    function mb_scrub($string, $encoding = null)
    {
        return is_string($string) ? $string : '';
    }
}

// SYNTH runtime defaults; the configuration loaded below may override them (managers/DialogueManager).
\Synth\Managers\DialogueManager\TurnRequestSetup::defaults();


// Cooldown for some actions
$COOLDOWNMAP=[];

$path = dirname((__FILE__)) . DIRECTORY_SEPARATOR;
\Synth\Bootstrap::set('ENGINE_PATH', $path);

require_once($path . "lib/runtime_bootstrap.php");
require_once($path . "managers/ListenerManager/Native/request.php");
require_once($path . "managers/MessageHandler/Native/response.php");
require_once($path . "managers/MessageHandler/Native/synth_protocol_state.php");
require_once($path . "managers/PromptManager/Native/synth_equipment_prompt.php");
require_once($path . "managers/CharacterManager/Native/synth_npc_identity.php");
require_once($path . "managers/TtsStudio/Native/player_tts_helpers.php");
synthRuntimeBootstrap($path, [
    'load_general_settings' => true,
    'load_stt_connector' => true,
    'load_player_name' => true,
    'load_narrator' => true,
    'run_db_updates' => false,
]);
require_once($path . "workers/Player2/Native/player2_health.php");
require_once($path . "managers/ServerStatus/Native/auditing.php");
require_once($path . "drivers/llm/Native/model_dynmodel.php");
require_once($path . "drivers/llm/Native/minimet5_service.php");
require_once($path . "lib/data_functions.php");
require_once($path . "lib/chat_helper_functions.php");
require_once($path . "drivers/llm/Native/lazy_xml.php");
require_once($path . "managers/MemoryManager/Native/memory_helper_vectordb.php");
require_once($path . "drivers/llm/Native/llm_randomizer.php");
require_once($path . "managers/ContextManager/Native/utils_game_timestamp.php");
require_once($path . "lib/legacy_logger.php");
require_once($path . "managers/SaveState/Native/save_rollback.php");
require_once($path . "processor/captured_dialogue.php");

// New profile system
require_once($path . "managers/ServerStatus/Native/semaphore_manager.class.php");

// Normalize the structured JSON request into the internal $gameRequest tuple.
$cooldownPeriod = 600;


if (php_sapi_name()=="cli" && !getenv('PHPUNIT_TEST')) {
    // You can run this script directly with php: main.php "Player text"
    \Synth\Bootstrap::set('db', new sql());
    $db = \Synth\Bootstrap::db();

    $newestTimes=\Synth\Core\DbManager\Dao\ContextEventDao::current($db)->newestTimes();
    $res=[["ts"=>$newestTimes["ts"]+2,"gamets"=>$newestTimes["gamets"]+2]];



    $synthRequestEvent = synth_normalize_json_event([
        "schema" => "synth.input.v1",
        "type" => "inputtext",
        "ts" => $res[0]["ts"],
        "gamets" => $res[0]["gamets"],
        "player" => [
            "name" => \Synth\Bootstrap::config("PLAYER_NAME") ?? "Player",
        ],
        "target" => [
            "name" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "The Narrator",
        ],
        "text" => $argv[1] ?? "",
        "game" => "fo4",
        "response_format" => "json",
    ]);
    $receivedData = synth_event_to_received_data($synthRequestEvent);
    \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', $synthRequestEvent);
    \Synth\Bootstrap::set('SYNTH_RESPONSE_FORMAT', "json");
    synthRuntimeSetActiveProfile($argv[2] ?? '');
    \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);

    \Synth\Bootstrap::forget('db');
} else {
    $synthRequestEvent = synth_decode_event_from_request($synthIngressEvent ?? null);
    if (!empty($synthRequestEvent["request_id"])) {
        Logger::setRequestId((string)$synthRequestEvent["request_id"]);
    } elseif (!empty($synthRequestEvent["payload"]["request_id"])) {
        Logger::setRequestId((string)$synthRequestEvent["payload"]["request_id"]);
    } else {
        Logger::bootstrapRequestId("main");
    }
    $receivedData = mb_scrub(synth_event_to_received_data($synthRequestEvent));
    \Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', $synthRequestEvent);
    \Synth\Bootstrap::set('SYNTH_RESPONSE_FORMAT', "json");
    $acceptHeader = strtolower((string)($_SERVER["HTTP_ACCEPT"] ?? ""));
    $streamHeader = strtolower((string)($_SERVER["HTTP_X_SYNTH_STREAM"] ?? ""));
    \Synth\Bootstrap::set('SYNTH_RESPONSE_STREAMING', synth_should_stream_json_response(
        $synthRequestEvent,
        $acceptHeader,
        $streamHeader
    ));

    // Runtime profile is resolved from JSON payload data later in the pipeline.

}


if (!function_exists('synthSummarizePlayerConsumedPayload')) {
function synthSummarizePlayerConsumedPayload(string $rawPayload): string
{
    $payload = json_decode($rawPayload, true);
    if (!is_array($payload)) {
        return $rawPayload;
    }

    $text = trim((string)($payload["text"] ?? ""));
    if ($text !== "") {
        return $text;
    }

    $playerName = trim((string)($payload["player"] ?? (\Synth\Bootstrap::config("PLAYER_NAME") ?? "The Sole Survivor")));
    $itemNames = [];
    foreach (($payload["items"] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $name = trim((string)($item["name"] ?? ""));
        if ($name !== "") {
            $itemNames[] = $name;
        }
    }
    if (empty($itemNames) && isset($payload["item"]) && is_array($payload["item"])) {
        $name = trim((string)($payload["item"]["name"] ?? ""));
        if ($name !== "") {
            $itemNames[] = $name;
        }
    }
    if (empty($itemNames)) {
        return $rawPayload;
    }

    if (count($itemNames) === 1) {
        $itemText = $itemNames[0];
    } elseif (count($itemNames) === 2) {
        $itemText = $itemNames[0] . " and " . $itemNames[1];
    } else {
        $last = array_pop($itemNames);
        $itemText = implode(", ", $itemNames) . ", and " . $last;
    }

    return $playerName . " consumed " . $itemText;
}
}


while (!getenv('PHPUNIT_TEST') && ob_get_length() && ob_end_clean())	;
if (!getenv('PHPUNIT_TEST')) {
    synth_start_json_response_buffer();
}
ignore_user_abort(true);
set_time_limit(1200);

$momentum=time();
// Per-turn values and the model call's state (managers/DialogueManager). The variables below are references to the
// TurnState that call_llm(), the drivers and the speech output read: sentences talked so far, actions sent so far,
// model call overrides, the error flag and the context messages.
$turnState = \Synth\Managers\DialogueManager\TurnRequestSetup::begin();
$talkedSoFar = &$turnState->talkedSoFar;
$alreadysent = &$turnState->alreadySent;
$overrideParameters = &$turnState->overrideParameters;
$ERROR_TRIGGERED = &$turnState->errorTriggered;
$contextData = &$turnState->contextData;

$LAST_ROLE="user";

/**********************
MAIN FLOW
***********************/

if (\Synth\Bootstrap::has('SYNTH_REQUEST_EVENT') && is_array(\Synth\Bootstrap::requestEvent())) {
    $gameRequest = synth_event_to_game_request(\Synth\Bootstrap::requestEvent());
} else {
    $gameRequest = ["", "", "", ""];
}
\Synth\Bootstrap::bind('gameRequest', $gameRequest);
\Synth\Bootstrap::forget('SYNTH_TURN_PEOPLE_SNAPSHOT');


$startTime = microtime(true);
\Synth\Bootstrap::set('SYNTH_TURN_START_TIME', $startTime);
//error_log("Audit run ID: " . \Synth\Bootstrap::config("AUDIT_RUNID"). " ({$gameRequest[0]}) started: ".$startTime);
\Synth\Bootstrap::set('AUDIT_RUNID_REQUEST', $gameRequest[0]);

$gameRequest[0] = strtolower($gameRequest[0]); // Who put 'diary' uppercase?
if (PHP_SAPI !== 'cli' && !getenv('PHPUNIT_TEST') && $gameRequest[0] !== 'request') {
    synthPlayer2HealthMarkGameActivity();
}
Logger::phaseStart("turn", [
    "type" => $gameRequest[0],
    "gamets" => $gameRequest[2] ?? "",
    "payload_preview" => isset($gameRequest[3]) ? Logger::summarizePayload((string)$gameRequest[3], 180) : "",
]);
Logger::info("[main] Request start" . Logger::formatContext([
    "type" => $gameRequest[0],
    "ts" => $gameRequest[1] ?? "",
    "gamets" => $gameRequest[2] ?? "",
    "streaming" => !empty(\Synth\Bootstrap::config('SYNTH_RESPONSE_STREAMING')),
]));

// Native timestamps do not authorize pruning shared legacy history. Save/timeline
// reconciliation must use a validated, explicitly scoped load transition.

if (in_array($gameRequest[0], ["conversation_start", "conversation_end"], true)) {
    $conversationSpeaker = function_exists('synth_extract_conversation_target')
        ? synth_extract_conversation_target((string)($gameRequest[3] ?? ""))
        : "The Narrator";

    if ($gameRequest[0] === "conversation_start") {
        // Conversation start is state-only. Speaking a greeting here blocks the
        // first real player response when chat opens and inputtext is sent.
    } else {
        synth_buffer_response_close();
    }

    if (synth_json_response_enabled()) {
        synth_emit_buffered_json_response();
    }
    @flush();
    exit;
}

// Database Connection
$db = \Synth\Bootstrap::db() ?? new sql();
\Synth\Bootstrap::set('db', $db);
\Synth\Bootstrap::forget('SYNTH_AMBIENT_NPC_EXCHANGE');
\Synth\Bootstrap::forget('SYNTH_AUTOCHAT');
$inventoryPromptText = '';
$synthAutoChat = false;

if (PHP_SAPI !== 'cli' && !getenv('PHPUNIT_TEST')) {
    $wireEvent = is_array(\Synth\Bootstrap::requestEvent()['json'] ?? null)
        ? \Synth\Bootstrap::requestEvent()['json']
        : [];
    // The v2 wire router (api/v2 PipelineRouter) claims the request and sends the event to its family's manager. Only
    // an admitted turn returns here, with its transcript, inventory prompt text and Auto Chat selection.
    [$transcript, $inventoryPromptText, $synthAutoChat] = \Synth\Api\V2\PipelineRouter::admit($db, $wireEvent, $gameRequest);
}
// The admitted turn's explicit state for the turn classes moved into managers/ (R07a).
$turnContext = new \Synth\Managers\DialogueManager\TurnContext($db, $gameRequest, $wireEvent ?? [], $transcript ?? null,
    $synthAutoChat, $inventoryPromptText, $startTime);

if (isset($gameRequest[3]) && is_string($gameRequest[3]) && in_array($gameRequest[0], [
    'infoplayer',
    'playerinfo',
    'newgame',
    'conversation_start',
    'inputtext',
    'inputtext_s',
        'narrator_inputtext',
    'cheatmode',
], true)) {
    synthMaybeSyncPlayerNameFromGamePayload($gameRequest[3]);
}

if ($gameRequest[0] === "captured_dialogue") {
    synthHandleCapturedDialogueEvent($gameRequest);
    if (synth_json_response_enabled()) {
        synth_emit_buffered_json_response();
    }
    @flush();
    exit;
}

// The execution mode and the request rewrite it makes (managers/ContextManager).
\Synth\Managers\ContextManager\TurnExecutionMode::apply($turnContext, $receivedData);

// The player's input: dialogue policy, Auto Chat, input adapters, echo, mode tags, user_input mark (managers/ListenerManager).
\Synth\Managers\ListenerManager\TurnInput::prepare($turnContext);

// Every request type except the fast commands waits for the MAIN lock (managers/ServerStatus).
\Synth\Managers\ServerStatus\TurnMainLock::acquire($turnContext);

// delete_event removes a recent chat row and ends the request (managers/ListenerManager).
\Synth\Managers\ListenerManager\TurnEventGates::deleteEvent($turnContext);


// Player rewrite (PLAYER_RESPEECH): a "**" player line is rewritten into $gameRequest[3] (managers/ListenerManager).
$player_rewrite_speech = \Synth\Managers\ListenerManager\TurnInput::rewritePlayerSpeech($turnContext);

// Narrator inititalization
// Note: We should check if we need to load Narrator profile in all type of requests.
if (!empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE')['profile_token'])) {
    synthRuntimeSetActiveProfile(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE')['profile_token']);
}
$narrator = \Synth\Managers\Narrator\TurnNarratorInit::init();


// Profile binding: the event or addressed NPC becomes the active runtime profile (managers/CharacterManager).
\Synth\Managers\CharacterManager\TurnProfileBinding::bind($turnContext);

// Profile loading: the speaker's NPC, profile and connector, their legacy globals, the model-slot refusal and the
// active profile (managers/CharacterManager). The values below are the ones the rest of the pipeline still reads.
$turnProfile = \Synth\Managers\CharacterManager\TurnProfileLoader::load($turnContext, $narrator ?? null);
$currentNpcData = $turnProfile->currentNpcData;
$currentProfileData = $turnProfile->currentProfileData;
$currentConnectorData = $turnProfile->currentConnectorData;
$npcMaster = $turnProfile->npcMaster;
$profile = $turnProfile->profile;
$connector = $turnProfile->connector;
$narrator = $turnProfile->narrator;
$narratorData = $turnProfile->narratorData;
$connectorSlot = $turnProfile->connectorSlot;
$connectorId = $turnProfile->connectorId;
$activeProfile = $turnProfile->activeProfile;
$result = $turnProfile->result;
$isNarratorScopedRequest = $turnProfile->isNarratorScopedRequest;


// End of profile selection

// Request field clean-up, diary cooldown, event-only log rows, bored redirect and combat bark cooldown
// (managers/ListenerManager).
\Synth\Managers\ListenerManager\TurnEventGates::apply($turnContext);


// Which requests may offer actions (managers/ActionsManager), then the party cache and IS_NPC (managers/ContextManager).
\Synth\Managers\ActionsManager\TurnActionScope::enable($turnContext);
\Synth\Managers\ContextManager\TurnPartyContext::prepare($turnContext);

// RECHAT PRE MANAGMENT



// Non-LLM request handling.
// We need to include this file asap. Most events are handled there.
// Log events are handled there to, which are the most called requests, and we want to exit as fast as possible for them.
// Most called event-only requests use gamedata.php; main.php keeps request and speech delivery handling fast.

Logger::phaseStart("processor_comm", [
    "type" => $gameRequest[0] ?? "",
]);
// The game events that need no model call, formerly processor/comm.php (managers/ListenerManager).
$MUST_END = \Synth\Managers\ListenerManager\TurnEvents::handle($turnContext);
Logger::phaseEnd("processor_comm", [
    "type" => $gameRequest[0] ?? "",
    "must_end" => !empty($MUST_END) ? 1 : 0,
], "info");


// Rechat pre-management: owned round, responder, round budget, random narration; returns the history filter
// (managers/Conversation).
$sqlfilter = \Synth\Managers\Conversation\TurnRechatPreparation::prepare($turnContext);

// The turn's runtime profile after rechat: default NPC profile, funcret actor, Narrator welcome and quest comment,
// then the early end of a turn that needs no model (managers/CharacterManager).
\Synth\Managers\CharacterManager\TurnRuntimePreparation::prepare($turnContext, $MUST_END);

error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

/**********************
 CONTEXT DATA BUILDING
***********************/

// Direct Narrator dialogue and the Narrator profile re-sync for a Narrator-scoped turn (managers/CharacterManager).
\Synth\Managers\CharacterManager\TurnNarratorScope::resync($turnContext);

error_log("*TRACE: ".__LINE__. " at ".__FILE__.": ".(microtime(true) - $startTime)."");

// The prompt texts, the prompt table, the command prompts and the action definitions (managers/PromptManager).
\Synth\Managers\PromptManager\TurnPrompts::build($turnContext, $currentNpcData);

error_log("*TRACE: ".__LINE__. " at ".__FILE__.": ".(microtime(true) - $startTime)."");

// A trainer NPC offers its training as an action (managers/ActionsManager).
\Synth\Managers\ActionsManager\TurnTrainingAction::offer($currentNpcData);

// The player reaction, random narration, bored and Narrator welcome cues (managers/PromptManager).
\Synth\Managers\PromptManager\TurnCueInjections::apply($turnContext);

// The model request (formerly processor/request.php), the combat bark limits and the safe stop (managers/PromptManager).
$request = \Synth\Managers\PromptManager\TurnRequestBuilder::build($turnContext, $momentum, $overrideParameters, $MUST_END);

// People, location and party caches, the audience scope and the event log row (managers/ContextManager).
\Synth\Managers\ContextManager\TurnPeopleScope::apply($turnContext);

// Check if this event has been disabled before either direct or model responses.
if (!empty(\Synth\Bootstrap::config('PROMPTS')[$gameRequest[0]]['extra']['dontuse'])) terminate();

if (!$synthAutoChat && synth_gift_menu_try_handoff($db, \Synth\Bootstrap::requestEvent()['json'] ?? [])) exit;

// Classify once after claimed input/history logging and the negotiated action
// catalog are ready, while the immutable capture can still pass its freshness
// checks. A clear follower command completes an action-only response before
// history, quest, memory or dialogue work; the verified result drives speech.
require_once __DIR__.'/managers/ActionsManager/Native/synth_jev_actions.php';
synth_jev_prepare_actions($db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $transcript ?? null);
Synth\Managers\ActionsManager\TwoStepActions::prepare(\Synth\Bootstrap::requestEvent()['json'] ?? [], $transcript ?? null);
if (synth_wait_try_jev_handoff($db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $transcript ?? null)) exit;

// Exact identification questions run after ordinary owned input/history logging.
// Normal NPC emission retains speech policy, history, TTS and cancellation; no model/action/rechat path follows.
$combatIdentification=synth_combat_identification_reply($db,\Synth\Bootstrap::requestEvent()['json'] ?? [],$transcript ?? null);
if ($combatIdentification!==null) {
    synth_protocol_assert_request_active();
    require $path.'processor/player_tts.php';
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $combatIdentification['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
    returnLines([$combatIdentification['text']],true,false);
    synth_protocol_assert_request_active();
    synth_protocol_ensure_response_started();
    synth_protocol_write_response_line('status',['code'=>'combat_identification_complete'],synth_protocol_next_line_suffix('status'));
    synth_emit_buffered_json_response();
    terminate();
}

// Companion reading aloud (managers/ReadingManager): a "read me <title>", "keep reading" or "stop reading" line to the addressed
// NPC. A passage is that NPC's ordinary speech (history, subtitles, voice) with no model call; it counts as read once emitted.
// "Stop reading" ends the reading and the turn goes on as usual, like every other line.
$companionReading=null;
if (!$synthAutoChat && !empty(\Synth\Bootstrap::claimedRequest())) {
    $readingEvent=\Synth\Bootstrap::requestEvent()['json'] ?? [];
    $companionReading=\Synth\Managers\ReadingManager\CompanionReading::reply($db,$readingEvent,
        static fn()=>synth_protocol_current_context($db,$readingEvent),$transcript ?? null,strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
}
if ($companionReading!==null) {
    synth_protocol_assert_request_active();
    require $path.'processor/player_tts.php';
    \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $companionReading['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
    returnLines($companionReading['lines'],true,false);
    synth_protocol_assert_request_active();
    ($companionReading['commit'])();
    synth_protocol_ensure_response_started();
    synth_protocol_write_response_line('status',['code'=>'companion_reading_passage'],synth_protocol_next_line_suffix('status'));
    synth_emit_buffered_json_response();
    terminate();
}

// One 60-second RPG window per native save/player owner (legacy requests remain global).
$rpgCommentEventMap = [
    'combatend'     => 'combat_end',
    'combatendmighty' => 'combat_end',
    'rpg_lvlup'     => 'levelup',
    'lockpicked'    => 'lockpick',
    'goodmorning'   => 'sleep',
    'location_changed' => 'location_changed',
    'quest_updated' => 'quest_updated',
];
$rpgCommentEventType = $gameRequest[0] === 'world_reaction'
    ? (\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['world_change']['kind'] ?? null)
    : ($rpgCommentEventMap[$gameRequest[0]] ?? null);

if (!empty($rpgCommentEventType)) {
    require_once $path.'managers/ActionsManager/Native/rpg_comment.php';
    try {
        $rpgAllowed = synthClaimRpgCommentCooldown(\Synth\Bootstrap::db(), \Synth\Bootstrap::requestEvent()['json'] ?? [], $rpgCommentEventType);
    } catch (Throwable $error) {
        Logger::warn('RPG comment skipped: cooldown ownership or claim unavailable.');
        terminate();
    }
    if (!$rpgAllowed) {
        $rpgWindow=synthRpgCommentCompanion(\Synth\Bootstrap::requestEvent()['json'] ?? [])?30:60;
        Logger::info("RPG comment {$rpgCommentEventType} skipped ({$rpgWindow}-second cooldown active)");
        terminate();
    }
}


// The turn's context: narrator stop, history window, world context, task, offered memory, mode and audience notes
// (managers/ContextManager). The values below are the ones the rest of the pipeline still reads.
$turnHistory = \Synth\Managers\ContextManager\TurnHistoryLoader::load($turnContext, $sqlfilter, $request);
$contextDataHistoric = $turnHistory->contextDataHistoric;
$contextDataWorld = $turnHistory->contextDataWorld;
$memoryInjectionCtx = $turnHistory->memoryInjectionCtx;


// Rechat action catalog, action enforcement and Rolemaster state (managers/ActionsManager).
\Synth\Managers\ActionsManager\TurnActionCatalogFilter::apply($turnContext, $currentNpcData);


// audit_log(__FILE__." [MINIME]  ".__LINE__);

error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

// World Knowledge articles for the turn, when WORLDKNOWLEDGE_INFINIUM is on (managers/WorldKnowledgeManager).
\Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::run($turnContext);

error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

// The offered memory row, Narrator visibility, short-term memory, compact history, world context and the owned rechat
// chain (managers/ContextManager).
$turnCompactHistory = \Synth\Managers\ContextManager\TurnHistoryCompaction::apply($turnContext, $contextDataHistoric,
    $contextDataWorld, $memoryInjectionCtx);
$contextDataFull = $turnCompactHistory->contextDataFull;
$compactHistoryBlock = $turnCompactHistory->compactHistoryBlock;
// The speaker's relationships into SYNTH_PERS and the #REL: instructions (managers/Relationships).
\Synth\Managers\Relationships\TurnRelationshipContext::run($turnContext);

// audit_log(__FILE__." [WORLDKNOWLEDGE]  ".__LINE__);

// Player bio/appearance is surfaced through the nearby actors section.


// The system prompt (managers/PromptManager), which the call building reads.
$turnSystemPrompt = \Synth\Managers\PromptManager\TurnPromptBuilder::build($turnContext, $compactHistoryBlock);

/**********************
CALL BUILDING
***********************/
// The model call's messages, with a funcret follow-up's tool call and result (formerly processor/funcret.php)
// (managers/DialogueManager).
$contextData = \Synth\Managers\DialogueManager\TurnCallBuilder::build($turnContext, $turnSystemPrompt, $contextDataFull,
    $memoryInjectionCtx, $request, $LAST_ROLE);

//returnLines(["Mmm..let me think"]);

// The AVOID_LLM_CALL stop, the diary request, then the model call and its retry (managers/DialogueManager).
\Synth\Managers\DialogueManager\TurnModelCall::run($turnContext, $talkedSoFar, $alreadysent);

// Relationship evaluation must see the complete turn. Run it only after the
// stream and any retry have finished, but before the JSON response closes.
synth_protocol_assert_request_active();
\Synth\Managers\Relationships\TurnRelationshipEvaluation::run($turnContext, $currentNpcData);


// Outcome bookkeeping after the model call (managers/DialogueManager).
\Synth\Managers\DialogueManager\TurnResponse::recordOutcome($turnContext, $talkedSoFar, $alreadysent, $receivedData, $ERROR_TRIGGERED,
    $player_rewrite_speech);



synth_buffer_response_close();


if (php_sapi_name()=="cli" && !getenv('PHPUNIT_TEST')) {
    echo PHP_EOL;
    file_put_contents("log/debug_comm_".basename(__FILE__).".log", print_r(\Synth\Bootstrap::config("DEBUG_DATA"), true));


}


// POST PROCESS TASKS
// MAIN lock release, JSON emit, private thought, client close and deferred TTS (managers/DialogueManager).
$synthResponseEmittedBeforePostrequest = \Synth\Managers\DialogueManager\TurnResponse::emit($turnContext);

// Topic, post-reply memory search and scene classifier, formerly processor/postrequest.php (managers/MemoryManager).
\Synth\Managers\MemoryManager\TurnPostRequest::run($turnContext, $synthResponseEmittedBeforePostrequest, $memoryInjectionCtx);

Logger::phaseEnd("turn", [
    "status" => "complete",
    "type" => $gameRequest[0] ?? "",
    "lines" => count(\Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_LINES") ?? []),
    "files_generated" => count(\Synth\Bootstrap::config("TRACK")["FILES_GENERATED"] ?? []),
], "info");


?>

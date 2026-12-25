<?php

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once __DIR__.'/synth_jev_actions.php';

// Functions to be provided to OpenAI
$startTime=\Synth\Bootstrap::config("startTime") ?? microtime(true);

if (!function_exists('synthTraceFunctionsIncludePhase')) {
    function synthTraceFunctionsIncludePhase($line, $label, $startTime)
    {
        // error_log("TRACE:\t{$line}\t".__FILE__.":\t".(microtime(true) - $startTime)."\t{$label}");
    }
}

\Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'functions', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

// The 45 built-in action codes, in prompt order: a read of the action registry (managers/ActionsManager).
function synthCanonicalActionCodes()
{
    return \Synth\Managers\ActionsManager\ActionRegistry::codes();
}

function synthCanonicalActionCodeSet()
{
    static $set = null;
    if ($set === null) {
        $set = array_fill_keys(synthCanonicalActionCodes(), true);
    }
    return $set;
}

function synthNormalizeActionCodeName($codeName)
{
    $codeName = trim(strval($codeName));
    $aliases = [
        'ReadQuestJournal' => 'ReadQuests',
        'TradeItems' => 'OpenInventory',
        'ExchangeItems' => 'OpenInventory',
        'AcceptGift' => 'OpenInventory',
        'StopFollow' => 'StopFollowing',
        'DismissFollower' => 'StopFollowing',
        'LeaveParty' => 'StopFollowing',
        'perform_song' => 'PerformSong',
    ];
    return $aliases[$codeName] ?? $codeName;
}

function synthFilterCanonicalActionCodeList($codes)
{
    $filtered = [];
    $allowed = synthCanonicalActionCodeSet();
    foreach ((array) $codes as $codeName) {
        $normalizedCodeName = synthNormalizeActionCodeName($codeName);
        if (isset($allowed[$normalizedCodeName])) {
            $filtered[$normalizedCodeName] = $normalizedCodeName;
        }
    }
    return array_values($filtered);
}

function synthFilterCanonicalActionMap($map)
{
    $filtered = [];
    $allowed = synthCanonicalActionCodeSet();
    foreach ((array) $map as $codeName => $value) {
        $normalizedCodeName = synthNormalizeActionCodeName($codeName);
        if (isset($allowed[$normalizedCodeName]) && ($codeName === $normalizedCodeName || !isset($filtered[$normalizedCodeName]))) {
            $filtered[$normalizedCodeName] = $value;
        }
    }
    return $filtered;
}

$ENABLED_FUNCTIONS_LOCAL = synthCanonicalActionCodes();

\Synth\Bootstrap::set('ENABLED_FUNCTIONS', $ENABLED_FUNCTIONS_LOCAL);

synthTraceFunctionsIncludePhase(__LINE__, 'enabled_functions_initialized', $startTime);

// Ensure PLAYER_NAME is defined before use in string templates below.
// Prefer database (conf_opts) value; fallback to existing global or 'Player'.
if (!\Synth\Bootstrap::has('PLAYER_NAME') || \Synth\Bootstrap::config("PLAYER_NAME") === '') {
    $safePlayerName = 'Player';
    try {
        $rootPath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        synthTraceFunctionsIncludePhase(__LINE__, 'player_name_bootstrap_require_start', $startTime);
        require_once $rootPath . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php";
        synthTraceFunctionsIncludePhase(__LINE__, 'player_name_bootstrap_require_done', $startTime);
        synthTraceFunctionsIncludePhase(__LINE__, 'player_name_bootstrap_run_start', $startTime);
        synthRuntimeBootstrapIfNeeded($rootPath, [
            'run_db_updates' => false,
            'load_general_settings' => false,
            'load_stt_connector' => false,
            'load_player_name' => true,
        ]);
        synthTraceFunctionsIncludePhase(__LINE__, 'player_name_bootstrap_run_done', $startTime);
        if (\Synth\Bootstrap::has('PLAYER_NAME') && \Synth\Bootstrap::config("PLAYER_NAME") !== '') {
            $safePlayerName = (string)\Synth\Bootstrap::config("PLAYER_NAME");
        }
    } catch (Throwable $_) {
        // ignore and use fallback
    }
    \Synth\Bootstrap::set('PLAYER_NAME', $safePlayerName);
}

synthTraceFunctionsIncludePhase(__LINE__, 'player_name_ready', $startTime);

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "core" . DIRECTORY_SEPARATOR . "action_catalog.php";

synthTraceFunctionsIncludePhase(__LINE__, 'action_catalog_required', $startTime);

function decodeFunctionExecutionParameterPayload($parameter)
{
    if (is_array($parameter)) {
        return $parameter;
    }

    $text = trim(strval($parameter));
    if ($text === '' || $text[0] !== '{') {
        return null;
    }

    $decoded = json_decode($text, true);
    return is_array($decoded) ? $decoded : null;
}

function buildTravelExecutionParameter($parameter, $amount)
{
    $payload = decodeFunctionExecutionParameterPayload($parameter);
    if (!is_array($payload)) {
        $payload = [];
    }

    if (!isset($payload["target"]) || trim(strval($payload["target"])) === "") {
        $payload["target"] = is_array($parameter) ? "" : trim(strval($parameter));
    }

    $payload["amount"] = intval($amount);

    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function synthFormatActionFormIdHex($formId)
{
    if (is_int($formId) || is_float($formId)) {
        return sprintf('0x%08X', intval($formId) & 0xFFFFFFFF);
    }

    $text = trim(strval($formId));
    if ($text === '') {
        return '';
    }

    if (preg_match('/^0x([0-9a-f]+)$/i', $text, $matches)) {
        return '0x' . strtoupper(str_pad(substr($matches[1], -8), 8, '0', STR_PAD_LEFT));
    }

    if (preg_match('/^[0-9a-f]{8}$/i', $text)) {
        return '0x' . strtoupper($text);
    }

    if (preg_match('/^\d+$/', $text)) {
        return sprintf('0x%08X', intval($text) & 0xFFFFFFFF);
    }

    $hex = preg_replace('/[^0-9a-f]/i', '', $text) ?? '';
    if ($hex === '') {
        return '';
    }

    return '0x' . strtoupper(str_pad(substr($hex, -8), 8, '0', STR_PAD_LEFT));
}

function synthCompactLocationSearchText($value)
{
    return strtolower(preg_replace('/[^a-z0-9]+/i', '', strval($value)) ?? '');
}

function synthResolveLocationForTravelAction($destinationName)
{
    $destinationName = trim(str_replace('@', ' ', strval($destinationName)));
    if ($destinationName === '' || !\Synth\Bootstrap::has('db')) {
        return null;
    }

    $db = \Synth\Bootstrap::db();
    try {
        $row = \Synth\Core\DbManager\Dao\LocationLegacyDao::current($db)->bestMatch($destinationName);
    } catch (Throwable $e) {
        Logger::warn("TravelTo location lookup failed: " . $e->getMessage());
        return null;
    }

    if (!is_array($row) || !isset($row["formid"])) {
        return null;
    }

    $resolvedName = trim(strval($row["name"] ?? ''));
    $worldspace = trim(strval($row["worldspace"] ?? ''));
    $similarity = floatval($row["sim"] ?? 0);
    $destinationCompact = synthCompactLocationSearchText($destinationName);
    $nameCompact = synthCompactLocationSearchText($resolvedName);
    $worldspaceCompact = synthCompactLocationSearchText($worldspace);
    $compactMatch = $destinationCompact !== '' && (
        ($nameCompact !== '' && (strpos($nameCompact, $destinationCompact) !== false || strpos($destinationCompact, $nameCompact) !== false)) ||
        ($worldspaceCompact !== '' && (strpos($worldspaceCompact, $destinationCompact) !== false || strpos($destinationCompact, $worldspaceCompact) !== false))
    );
    $exactRank = intval($row["exact_rank"] ?? 0);
    if ($exactRank <= 0 && !$compactMatch && $similarity < 0.12) {
        return null;
    }

    $formIdHex = synthFormatActionFormIdHex($row["formid"]);
    if ($formIdHex === '') {
        return null;
    }

    return [
        'name' => $resolvedName !== '' ? $resolvedName : $destinationName,
        'worldspace' => $worldspace,
        'formid' => intval($row["formid"]),
        'formid_hex' => $formIdHex,
        'similarity' => $similarity,
    ];
}

function synthBuildTravelToActionPayload($destinationName, $existingPayload = null)
{
    $payload = is_array($existingPayload) ? $existingPayload : [];
    $destinationName = trim(str_replace('@', ' ', strval($destinationName)));

    if ($destinationName === '') {
        $destinationName = trim(strval($payload["location"] ?? ($payload["target"] ?? '')));
    }

    if ($destinationName === '') {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    $payload["location"] = trim(strval($payload["location"] ?? '')) !== ''
        ? trim(strval($payload["location"]))
        : $destinationName;
    $payload["target"] = trim(strval($payload["target"] ?? '')) !== ''
        ? trim(strval($payload["target"]))
        : $destinationName;

    $resolvedLocation = synthResolveLocationForTravelAction($destinationName);
    // TravelTo starts anywhere (outdoors, interiors, walled settlements) and replaces active companion orders.
    $payload["anywhere"] = true;
    $payload["replaces_active_order"] = true;

    if (is_array($resolvedLocation)) {
        $payload["location"] = $resolvedLocation["name"];
        $payload["target"] = $resolvedLocation["name"];
        $payload["target_refid"] = $resolvedLocation["formid_hex"];
        $payload["target_formid"] = $resolvedLocation["formid_hex"];
        Logger::info("TravelTo resolved location" . Logger::formatContext([
            "requested" => $destinationName,
            "resolved" => $resolvedLocation["name"],
            "formid" => $resolvedLocation["formid_hex"],
            "similarity" => $resolvedLocation["similarity"],
        ]));
    } else {
        Logger::debug("TravelTo location left unresolved" . Logger::formatContext([
            "requested" => $destinationName,
        ]));
    }

    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function synthEnrichTravelToExecutionContext(&$executionContext)
{
    $functionCodeName = trim(strval($executionContext["function_code_name"] ?? ""));
    if ($functionCodeName !== "TravelTo") {
        return;
    }

    $parameterValue = $executionContext["parameter_value"] ?? [];
    $payload = decodeFunctionExecutionParameterPayload($parameterValue);
    if (!is_array($payload)) {
        $payload = decodeFunctionExecutionParameterPayload($executionContext["parameter_string"] ?? '');
    }
    if (!is_array($payload)) {
        $payload = [];
    }

    $destinationName = trim(strval($payload["location"] ?? ($payload["target"] ?? '')));
    if ($destinationName === '' && !is_array($parameterValue)) {
        $destinationName = trim(strval($parameterValue));
    }
    if ($destinationName === '') {
        $destinationName = trim(strval($executionContext["parameter_string"] ?? ''));
    }

    $executionContext["parameter_string"] = synthBuildTravelToActionPayload($destinationName, $payload);
    $executionContext["parameter_value"] = decodeFunctionExecutionParameterPayload($executionContext["parameter_string"]) ?? $payload;
    $executionContext["parameter_is_empty"] = functionExecutionParameterValueIsEmpty($executionContext["parameter_value"]);
}

function buildConfiguredActionParameterFromMetadata($functionCodeName, $parameter)
{
    if (!function_exists('synthGetActionCatalogRow') || !function_exists('synthActionCatalogResolveTemplateValue')) {
        return null;
    }

    $row = synthGetActionCatalogRow($functionCodeName);
    if (!is_array($row)) {
        return null;
    }

    $metadata = synthActionCatalogDecodeJson($row['metadata'] ?? [], []);
    $parameterTemplate = $metadata['parameter_template'] ?? null;
    if ($parameterTemplate === null || $parameterTemplate === '') {
        return null;
    }

    $parameterData = decodeFunctionExecutionParameterPayload($parameter);
    if (!is_array($parameterData)) {
        $parameterData = [];
    }

    $parameterTarget = strval($parameterData['target'] ?? (is_array($parameter) ? '' : trim(strval($parameter))));
    $context = [
        'action_name' => $functionCodeName,
        'parameter_raw' => is_array($parameter)
            ? json_encode($parameter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : strval($parameter),
        'parameter_target' => $parameterTarget,
        'parameters' => $parameterData,
        'config' => function_exists('synthActionCatalogGetResolvedCustomConfig')
            ? synthActionCatalogGetResolvedCustomConfig($functionCodeName, $row)
            : [],
    ];

    $resolved = synthActionCatalogResolveTemplateValue($parameterTemplate, $context);
    if (is_array($resolved)) {
        return json_encode($resolved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    if ($resolved === null) {
        return '';
    }

    return is_string($resolved)
        ? $resolved
        : json_encode($resolved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function synthExtractActionArgumentTargetValue($arguments)
{
    if (!is_array($arguments)) {
        return trim(strval($arguments));
    }

    foreach (['target', 'item', 'amount'] as $preferredKey) {
        if (array_key_exists($preferredKey, $arguments)) {
            $value = $arguments[$preferredKey];
            if (is_scalar($value) || $value === null) {
                return trim(strval($value));
            }
        }
    }

    $firstValue = reset($arguments);
    if (is_scalar($firstValue) || $firstValue === null) {
        return trim(strval($firstValue));
    }

    return '';
}

// The built-in actions are declared once, in managers/ActionsManager/ActionDefinitions.php. These maps and the
// function list keep their keys (code names) and their old shape; the catalog rows merged below replace the text with
// any Action Editor edit.
$F_DESCRIPTIONS_LOCAL = [];
$F_RETURNMESSAGES_LOCAL = [];
$F_NAMES_LOCAL = [];
foreach (\Synth\Managers\ActionsManager\ActionRegistry::declarations() as $synthActionDeclaration) {
    $F_DESCRIPTIONS_LOCAL[$synthActionDeclaration->code] = $synthActionDeclaration->description;
    $F_RETURNMESSAGES_LOCAL[$synthActionDeclaration->code] = $synthActionDeclaration->returnMessage;
    $F_NAMES_LOCAL[$synthActionDeclaration->code] = $synthActionDeclaration->promptName;
}
unset($synthActionDeclaration);

// Action display names. Plugin commands must always resolve back to canonical code names.
if (function_exists('synthNormalizeActionCatalogDisplayActionName')) {
    foreach ($F_NAMES_LOCAL as $functionCode => $functionName) {
        $F_NAMES_LOCAL[$functionCode] = synthNormalizeActionCatalogDisplayActionName($functionName);
    }
}

\Synth\Bootstrap::set('F_DESCRIPTIONS', synthFilterCanonicalActionMap($F_DESCRIPTIONS_LOCAL));
\Synth\Bootstrap::set('F_RETURNMESSAGES', synthFilterCanonicalActionMap($F_RETURNMESSAGES_LOCAL));
\Synth\Bootstrap::set('F_NAMES', synthFilterCanonicalActionMap($F_NAMES_LOCAL));
\Synth\Bootstrap::set('F_DESCRIPTIONS_BASE', $F_DESCRIPTIONS_LOCAL);
\Synth\Bootstrap::set('F_RETURNMESSAGES_BASE', $F_RETURNMESSAGES_LOCAL);


synthTraceFunctionsIncludePhase(__LINE__, 'function_catalog_build_start', $startTime);

// The visible targets a request found (PromptManager\TurnPrompts) still narrow MoveTo and Inspect, as before.
$synthRuntimeTargetEnums = [
    'MoveTo' => \Synth\Bootstrap::has('FUNCTION_PARM_MOVETO') ? \Synth\Bootstrap::config('FUNCTION_PARM_MOVETO') : [],
    'Inspect' => \Synth\Bootstrap::has('FUNCTION_PARM_INSPECT') ? \Synth\Bootstrap::config('FUNCTION_PARM_INSPECT') : [],
];
$synthFunctionEntries = [];
foreach (\Synth\Managers\ActionsManager\ActionRegistry::declarations() as $synthActionDeclaration) {
    $synthParameters = $synthActionDeclaration->parameters;
    if (isset($synthRuntimeTargetEnums[$synthActionDeclaration->code], $synthParameters['properties']['target'])) {
        $synthParameters['properties']['target']['enum'] = is_array($synthRuntimeTargetEnums[$synthActionDeclaration->code])
            ? $synthRuntimeTargetEnums[$synthActionDeclaration->code] : [];
    }
    // Set_Schedule offers its one-time meeting only while NPC_MEETINGS_ENABLED is on (NpcTaskManager).
    if ($synthActionDeclaration->code === 'SetSchedule') {
        $synthParameters = \Synth\Managers\NpcTaskManager\NpcSchedules::offeredParameters($synthParameters);
    }
    if (($synthParameters['properties'] ?? null) === []) {
        $synthParameters['properties'] = (object) [];
    }
    $synthFunctionEntries[] = [
        'name' => $F_NAMES_LOCAL[$synthActionDeclaration->code],
        'description' => $F_DESCRIPTIONS_LOCAL[$synthActionDeclaration->code],
        'parameters' => $synthParameters,
    ];
}
\Synth\Bootstrap::set('FUNCTIONS', $synthFunctionEntries);
unset($synthActionDeclaration, $synthParameters, $synthFunctionEntries, $synthRuntimeTargetEnums);

synthTraceFunctionsIncludePhase(__LINE__, 'function_catalog_build_done', $startTime);

\Synth\Bootstrap::set('F_DESCRIPTIONS', synthFilterCanonicalActionMap($F_DESCRIPTIONS_LOCAL));
\Synth\Bootstrap::set('F_RETURNMESSAGES', synthFilterCanonicalActionMap($F_RETURNMESSAGES_LOCAL));
\Synth\Bootstrap::set('F_NAMES', synthFilterCanonicalActionMap($F_NAMES_LOCAL));
// Converts a server action code to the exact capability the connected native runtime advertised.
function synthActionCapabilityForCode(string $codeName): string
{
    $declaration = \Synth\Managers\ActionsManager\ActionRegistry::find($codeName);
    if ($declaration !== null) {
        return $declaration->capability;
    }
    if ($codeName === 'Inspect') {
        return 'action.inspect_actor';
    }
    $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $codeName));
    return 'action.' . $snake;
}

// The names of the settlements the player owns in this turn's context, when the flat game offers Send_To_Settlement.
function synthSendToSettlementNames(array $event): array
{
    $db = \Synth\Bootstrap::db();
    if (!\Synth\Managers\WorldManager\SettlementContext::actionSupported($event) || !is_object($db)
        || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true) || !function_exists('synth_protocol_current_context')) return [];
    $context = synth_protocol_current_context($db, $event);
    return \Synth\Managers\WorldManager\SettlementContext::names(is_array($context['payload'] ?? null) ? $context['payload'] : null);
}

// Apply the same native capability boundary before and after database catalog merging.
function synthActionCodeIsNegotiated(string $codeName): bool
{
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if ($codeName === 'ReadBook') {
        // The server reads it aloud (ReadingManager\ReadBookAction), so it needs a v2 game that reports reads or note shares.
        $capabilities = \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? [];
        return ($event['protocol_version'] ?? 1) === 2 && is_array($capabilities)
            && (in_array('context.reading_events', $capabilities, true) || in_array('note.share.v1', $capabilities, true));
    }
    // The NPC's own tasks, places and routine are server actions (NpcTaskManager); Go_To_Place also needs a remembered place.
    if (in_array($codeName, \Synth\Managers\NpcTaskManager\NpcTaskActions::CODES, true)) {
        return \Synth\Managers\NpcTaskManager\NpcTaskActions::offered($codeName);
    }
    if ($codeName === 'GoToPlace' && !\Synth\Managers\NpcTaskManager\NpcTaskActions::offered($codeName)) return false;
    // Send_To_Settlement: flat v2 player lines only, while the game reported at least one settlement the player owns.
    if ($codeName === \Synth\Managers\WorldManager\SettlementContext::CODE) {
        return synthSendToSettlementNames($event) !== [];
    }
    if ($codeName==='ReleaseWait' || ($codeName==='WaitHere' && ($event['protocol_version'] ?? 1)===2)) {
        require_once __DIR__.'/synth_wait_actions.php';
        if (!synth_wait_action_supported($event,$codeName)) return false;
    }
    if ($codeName==='Attack' && ($event['protocol_version'] ?? 1)===2) {
        require_once __DIR__.'/synth_attack_actions.php';
        if (!synth_attack_supported($event)) return false;
    }
    if (($event['protocol_version'] ?? 1)===2 && in_array($codeName,['FollowPlayer','StopFollowing','TakeASeat','SetPace','EnterPowerArmor','ExitPowerArmor'],true)) {
        if (!\Synth\Managers\ActionsManager\CompanionOrders::supported($event,$codeName)) return false;
    }
    if ($codeName===\Synth\Managers\ActionsManager\FollowActorOrder::CODE && ($event['protocol_version'] ?? 1)===2
        && !\Synth\Managers\ActionsManager\FollowActorOrder::supported($event)) return false;
    if ($codeName===\Synth\Managers\ActionsManager\GoThroughAction::CODE) {
        return \Synth\Managers\ActionsManager\GoThroughAction::supported($event)
            && \Synth\Managers\ActionsManager\GoThroughAction::candidates($event) !== [];
    }
    if ($codeName==='TravelTo' && !\Synth\Managers\ActionsManager\TurnActionScope::travelToAllowed($event)) {
        return false;
    }
    // Use PipVision: owned flat player lines only, while ACTION_USE_PIPVISION is on and a vision connector is set.
    if ($codeName === 'UsePipVision' && !\Synth\Managers\ActionsManager\UsePipVision::offered($event)) return false;
    // PerformSong: server-owned action negotiated via music.performance.v1, live performer_role, MUSIC_CONNECTOR_ID > 0, and Option B eligibility.
    if ($codeName === \Synth\Managers\ActionsManager\PerformSongAction::ACTION) {
        if (function_exists('synth_protocol_response_is_narrator') && \synth_protocol_response_is_narrator()) {
            return false;
        }
        $npcRow = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
        return \Synth\Managers\ActionsManager\PerformSongAction::offeredForTurn($event, is_array($npcRow) ? $npcRow : null);
    }
    // Take Held Item: owned flat player lines only, while the captured scene holds exactly one item the player holds.
    if ($codeName === \Synth\Managers\ActionsManager\TakeHeldItem::CODE
        && !\Synth\Managers\ActionsManager\TakeHeldItem::offered(\Synth\Bootstrap::db() ?? null, $event)) return false;
    // Interact Recipe: described wheel actions only, while a recipe is switched on.
    if ($codeName === \Synth\Managers\ActionsManager\InteractRecipe::CODE
        && !\Synth\Managers\ActionsManager\InteractRecipe::offered(\Synth\Bootstrap::db() ?? null, $event)) return false;
    if ($codeName==='ReadQuests' && !synth_protocol_player_journal_action_allowed()) return false;
    if (($event['protocol_version'] ?? 1)===2 && ($event['type'] ?? '')==='trigger'
        && ($event['payload']['kind'] ?? '')==='rechat' && !synth_rechat_action_code_allowed($codeName)) return false;
    if ($codeName === 'Consume' && ($event['protocol_version'] ?? 1) === 2
        && (!function_exists('synth_protocol_supports_consumption') || !synth_protocol_supports_consumption($event))) return false;
    if ($codeName==='OpenInventory' && ($event['protocol_version'] ?? 1)===2
        && (!function_exists('synth_gift_menu_request_allowed') || !synth_gift_menu_request_allowed($event,\Synth\Bootstrap::db() ?? null))) return false;
    if ($codeName === 'TakeItemFromPlayer'
        && (!function_exists('synth_player_item_request_allowed') || !synth_player_item_request_allowed($event,\Synth\Bootstrap::db() ?? null))) return false;
    if ($codeName === 'Barter') {
        if (!function_exists('synth_protocol_supports_transfer') || !\Synth\Managers\ActionsManager\TradeOffer::requestAllowed($event)) return false;
    }
    if ($codeName === 'GiveItemTo'
        && (!function_exists('synth_protocol_supports_transfer') || !synth_protocol_supports_transfer($event))) return false;
    if ($codeName === 'GiveCapsTo' && ($event['protocol_version'] ?? 1) === 2
        && (!function_exists('synth_protocol_supports_caps_transfer') || !synth_protocol_supports_caps_transfer($event))) return false;
    if ($codeName === 'TakeCapsFromPlayer' && ($event['protocol_version'] ?? 1) === 2
        && (!function_exists('synth_protocol_supports_player_caps') || !synth_protocol_supports_player_caps($event))) return false;
    $capabilities = is_array(\Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CLIENT_CAPABILITIES')
        : [];
    return $capabilities === []
        ? getenv('PHPUNIT_TEST') !== false
        : in_array(synthActionCapabilityForCode($codeName), $capabilities, true);
}

\Synth\Bootstrap::set('FUNCTIONS', array_values(array_filter(\Synth\Bootstrap::config("FUNCTIONS"), function ($functionEntry) {
    $codeName = getFunctionCodeName($functionEntry["name"] ?? "");
    $codeName = $codeName === false ? false : synthNormalizeActionCodeName($codeName);
    if ($codeName === false || !isset(synthCanonicalActionCodeSet()[$codeName])) {
        return false;
    }
    return synthActionCodeIsNegotiated($codeName);
})));

// Maintain the base registry even when this context negotiates no actions.
\Synth\Bootstrap::set('BASE_FUNCTIONS', \Synth\Bootstrap::config('BASE_FUNCTIONS') ?? ([]));
foreach (\Synth\Bootstrap::config("FUNCTIONS") as $n => $functionEntry) {
    \Synth\Bootstrap::setAt('BASE_FUNCTIONS', synthNormalizeActionCodeName(getFunctionCodeName($functionEntry["name"])), \Synth\Bootstrap::config("FUNCTIONS")[$n]);
}
$SYNTH_BASE_FUNCTIONS_LOCAL = \Synth\Bootstrap::config("BASE_FUNCTIONS");
\Synth\Bootstrap::set('SYNTH_BASE_FUNCTIONS_FALLBACK', \Synth\Bootstrap::config("BASE_FUNCTIONS"));

synthTraceFunctionsIncludePhase(__LINE__, 'base_functions_indexed', $startTime);

function getFunctionNameAliases()
{
    static $cachedAliases = null;
    if (is_array($cachedAliases)) {
        return $cachedAliases;
    }

    $playerName = strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? "Player");

    $aliases = [
        'ExchangeItems' => 'OpenInventory',
        'ListInventory' => 'CheckInventory',
        'TradeItems' => 'OpenInventory',
        'AcceptGift' => 'OpenInventory',
        "TakeMoneyFrom{$playerName}" => 'TakeCapsFromPlayer',
        'ReadQuestJournal' => 'ReadQuests',
        "JoinTo{$playerName}Squad" => 'MakeFollower',
        "StopFollowing{$playerName}" => 'StopFollowing',
        "Stop_Following_{$playerName}" => 'StopFollowing',
        "StopFollow{$playerName}" => 'StopFollowing',
        'StopFollowingPlayer' => 'StopFollowing',
        'StopFollowingMe' => 'StopFollowing',
        'DismissFollower' => 'StopFollowing',
        'LeaveParty' => 'StopFollowing',
    ];

    if (function_exists('synthNormalizeActionCatalogDisplayActionName')) {
        foreach ($aliases as $displayActionName => $codeName) {
            $normalizedDisplayActionName = synthNormalizeActionCatalogDisplayActionName($displayActionName);
            if ($normalizedDisplayActionName !== '' && !isset($aliases[$normalizedDisplayActionName])) {
                $aliases[$normalizedDisplayActionName] = $codeName;
            }
        }
    }

    $cachedAliases = $aliases;
    return $cachedAliases;
}

function getFunctionCodeName($key)
{
    $key = strval($key);
    static $resolvedCodeNames = [];

    if (array_key_exists($key, $resolvedCodeNames)) {
        return $resolvedCodeNames[$key];
    }

    if (!\Synth\Bootstrap::has('F_NAMES') || !is_array(\Synth\Bootstrap::config("F_NAMES"))) {
        return $resolvedCodeNames[$key] = false;
    }

    if (isset(\Synth\Bootstrap::config('F_NAMES')[$key])) {
        return $resolvedCodeNames[$key] = $key;
    }

    if (\Synth\Bootstrap::has('SYNTH_ACTION_NAME_PREFERRED_CODE') && is_array(\Synth\Bootstrap::config("SYNTH_ACTION_NAME_PREFERRED_CODE"))) {
        $preferredCode = \Synth\Bootstrap::config("SYNTH_ACTION_NAME_PREFERRED_CODE")[$key] ?? false;
        if ($preferredCode !== false) {
            return $resolvedCodeNames[$key] = $preferredCode;
        }
    }

    $keysToTry = [$key];
    if (function_exists('synthNormalizeActionCatalogDisplayActionName')) {
        $normalizedKey = synthNormalizeActionCatalogDisplayActionName($key);
        if ($normalizedKey !== '' && !in_array($normalizedKey, $keysToTry, true)) {
            $keysToTry[] = $normalizedKey;
        }
    }

    foreach ($keysToTry as $candidateKey) {
        if (\Synth\Bootstrap::has('SYNTH_ACTION_NAME_PREFERRED_CODE') && is_array(\Synth\Bootstrap::config("SYNTH_ACTION_NAME_PREFERRED_CODE"))) {
            $preferredCode = \Synth\Bootstrap::config("SYNTH_ACTION_NAME_PREFERRED_CODE")[$candidateKey] ?? false;
            if ($preferredCode !== false) {
                return $resolvedCodeNames[$key] = $preferredCode;
            }
        }

        $matchingCodes = [];
        foreach (\Synth\Bootstrap::config("F_NAMES") as $functionCode => $functionName) {
            if ($functionName === $candidateKey) {
                $matchingCodes[] = $functionCode;
            }
        }

        if (count($matchingCodes) === 1) {
            return $resolvedCodeNames[$key] = $matchingCodes[0];
        }

        if (count($matchingCodes) > 1) {
            foreach ($matchingCodes as $matchingCode) {
                if (function_exists('synthGetActionCatalogRow')) {
                    $row = synthGetActionCatalogRow($matchingCode);
                    if (is_array($row) && synthActionCatalogRowIsAvailableInCurrentMode($row) && !empty(($row['metadata'] ?? [])['builtin']) === false) {
                        return $resolvedCodeNames[$key] = $matchingCode;
                    }
                }
            }

            return $resolvedCodeNames[$key] = $matchingCodes[0];
        }
    }

    $aliases = getFunctionNameAliases();
    if (isset($aliases[$key])) {
        return $resolvedCodeNames[$key] = $aliases[$key];
    }

    if (function_exists('synthResolveActionCatalogCodeName')) {
        $catalogCodeName = synthResolveActionCatalogCodeName($key, true);
        if ($catalogCodeName !== false) {
            return $resolvedCodeNames[$key] = $catalogCodeName;
        }

        $catalogCodeName = synthResolveActionCatalogCodeName($key, false);
        if ($catalogCodeName !== false) {
            return $resolvedCodeNames[$key] = $catalogCodeName;
        }
    }

    return $resolvedCodeNames[$key] = false;
}

function synthBuildActionPromptTemplateContext($rowOrCode = null, array $extraContext = [])
{
    $row = null;
    $codeName = '';

    if (is_array($rowOrCode)) {
        $row = $rowOrCode;
        $codeName = trim(strval($row['code_name'] ?? ''));
    } else {
        $codeName = trim(strval($rowOrCode ?? ''));
        if ($codeName !== '' && function_exists('synthGetActionCatalogRow')) {
            $row = synthGetActionCatalogRow($codeName);
        }
    }

    if ($codeName === '' && is_array($row)) {
        $codeName = trim(strval($row['code_name'] ?? ''));
    }

    $context = [
        'code_name' => $codeName,
        'synth_name' => strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? 'NPC'),
        'player_name' => strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'),
        'config' => [],
    ];

    if ($codeName !== '' && function_exists('synthActionCatalogGetResolvedCustomConfig')) {
        $context['config'] = synthActionCatalogGetResolvedCustomConfig($codeName, $row);
    }

    if (count($extraContext) > 0) {
        $context = array_replace_recursive($context, $extraContext);
    }

    return $context;
}

function synthFormatReturnMessageTemplate($codeName, $primaryArgument = '', array $extraReplacements = [])
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return '';
    }

    $actionRow = function_exists('synthGetActionCatalogRow')
        ? synthGetActionCatalogRow($codeName)
        : null;

    $template = '';
    if (is_array($actionRow)) {
        $template = strval($actionRow['return_message'] ?? '');
    }
    if ($template === '' && isset(\Synth\Bootstrap::config('F_RETURNMESSAGES')[$codeName])) {
        $template = strval(\Synth\Bootstrap::config("F_RETURNMESSAGES")[$codeName] ?? '');
    }
    if ($template === '') {
        return '';
    }

    $argumentData = [];
    if (is_array($primaryArgument)) {
        $argumentData = $primaryArgument;
        $primaryArgument = trim(strval($argumentData['target'] ?? ''));
        if ($primaryArgument === '') {
            $primaryArgument = synthExtractActionArgumentTargetValue($argumentData);
        }
    } else {
        $primaryArgument = is_scalar($primaryArgument) || $primaryArgument === null
            ? strval($primaryArgument ?? '')
            : '';
    }

    $itemDisplayValue = synthFormatActionDisplayItemValue(trim(strval($argumentData['item'] ?? ($argumentData['location'] ?? ''))));

    // This legacy template's TARGET slot means amount, while the native arguments retain the canonical player target.
    if ($codeName==='TakeCapsFromPlayer' && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2
        && array_key_exists('amount',$argumentData)) $primaryArgument=strval($argumentData['amount']);

    $replacements = [
        '#TARGET#' => $primaryArgument,
        '#ITEM#' => $itemDisplayValue,
        '#AMOUNT#' => trim(strval($argumentData['amount'] ?? '')),
        '#LOCATION#' => synthFormatActionDisplayItemValue(trim(strval($argumentData['location'] ?? ($argumentData['item'] ?? '')))),
        '#SYNTH_NAME#' => strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? 'NPC'),
        '#PLAYER_NAME#' => strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'),
    ];

    foreach ($extraReplacements as $key => $value) {
        $replacements[strval($key)] = is_scalar($value) || $value === null ? strval($value ?? '') : '';
    }

    $rendered = strtr($template, $replacements);
    return synthFormatActionPromptTemplate(
        $rendered,
        [],
        is_array($actionRow) ? $actionRow : $codeName,
        [
            'parameter_target' => $primaryArgument,
            'parameters' => $argumentData,
        ]
    );
}

function synthFormatActionDisplayItemValue($value)
{
    $value = trim(strval($value));
    if ($value === '') {
        return '';
    }

    if (preg_match('/^(?:0x)?[0-9a-f]{4,8}\s*:\s*(.+)$/i', $value, $matches)) {
        return trim($matches[1]);
    }

    return $value;
}

function synthResolveFuncretArgumentName($codeName, array $followupConfig = [])
{
    $argName = trim(strval($followupConfig['arg_name'] ?? ''));
    if ($argName !== '') {
        return $argName;
    }

    $row = function_exists('synthGetActionCatalogRow')
        ? synthGetActionCatalogRow($codeName)
        : null;
    if (!is_array($row)) {
        return 'target';
    }

    $parameters = $row['parameters_json'] ?? [];
    if (!is_array($parameters)) {
        $decodedParameters = json_decode(strval($parameters), true);
        $parameters = is_array($decodedParameters) ? $decodedParameters : [];
    }

    $required = $parameters['required'] ?? [];
    if (!is_array($required)) {
        $required = [$required];
    }
    foreach ($required as $requiredName) {
        $requiredName = trim(strval($requiredName));
        if ($requiredName !== '') {
            return $requiredName;
        }
    }

    $properties = $parameters['properties'] ?? [];
    if (!is_array($properties)) {
        return 'target';
    }

    foreach (['target', 'location', 'item', 'amount', 'speed'] as $preferredName) {
        if (array_key_exists($preferredName, $properties)) {
            return $preferredName;
        }
    }

    foreach (array_keys($properties) as $propertyName) {
        $propertyName = trim(strval($propertyName));
        if ($propertyName !== '') {
            return $propertyName;
        }
    }

    return 'target';
}

function synthBuildFuncretResultInfoActionMessage($codeName, $argName = 'target', $argValue = '', $resultText = '')
{
    $codeName = trim(strval($codeName));
    if ($codeName === '') {
        return '';
    }

    $argName = trim(strval($argName));
    if ($argName === '') {
        $argName = 'target';
    }

    $resultText = trim(strval($resultText));
    $synthName = strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? 'NPC');
    if ($resultText !== '' && stripos($resultText, 'error') === 0) {
        return "{$synthName} issued ACTION, but {$resultText}";
    }

    $arguments = [];
    if (is_array($argValue)) {
        $arguments = $argValue;
    } elseif (is_scalar($argValue) || $argValue === null) {
        $arguments[$argName] = trim(strval($argValue ?? ''));
    }

    $message = synthFormatReturnMessageTemplate(
        $codeName,
        $arguments,
        ['#RESULT#' => $resultText]
    );
    $message = trim(strval($message));
    if ($message !== '') {
        return $message;
    }

    if ($resultText === '') {
        return '';
    }

    $actionName = function_exists('getFunctionDisplayName') ? getFunctionDisplayName($codeName) : $codeName;
    return "{$synthName} issued ACTION {$actionName}: {$resultText}";
}

function synthFormatActionPromptTemplate($template, array $extraReplacements = [], $rowOrCode = null, array $extraContext = [])
{
    $template = strval($template);
    if ($template === '') {
        return '';
    }

    $replacements = [
        '#SYNTH_NAME#' => strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? 'NPC'),
        '#PLAYER_NAME#' => strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'),
        '{$GLOBALS["SYNTH_NAME"]}' => strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? 'NPC'),
        '{$GLOBALS["PLAYER_NAME"]}' => strval(\Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player'),
    ];

    foreach ($extraReplacements as $key => $value) {
        $replacements[strval($key)] = is_scalar($value) || $value === null ? strval($value ?? '') : '';
    }

    $rendered = strtr($template, $replacements);

    if (function_exists('synthActionCatalogResolveTemplateValue')) {
        $context = synthBuildActionPromptTemplateContext($rowOrCode, $extraContext);
        $resolved = synthActionCatalogResolveTemplateValue($rendered, $context);
        if (!is_array($resolved) && $resolved !== null) {
            $rendered = strval($resolved);
        }
    }

    // Some catalog/imported strings can still carry SQL-style doubled apostrophes.
    return str_replace("''", "'", $rendered);
}

function synthGetPromptActionDescription($codeName, $fallbackDescription = '')
{
    $codeName = trim(strval($codeName));
    $description = '';

    if ($codeName !== '' && isset(\Synth\Bootstrap::config('F_DESCRIPTIONS')[$codeName])) {
        $description = strval(\Synth\Bootstrap::config("F_DESCRIPTIONS")[$codeName] ?? '');
    }

    if ($description === '') {
        $description = strval($fallbackDescription);
    }

    return synthFormatActionPromptTemplate($description, [], $codeName);
}

function getFunctionDisplayName($key)
{
    if (isset(\Synth\Bootstrap::config('F_NAMES')[$key]) && !empty(\Synth\Bootstrap::config('F_NAMES')[$key])) {
        return \Synth\Bootstrap::config("F_NAMES")[$key];
    } else {
        return $key;
    }

}

function getSingleFunctionParameterValue($functionDef, $parsedResponse)
{
    if (!is_array($parsedResponse)) {
        return "";
    }

    $properties = $functionDef["parameters"]["properties"] ?? [];
    if (is_array($properties) && count($properties) === 0) {
        return "";
    }

    if (is_array($properties) && count($properties) === 1) {
        $parameterName = array_key_first($properties);
        if (is_string($parameterName) && array_key_exists($parameterName, $parsedResponse)) {
            return $parsedResponse[$parameterName];
        }
    }

    return $parsedResponse["target"] ?? "";
}

function normalizeFunctionParameterValueFromSchema($parameterSchema, $value)
{
    if (!is_array($parameterSchema)) {
        return $value;
    }

    $parameterType = strtolower(trim(strval($parameterSchema["type"] ?? "")));
    if ($parameterType === "integer" && is_numeric($value)) {
        return intval(round(floatval($value)));
    }

    if ($parameterType === "number" && is_numeric($value)) {
        return floatval($value);
    }

    if ($parameterType === "boolean") {
        if (is_bool($value)) {
            return $value;
        }

        $text = strtolower(trim(strval($value)));
        if (in_array($text, ["1", "true", "yes", "on", "t"], true)) {
            return true;
        }
        if (in_array($text, ["0", "false", "no", "off", "f"], true)) {
            return false;
        }
    }

    return $value;
}

function functionDefinitionHasRequiredParameters($functionDef)
{
    if (!is_array($functionDef)) {
        return false;
    }

    foreach (($functionDef["parameters"]["required"] ?? []) as $requiredParameter) {
        if (trim(strval($requiredParameter)) !== "") {
            return true;
        }
    }

    return false;
}

function functionExecutionParameterValueIsEmpty($parameterValue)
{
    if (is_array($parameterValue)) {
        return count($parameterValue) === 0;
    }

    return trim(strval($parameterValue)) === "";
}

function buildFunctionParameterValueFromResponse($functionDef, $parsedResponse)
{
    $properties = $functionDef["parameters"]["properties"] ?? [];
    $requiredParameters = [];
    foreach (($functionDef["parameters"]["required"] ?? []) as $requiredParameter) {
        $requiredParameter = trim(strval($requiredParameter));
        if ($requiredParameter !== "") {
            $requiredParameters[] = $requiredParameter;
        }
    }

    $missingRequiredParameters = [];
    foreach ($requiredParameters as $requiredParameter) {
        if (!array_key_exists($requiredParameter, $parsedResponse) || $parsedResponse[$requiredParameter] === "" || $parsedResponse[$requiredParameter] === null) {
            $missingRequiredParameters[] = $requiredParameter;
        }
    }

    if (count($properties) > 1) {
        $parameters = [];
        foreach ($properties as $parameterName => $parameterSchema) {
            if (array_key_exists($parameterName, $parsedResponse)) {
                $parameters[$parameterName] = normalizeFunctionParameterValueFromSchema($parameterSchema, $parsedResponse[$parameterName]);
            }
        }

        return [
            "parameter_value" => $parameters,
            "missing_required" => $missingRequiredParameters,
        ];
    }

    return [
        "parameter_value" => getSingleFunctionParameterValue($functionDef, $parsedResponse),
        "missing_required" => $missingRequiredParameters,
    ];
}

function buildFunctionExecutionContextFromResponse($parsedResponse)
{
    if (is_array($parsedResponse)) {
        $rawActionName = trim(strval($parsedResponse["action"] ?? ""));
        $rawCodeName = $rawActionName !== "" ? getFunctionCodeName($rawActionName) : false;
        $normalizedActionName = is_string($rawCodeName) && $rawCodeName !== "" ? $rawCodeName : $rawActionName;
        if ($normalizedActionName === "TravelTo") {
            if ((!array_key_exists("location", $parsedResponse) || trim(strval($parsedResponse["location"] ?? "")) === "") &&
                array_key_exists("target", $parsedResponse) && trim(strval($parsedResponse["target"] ?? "")) !== "") {
                $parsedResponse["location"] = $parsedResponse["target"];
            }
            if ((!array_key_exists("target", $parsedResponse) || trim(strval($parsedResponse["target"] ?? "")) === "") &&
                array_key_exists("location", $parsedResponse) && trim(strval($parsedResponse["location"] ?? "")) !== "") {
                $parsedResponse["target"] = $parsedResponse["location"];
            }
        }
    }

    $actionName = trim(strval($parsedResponse["action"] ?? ""));
    $resolvedCodeName = $actionName !== "" ? getFunctionCodeName($actionName) : false;
    $functionCodeName = is_string($resolvedCodeName) && $resolvedCodeName !== ""
        ? $resolvedCodeName
        : $actionName;
    $functionDef = null;
    if ($functionCodeName !== "") {
        $functionDef = findFunctionByName($functionCodeName);
    }
    if (!is_array($functionDef) && $actionName !== "" && $functionCodeName !== $actionName) {
        $functionDef = findFunctionByName($actionName);
    }
    $parameterValue = $parsedResponse["target"] ?? "";
    $missingRequired = [];
    $rejected = false;

    if (in_array($functionCodeName,['WaitHere','ReleaseWait','OpenInventory','FollowPlayer','StopFollowing','TakeASeat','EnterPowerArmor','ExitPowerArmor'],true) && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        // Preserve every raw non-speech field; empty placeholders ("", "none", "null", "n/a") are not wait arguments.
        $parameterValue=array_diff_key($parsedResponse,array_flip(['action','character','listener','mood','message','lang','emotion','emotion_intensity']));
        foreach (['target','item'] as $key) {
            if (is_string($parameterValue[$key] ?? null) && \Synth\Managers\ActionsManager\ActionDeclaration::isBlankArgument($parameterValue[$key])) {
                unset($parameterValue[$key]);
            }
        }
        if (($parameterValue['amount'] ?? null)==='') unset($parameterValue['amount']);
    } elseif ($functionCodeName === 'Surrender') {
        $parameterValue = '';
        if (!\Synth\Managers\ActionsManager\CombatDecideFirst::acceptsSurrenderArguments(is_array($parsedResponse) ? $parsedResponse : [])) {
            $missingRequired = ['target'];
            $rejected = true;
        }
    } elseif (in_array($functionCodeName,['Barter','GiveItemTo','GiveCapsTo','TakeCapsFromPlayer','TakeItemFromPlayer'],true) && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
        // Keep action fields separate from speech before strict transfer validation.
        $parameterValue = array_diff_key($parsedResponse, array_flip([
            'action','character','listener','mood','message','lang','emotion','emotion_intensity',
        ]));
        // JSON-mode dialogue can quote an otherwise canonical integer quantity.
        // Normalize only at this speech boundary; native command/intent validation stays typed.
        $quantity = $parameterValue['amount'] ?? null;
        if (is_string($quantity) && preg_match('/^[1-9][0-9]{0,6}$/D', $quantity) === 1
            && intval($quantity) <= 1000000) $parameterValue['amount'] = intval($quantity);
        // An exact empty placeholder means the optional item quantity was omitted.
        if (in_array($functionCodeName,['GiveItemTo','TakeItemFromPlayer'],true) && $quantity === '') unset($parameterValue['amount']);
        // A sale's amount is its price; an empty price is no offer, never a default.
        if ($functionCodeName === 'Barter' && $quantity === '') unset($parameterValue['amount']);
        // The shared speech envelope requires an item field. Blank placeholders ("", "none", "null", "n/a") are not caps arguments.
        if (in_array($functionCodeName,['GiveCapsTo','TakeCapsFromPlayer'],true)
            && is_string($parameterValue['item'] ?? null)
            && \Synth\Managers\ActionsManager\ActionDeclaration::isBlankArgument($parameterValue['item'])) {
            unset($parameterValue['item']);
        }
        if ($functionCodeName === 'TakeCapsFromPlayer') {
            $normalizedCaps = \Synth\Managers\ActionsManager\PlayerExchange::normalizeTakeCapsArguments($parameterValue);
            if ($normalizedCaps !== null) {
                $parameterValue = $normalizedCaps;
            }
        }
    } elseif (is_array($functionDef)) {
        if (is_array($parsedResponse) && $functionDef !== null) {
            $decl = \Synth\Managers\ActionsManager\ActionDefinitions::forCode($functionCodeName);
            if ($decl?->forbidsModelArguments() === true) {
                $parsedResponse = \Synth\Managers\ActionsManager\ActionDeclaration::normalizeBlankArguments($parsedResponse);
            }
        }
        $parameterData = buildFunctionParameterValueFromResponse($functionDef, is_array($parsedResponse) ? $parsedResponse : []);
        $parameterValue = $parameterData["parameter_value"];
        $missingRequired = $parameterData["missing_required"];
    }

    return [
        "action_name" => $actionName,
        "function_def" => $functionDef,
        "function_found" => is_array($functionDef),
        "function_code_name" => $functionCodeName,
        "parameter_value" => $parameterValue,
        "parameter_string" => buildFunctionExecutionParameter($functionCodeName, $parameterValue),
        "missing_required" => $missingRequired,
        "rejected" => $rejected,
        "has_required_parameters" => functionDefinitionHasRequiredParameters($functionDef),
        "parameter_is_empty" => functionExecutionParameterValueIsEmpty($parameterValue),
    ];
}

function queueFunctionExecutionCommand(&$commandBuffer, &$alreadySent, $executionContext, $connectorName, $actorName = null)
{
    require_once(__DIR__ . DIRECTORY_SEPARATOR . 'synth_command_payload.php');
    $actionName = trim(strval($executionContext["action_name"] ?? ""));
    if (!synth_jev_action_code_allowed(strval($executionContext['function_code_name'] ?? ''))) return false;
    if ($actionName === "") {
        return false;
    }

    if (empty($executionContext["function_found"])) {
        if ($actionName !== "Talk") {
            Logger::warn("{$connectorName}: Function not found for {$actionName}");
        }
        return false;
    }

    $missingRequired = $executionContext["missing_required"] ?? [];
    if (count($missingRequired) > 0) {
        Logger::warn("{$connectorName}: Missing required parameter(s) for " . strval($executionContext["function_code_name"] ?? $actionName) . ": " . implode(", ", $missingRequired));
    }

    if (!empty($executionContext["rejected"])) {
        Logger::warn("{$connectorName}: Rejected invalid argument(s) for " . strval($executionContext["function_code_name"] ?? $actionName));
        return false;
    }

    if (!empty($executionContext["has_required_parameters"]) && !empty($executionContext["parameter_is_empty"])) {
        Logger::warn("{$connectorName}: Missing required parameter(s) for " . strval($executionContext["function_code_name"] ?? $actionName) . ": " . implode(", ", $missingRequired));
        return false;
    }

    synthEnrichTravelToExecutionContext($executionContext);

    $actorName = ($actorName !== null && trim(strval($actorName)) !== "") ? strval($actorName) : strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? "SYNTH");
    $commandStr = synthEncodeActionLine(
        $actorName,
        strval($executionContext["function_code_name"] ?? ""),
        $executionContext["parameter_value"] ?? "",
        strval($executionContext["parameter_string"] ?? "")
    );
    if ($commandStr === '') return false;
    $commandStr .= "\n";
    $commandHash = md5($commandStr);

    if (isset($alreadySent[$commandHash])) {
        return false;
    }

    $commandBuffer[] = $commandStr;
    $alreadySent[$commandHash] = $commandStr;
    return true;
}

function synthPrepareActionsIssuedOriginalValue($originalValue)
{
    if (function_exists('synthActionCatalogApplyFollowupChainToActionsIssuedOriginal')) {
        return synthActionCatalogApplyFollowupChainToActionsIssuedOriginal($originalValue);
    }

    return strval($originalValue);
}

function buildFunctionExecutionParameter($functionCodeName, $parameter)
{
    $functionCodeName = trim(strval($functionCodeName));
    if (in_array($functionCodeName,['WaitHere','ReleaseWait','OpenInventory','FollowPlayer','StopFollowing','TakeASeat','EnterPowerArmor','ExitPowerArmor'],true)
        && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        require_once __DIR__.'/synth_wait_actions.php';
        return synth_wait_action_parameters_empty($parameter) ? '{}'
            : json_encode($parameter,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }

    $configuredPayload = buildConfiguredActionParameterFromMetadata($functionCodeName, $parameter);
    if ($configuredPayload !== null) {
        return $configuredPayload;
    }

    if (is_array($parameter)) {
        return json_encode($parameter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    return strval($parameter);
}

function findFunctionByName($name)
{
    $name = trim(strval($name));
    if (!synth_jev_action_code_allowed(strval(getFunctionCodeName($name) ?: $name))) return null;
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
    if (($event['protocol_version'] ?? 1)===2 && ($event['type'] ?? '')==='trigger'
        && ($event['payload']['kind'] ?? '')==='rechat'
        && !synth_rechat_action_code_allowed(strval(getFunctionCodeName($name) ?: $name))) return null;
    if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2
        && in_array(getFunctionCodeName($name), ['GiveCapsTo', 'TakeCapsFromPlayer', 'TakeItemFromPlayer', 'OpenInventory', 'Inspect', 'CheckInventory', 'WaitHere', 'ReleaseWait', 'FollowPlayer', 'StopFollowing', 'TakeASeat', 'SetPace', 'EnterPowerArmor', 'ExitPowerArmor'], true)) {
        // Native contracts use the negotiated runtime definition; a legacy row
        // cannot restore caps fallbacks, broaden observation tools or add wait arguments.
        foreach (\Synth\Bootstrap::config('FUNCTIONS') ?? [] as $function)
            if (getFunctionCodeName($function['name'] ?? '') === getFunctionCodeName($name)) return $function;
        return null;
    }
    if (function_exists('synthFindActionCatalogRowByNameOrCode') && function_exists('synthActionCatalogBuildFunctionEntryFromRow')) {
        $row = synthFindActionCatalogRowByNameOrCode($name, true);
        if (is_array($row) && !empty($row['is_activated'])) {
            $functionEntry = synthActionCatalogBuildFunctionEntryFromRow($row);
            if (is_array($functionEntry) && !empty($functionEntry['name'])) {
                $functionEntry['description'] = function_exists('synthFormatActionPromptTemplate')
                    ? synthFormatActionPromptTemplate($row['description'] ?? '', [], $row)
                    : strval($row['description'] ?? '');
                return $functionEntry;
            }
        }
    }

    foreach (\Synth\Bootstrap::config("FUNCTIONS") as $function) {
        if (($function['name'] ?? '') === $name) {
            return $function;
        }
    }

    $resolvedCodeName = getFunctionCodeName($name);
    if (is_string($resolvedCodeName) && $resolvedCodeName !== '') {
        foreach (\Synth\Bootstrap::config("FUNCTIONS") as $function) {
            $functionName = trim(strval($function['name'] ?? ''));
            if ($functionName === '') {
                continue;
            }

            if (getFunctionCodeName($functionName) === $resolvedCodeName) {
                return $function;
            }
        }
    }

    if (function_exists('synthGetActionCatalogRowsByCode') && function_exists('synthActionCatalogBuildFunctionEntryFromRow')) {
        $rowsByCode = synthGetActionCatalogRowsByCode();
        $candidateCodes = [];

        if ($name !== '') {
            $candidateCodes[] = $name;
        }
        if (is_string($resolvedCodeName) && $resolvedCodeName !== '' && !in_array($resolvedCodeName, $candidateCodes, true)) {
            $candidateCodes[] = $resolvedCodeName;
        }

        foreach ($candidateCodes as $candidateCode) {
            $row = $rowsByCode[$candidateCode] ?? null;
            if (!is_array($row) || empty($row['is_activated'])) {
                continue;
            }
            if (function_exists('synthActionCatalogRowIsAvailableInCurrentMode') && !synthActionCatalogRowIsAvailableInCurrentMode($row)) {
                continue;
            }

            $functionEntry = synthActionCatalogBuildFunctionEntryFromRow($row);
            if (is_array($functionEntry) && !empty($functionEntry['name'])) {
                return $functionEntry;
            }
        }

        foreach ($rowsByCode as $row) {
            if (!is_array($row) || empty($row['code_name']) || empty($row['is_activated'])) {
                continue;
            }
            if (function_exists('synthActionCatalogRowIsAvailableInCurrentMode') && !synthActionCatalogRowIsAvailableInCurrentMode($row)) {
                continue;
            }

            $rowActionName = trim(strval($row['action_name'] ?? ''));
            $runtimeActionName = function_exists('synthFormatActionPromptTemplate')
                ? trim(strval(synthFormatActionPromptTemplate($rowActionName, [], $row)))
                : $rowActionName;
            $normalizedRuntimeActionName = function_exists('synthNormalizeActionCatalogDisplayActionName')
                ? trim(strval(synthNormalizeActionCatalogDisplayActionName($runtimeActionName)))
                : $runtimeActionName;

            if (!in_array($name, [$rowActionName, $runtimeActionName, $normalizedRuntimeActionName], true)) {
                continue;
            }

            $functionEntry = synthActionCatalogBuildFunctionEntryFromRow($row);
            if (is_array($functionEntry) && !empty($functionEntry['name'])) {
                return $functionEntry;
            }
        }
    }

    return null; // Return null if function not found
}

function getFunctionCodeNameByDisplayName($searchValue)
{
    if (function_exists('synthResolveActionCatalogCodeName')) {
        $catalogCodeName = synthResolveActionCatalogCodeName($searchValue, true);
        if ($catalogCodeName !== false) {
            return $catalogCodeName;
        }
    }

    foreach (\Synth\Bootstrap::config("F_NAMES") as $key => $value) {
        if ($value === $searchValue) {
            return $key;
        }
    }

}

function unsetFunction($functionCodename)
{
    $functionCodename = synthNormalizeActionCodeName($functionCodename);
    if (($key = array_search($functionCodename, \Synth\Bootstrap::config("ENABLED_FUNCTIONS"))) !== false) {
        \Synth\Bootstrap::unsetPath('ENABLED_FUNCTIONS', [$key]);

    }

    foreach (\Synth\Bootstrap::config("FUNCTIONS") as $n => $v) {
        if (!in_array(getFunctionCodeName($v["name"]), \Synth\Bootstrap::config("ENABLED_FUNCTIONS"))) {
            // error_log("Removing {\Synth\Bootstrap::config("FUNCTIONS")[$n]["name"]}");
            \Synth\Bootstrap::unsetPath('FUNCTIONS', [$n]);
        }
    }

}

$seedActionRows = synthBuildActionCatalogSeedRows(
    synthFilterCanonicalActionMap($F_NAMES_LOCAL ?? []),
    synthFilterCanonicalActionMap($F_DESCRIPTIONS_LOCAL ?? []),
    synthFilterCanonicalActionMap($F_RETURNMESSAGES_LOCAL ?? []),
    [],
    $ENABLED_FUNCTIONS_LOCAL,
    synthFilterCanonicalActionMap(synthBuildActionCatalogFunctionDefinitionsByCode($SYNTH_BASE_FUNCTIONS_LOCAL ?? []))
);
synthTraceFunctionsIncludePhase(__LINE__, 'seed_rows_built', $startTime);
if (synthActionCatalogDbReady()) {
    synthTraceFunctionsIncludePhase(__LINE__, 'seed_rows_db_sync_start', $startTime);
    synthEnsureActionCatalogBaseRowsSeeded($seedActionRows);
    synthTraceFunctionsIncludePhase(__LINE__, 'seed_rows_db_sync_done', $startTime);
}

$isNpcMode = \Synth\Bootstrap::has('IS_NPC') && \Synth\Bootstrap::config("IS_NPC");
$dbEnabledFunctions = synthFilterCanonicalActionCodeList(synthLoadEnabledActionCodesForMode($isNpcMode, true));
\Synth\Bootstrap::set('ENABLED_FUNCTIONS', synthActionCatalogDbReady()
    ? $dbEnabledFunctions
    : array_values(array_unique($ENABLED_FUNCTIONS_LOCAL)));
\Synth\Bootstrap::set('ENABLED_FUNCTIONS', synthFilterCanonicalActionCodeList(\Synth\Bootstrap::config("ENABLED_FUNCTIONS")));

synthTraceFunctionsIncludePhase(__LINE__, 'enabled_functions_loaded_from_runtime', $startTime);

if (synthActionCatalogDbReady()) {
    // Do not re-seed core_action from the live runtime list here.
    // Runtime functions may already include DB-backed custom actions that
    // intentionally share an action_name with shipped actions (for example
    // SYNTH-Custom NFF wrappers like WaitHere / FollowMe / BehindMe). If we
    // write back from the runtime list, those custom rows can be mistaken for
    // built-in functions and get rewritten as source=function.php rows.
    synthTraceFunctionsIncludePhase(__LINE__, 'runtime_function_merge_start', $startTime);
    synthActionCatalogApplyRowsToRuntimeFunctions();
    require_once __DIR__.'/synth_wait_actions.php';
    synth_wait_action_missing_release_fallback(synthGetActionCatalogRowsByCode(),[
        'name'=>'ReleaseWait','description'=>$F_DESCRIPTIONS_LOCAL['ReleaseWait'],
        'parameters'=>['type'=>'object','additionalProperties'=>false,'properties'=>(object)[],'required'=>[]]]);
    synthTraceFunctionsIncludePhase(__LINE__, 'runtime_function_merge_done', $startTime);
}

\Synth\Bootstrap::set('FUNCTIONS', array_values(array_filter(\Synth\Bootstrap::config("FUNCTIONS"), function ($functionEntry) {
    $codeName = getFunctionCodeName($functionEntry["name"] ?? "");
    $codeName = $codeName === false ? false : synthNormalizeActionCodeName($codeName);
    return $codeName !== false && isset(synthCanonicalActionCodeSet()[$codeName]);
})));
\Synth\Bootstrap::set('ENABLED_FUNCTIONS', synthFilterCanonicalActionCodeList(\Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? []));

if (file_exists(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "prompts/prompts_custom.php")) {
    require dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "prompts/prompts_custom.php";
}

synthTraceFunctionsIncludePhase(__LINE__, 'prompt_overrides_loaded', $startTime);

// Native observation semantics are fixed by the client contract, even when an
// older database/custom row supplies a broader description. Keep persisted rows
// and validation schemas intact; only clarify the current prompt definition.
if (!function_exists('synthNativeObservationActionDefinition')) {
function synthNativeObservationActionDefinition(string $codeName, array $definition, $protocolVersion): array
{
    if ($protocolVersion !== 2) return $definition;
    if ($codeName === 'Inspect') {
        $definition['description'] = 'Inspect a nearby actor for identity, condition and state. '
            . 'This action does not refresh weapon or clothing observations. '
            . 'Use Talk to describe visible gear already captured in current_observed_equipment.';
    } elseif ($codeName === 'CheckInventory') {
        $definition['description'] = 'Search only the acting NPC\'s own captured inventory for items or counts, '
            . 'including items omitted from the short prompt preview. '
            . 'The target parameter is an optional literal item-name or FormID filter, not a player or actor selector. '
            . 'This action does not inspect the player\'s inventory. '
            . 'Use Talk to describe visible gear already captured in current_observed_equipment. '
            . 'Partial or unavailable inventory cannot prove absence.';
        if (is_array($definition['parameters']['properties']['target'] ?? null)) {
            $definition['parameters']['properties']['target']['description'] = 'Optional literal item-name or FormID '
                . 'filter within the acting NPC\'s own captured inventory. '
                . 'Leave blank to list that inventory; this is not an actor/player selector.';
        }
    }
    return $definition;
}
}

// Delete non wanted functions

synthTraceFunctionsIncludePhase(__LINE__, 'enabled_function_filter_start', $startTime);
\Synth\Bootstrap::set('ENABLED_FUNCTIONS', array_values(array_filter(
    synthFilterCanonicalActionCodeList(\Synth\Bootstrap::config("ENABLED_FUNCTIONS")),
    'synthActionCodeIsNegotiated'
)));
$enabledFunctionSet = array_fill_keys(\Synth\Bootstrap::config("ENABLED_FUNCTIONS"), true);
foreach (\Synth\Bootstrap::config("FUNCTIONS") as $n => $v) {
    $codeName = getFunctionCodeName($v["name"]);
    if ($codeName === false) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'FUNCTION', "Warning: Could not get code name for function: {$v["name"]}");
        \Synth\Bootstrap::unsetPath('FUNCTIONS', [$n]);
        continue;
    }
    $codeName = synthNormalizeActionCodeName($codeName);
    if (!isset($enabledFunctionSet[$codeName])) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'FUNCTION', "Removing $n {$v["name"]}:$codeName");
        \Synth\Bootstrap::unsetPath('FUNCTIONS', [$n]);
        continue;
    } 
    if (in_array($codeName,['WaitHere','ReleaseWait'],true) && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,'properties'=>(object)[],'required'=>[]]);
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], $codeName==='WaitHere'
            ? 'If you agree to the player\'s request to wait here, select this action. A Talk promise does not execute waiting. Leave every action parameter blank. The hold lasts at most 90 seconds.'
            : 'If you agree to the player\'s request to stop waiting, select this action. A Talk promise does not release waiting. Leave every action parameter blank. This does not make you a follower.');
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    
    if ($codeName === 'UnequipItem') {
        \Synth\Managers\ActionsManager\WornGear::describe($n, $v);
    }
    if ($codeName==='SetPace' && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        // Offered only while you follow on a SYNTH order (CompanionOrders::supported); the pace is a closed word.
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,
            'properties'=>['target'=>['type'=>'string','enum'=>\Synth\Managers\ActionsManager\CompanionOrders::PACES]],'required'=>['target']]);
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], 'Only when the player asks you to slow down, speed up, keep up or run while you follow them on an order, and you agree. Put one pace in target: walk, jog, run, or default for your usual pace. The game applies it.');
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }

    if ($codeName==='Follow' && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        // Follow another person who is here (FollowActorOrder); the server resolves the name to one captured actor.
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], 'Only when the player asks you to follow another person who is here, and you agree. Put that person\'s exact name in target. Never name yourself. If the player asks you to follow them, put player in target. The game applies the order.');
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }

    if (in_array($codeName,['FollowPlayer','StopFollowing','TakeASeat','EnterPowerArmor','ExitPowerArmor'],true) && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,'properties'=>(object)[],'required'=>[]]);
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], match($codeName) {
            'FollowPlayer'=>'Only when the player explicitly asks you to follow or come with them now and you agree. A Talk promise does not make you follow. Leave every action parameter blank. The game applies the order.',
            'StopFollowing'=>'Only when the player explicitly asks you to stop following and you agree. This ends only the follow order SYNTH gave you and does not dismiss a native follower. Leave every action parameter blank.',
            'EnterPowerArmor'=>'Only when the player explicitly asks you to get into power armor and you agree. The game walks you to a free power armor frame nearby; you never choose it. Leave every action parameter blank.',
            'ExitPowerArmor'=>'Only when the player explicitly asks you to get out of your power armor and you agree. You leave the frame standing where you are. Leave every action parameter blank.',
            default=>'Only when the player explicitly asks you to sit down and you agree. You never choose the seat; the game finds one. Leave every action parameter blank.',
        });
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }

    if ($codeName==='OpenInventory' && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], 'If you accept a general gift offer without a named item, select this to open your inventory exchange with Player. Keep all action fields blank. The player chooses items in the menu. Merely opening the menu is not a received gift; wait for verified inventory changes after it closes. A named gift uses TakeItemFromPlayer instead.');
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,'properties'=>(object)[],'required'=>[]]);
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    if ($codeName==='TakeItemFromPlayer') {
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], 'If you agree to the player explicitly offering an item from their pack, accept it into your own inventory as a gift. Select this action to actually take it; Talk alone does nothing. Target Player and use the exact observed player item. Decide its personal value from your biography, personality, goals and needs; no fixed gratitude is required. Only the successful result proves receipt. Equipped player gear and caps are excluded.');
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,
            'properties'=>['target'=>['type'=>'string','minLength'=>1,'maxLength'=>255],
                'item'=>['type'=>'string','minLength'=>1,'maxLength'=>255],
                'amount'=>['type'=>'integer','minimum'=>1,'maximum'=>1000000]],'required'=>['target','item']]);
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    if (in_array($codeName,['GiveCapsTo','TakeCapsFromPlayer'],true) && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
        // Enforce the native contract after database/custom merges, without changing persisted legacy definitions.
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], ($codeName==='TakeCapsFromPlayer'
            ? 'Take an agreed payment from the captured player into your own inventory, only after the player agrees. Target must be the player. '
            : 'Give caps from your observed inventory to a captured NPC or player. ')
            .'Required: target and integer amount in 1..1000000, no more than the donor\'s observed caps count. No item fallback.');
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters'], ['type'=>'object','additionalProperties'=>false,
            'properties'=>['target'=>['type'=>'string','minLength'=>1,'maxLength'=>255],
                'amount'=>['type'=>'integer','minimum'=>1,'maximum'=>1000000]],'required'=>['target','amount']]);
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    if ($codeName === \Synth\Managers\ActionsManager\InteractRecipe::CODE) {
        // The recipes switched on now, listed after every catalog merge (InteractManager\InteractCompositions).
        \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], rtrim(strval(\Synth\Bootstrap::config('FUNCTIONS')[$n]['description'] ?? ''))
            . ' Treatments: ' . \Synth\Managers\ActionsManager\InteractRecipe::choices(\Synth\Bootstrap::db() ?? null) . '.');
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    if ($codeName === \Synth\Managers\WorldManager\SettlementContext::CODE) {
        // The settlements the player owns, from this turn's context, listed after every catalog merge.
        $synthSettlements = synthSendToSettlementNames(\Synth\Bootstrap::requestEvent()['json'] ?? []);
        if ($synthSettlements !== []) {
            \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], rtrim(strval(\Synth\Bootstrap::config('FUNCTIONS')[$n]['description'] ?? ''))
                . ' The settlements, by their exact names: ' . implode('; ', $synthSettlements) . '.');
            \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
            \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
        }
        unset($synthSettlements);
    }
    if ($codeName === 'GoToPlace') {
        // NPC_GO_TO_DISCOVERED: the discovered catalog places this request froze, listed after every catalog merge (NpcTaskManager).
        $synthDestinations = \Synth\Managers\NpcTaskManager\NpcTaskActions::destinationNames(\Synth\Bootstrap::db() ?? null);
        if ($synthDestinations !== []) {
            \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'description'], rtrim(strval(\Synth\Bootstrap::config('FUNCTIONS')[$n]['description'] ?? ''))
                . ' You may also go to one of these known places, by its exact name: ' . implode('; ', $synthDestinations) . '.');
            if (is_array(\Synth\Bootstrap::config('FUNCTIONS')[$n]['parameters']['properties']['target'] ?? null)) {
                \Synth\Bootstrap::setPath('FUNCTIONS', [$n, 'parameters', 'properties', 'target', 'description'],
                    'The exact name of a place you remember or of one of the known places listed.');
            }
            \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
            \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
        }
        unset($synthDestinations);
    }
    if (in_array($codeName, ['Inspect', 'CheckInventory'], true)
        && (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2) {
        \Synth\Bootstrap::setAt('FUNCTIONS', $n, synthNativeObservationActionDefinition(
            $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n], 2
        ));
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $codeName, \Synth\Bootstrap::config('FUNCTIONS')[$n]['description']);
    }
    \Synth\Bootstrap::append('DEFINED_FUNCTIONS', $codeName);
    
}

synthTraceFunctionsIncludePhase(__LINE__, 'enabled_function_filter_done', $startTime);

// Actions other mods registered with the game client (ActionsManager\PluginActions) are offered after every built-in
// filter, so no catalog row, Action Editor edit or canonical list can rename or widen them.
foreach (\Synth\Managers\ActionsManager\PluginActions::forEvent(\Synth\Bootstrap::db() ?? null,
    \Synth\Bootstrap::requestEvent()['json'] ?? []) as $synthPluginAction) {
    $synthPluginEntry = \Synth\Managers\ActionsManager\PluginActions::functionEntry($synthPluginAction);
    \Synth\Bootstrap::append('FUNCTIONS', $synthPluginEntry);
    \Synth\Bootstrap::append('ENABLED_FUNCTIONS', $synthPluginEntry['name']);
    \Synth\Bootstrap::setAt('F_NAMES', $synthPluginEntry['name'], $synthPluginEntry['name']);
    \Synth\Bootstrap::setAt('F_DESCRIPTIONS', $synthPluginEntry['name'], $synthPluginEntry['description']);
}
unset($synthPluginAction, $synthPluginEntry);

synthTraceFunctionsIncludePhase(__LINE__, 'bug_func_write_start', $startTime);
Logger::debug(json_encode([
    "function_count" => count(\Synth\Bootstrap::config("FUNCTIONS")),
    "enabled_functions" => array_values(\Synth\Bootstrap::config("ENABLED_FUNCTIONS")),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), dirname(__DIR__, 3) . "/log/bug_func.txt");
synthTraceFunctionsIncludePhase(__LINE__, 'bug_func_write_done', $startTime);

\Synth\Bootstrap::set('FUNCTIONS', array_values(\Synth\Bootstrap::config("FUNCTIONS"))); //Get rid of array keys

synthTraceFunctionsIncludePhase(__LINE__, 'functions_reindexed', $startTime);


// POST FILTER HOOK. Used for cleaning actions returned by LLM
// We are putting this here because we want this actions to be executed serverside via ScriptProxy
// They will NOT be sent to DLL for execution using the standard method

require_once __DIR__ . "/scriptproxy_fallout.php";
require_once dirname(__DIR__, 3) . "/lib/core/activity_status.php";
require_once __DIR__ . "/narrator_actions.php";

synthTraceFunctionsIncludePhase(__LINE__, 'post_filter_dependencies_loaded', $startTime);

// action_post_process_fnct_ex is an arrya containing functions that process the actions after they are generated by the LLM
// more working examples in data_functions.php
\Synth\Bootstrap::append('action_post_process_fnct_ex', function($actions) {
    
    $gameRequest = &\Synth\Bootstrap::ref('gameRequest');

    require_once __DIR__ . DIRECTORY_SEPARATOR . "synth_command_payload.php";

    $actionsCopy=$actions;
    foreach ($actions as $n=>$action) {
        
        $decodedAction = synthDecodeActionLine(strval($action));
        $actionCodeNameRaw = trim(strval($decodedAction['action'] ?? ''));
        if ($actionCodeNameRaw === '') {
            continue;
        }
        
        if ($actionCodeNameRaw !== '') {
            if (synthActionCatalogExecuteScriptProxyAction($action)) {
                unset($actionsCopy[$n]);
                continue;
            }
        }
    }

    return $actionsCopy;
});

\Synth\Bootstrap::append('action_post_process_fnct_ex', function($actions) {
    return synthPostProcessNarratorActions(is_array($actions) ? $actions : []);
});

\Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'functions', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

?>

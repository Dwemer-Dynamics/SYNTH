<?php

namespace Synth\Managers\DialogueManager;

use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;
use Synth\Managers\ExtensionManager\PromptSections;
use Synth\Managers\PromptManager\TurnSystemPrompt;

// The messages of an admitted legacy turn's model call ($contextData): the system prompt, the context and the request,
// or for a funcret follow-up the action's tool call and result (formerly processor/funcret.php), then the combat, wait
// and equipment observations, the Narrator's roleplay name and the prompt composition log. Moved unchanged from
// main_synth_pipeline.php and processor/funcret.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnCallBuilder
{
    // $contextDataFull is the world context and history; $memoryInjectionCtx the offered memory; $request the model
    // request, which a funcret follow-up rewrites; $LAST_ROLE the request message's role. Returns the messages, or null
    // when a funcret payload was not JSON (as before, the later steps then start from an empty list).
    public static function build(TurnContext $turn, TurnSystemPrompt $systemPrompt, $contextDataFull, $memoryInjectionCtx,
        &$request, $LAST_ROLE)
    {
        $gameRequest = &$turn->gameRequest;
        $startTime = $turn->startTime;
        $head = is_array($systemPrompt->head) ? $systemPrompt->head : [];
        $historyMessages = [];
        if (is_array($systemPrompt->compactHistoryMessage)) {
            $historyMessages[] = $systemPrompt->compactHistoryMessage;
        }
        if (is_array($contextDataFull) && $contextDataFull !== []) {
            $historyMessages = array_merge($historyMessages, $contextDataFull);
        }
        $volatileSystemMessages = trim($systemPrompt->volatileSystemPrompt) !== ''
            ? [['role' => 'system', 'content' => $systemPrompt->volatileSystemPrompt]]
            : [];
        $promptCompositionSections = $systemPrompt->promptCompositionSections;
        $turnActorStates = $systemPrompt->turnActorStates;
        $equipmentActorStates = $systemPrompt->equipmentActorStates;
        $playerIdentity = $systemPrompt->playerIdentity;
        $targetIdentity = $systemPrompt->targetIdentity;

        // Collect extension prompt sections and insert them by exact core section key into the post-history
        // volatile section map (never scanning prompt text, never mutating $head[0] static cacheable prefix),
        // honoring PROMPT_HEAD_MARKDOWN_ENABLED for section formatting.
        $extensionContext = null;
        $extensionSectionsBlock = '';
        require_once dirname(__DIR__) . '/ExtensionManager/ExtensionManager.php';
        $wantsContextSections = ExtensionManager::wants(Hooks::DIALOGUE_CONTEXT_SECTIONS);
        $wantsPromptMessages = ExtensionManager::wants(Hooks::DIALOGUE_PROMPT_MESSAGES);
        $wantsCompletion = ExtensionManager::wants(Hooks::DIALOGUE_REPLY_COMPLETED);
        if ($wantsContextSections || $wantsPromptMessages || $wantsCompletion) {
            $extensionContext = self::extensionContext($turn, $systemPrompt);
        }
        $turn->extensionReplyContext = $wantsCompletion ? $extensionContext : null;
        if ($wantsContextSections) {
            // Rough and exact history labels share this switch. With both off the name stays available.
            $reserved = !empty(\Synth\Bootstrap::config('PROMPT_TIMESTAMP')) ? ['history_timestamps'] : [];
            $extensionSections = ExtensionManager::dialogueContextSections($extensionContext, $reserved);
            if ($extensionSections !== []) {
                $core = $systemPrompt->volatileSections;
                if ($core === [] && $volatileSystemMessages !== []) {
                    // Older callers can provide just a rendered message. Keep it opaque.
                    $core = ['_volatile' => trim($systemPrompt->volatileSystemPrompt)];
                }
                $markdown = $systemPrompt->markdownEnabled
                    ?? filter_var(\Synth\Bootstrap::config('PROMPT_HEAD_MARKDOWN_ENABLED') ?? true, FILTER_VALIDATE_BOOLEAN);
                $merged = PromptSections::withExtensionSections($core, $extensionSections, $reserved, $markdown);
                $extensionSectionsBlock = implode("\n\n", array_diff_key($merged, $core));
                if ($extensionSectionsBlock !== '') {
                    $volatileSystemMessages = [['role' => 'system', 'content' => TurnSystemPrompt::joinSections($merged)]];
                }
            }
        }

        $currentPlayerInput = synthCurrentPlayerInputMessages(\Synth\Bootstrap::requestEvent()['json'] ?? [], $gameRequest);
        error_log("*TRACE: ".__LINE__. " at ".__FILE__.": ".(microtime(true) - $startTime)."");

        if ($gameRequest[0] == "funcret") {

            $prompt[] = array('role' => 'assistant', 'content' => $request);

            // Manage function stuff
            // $contextData will be populated

            $contextData = self::functionResult($turn, $request, $head, array_merge($historyMessages, $volatileSystemMessages), $LAST_ROLE);


        } else if ($gameRequest[0] == "cheatmode") {

            $prompt[] = array('role' => $LAST_ROLE, 'content' => $request);
            $contextData = array_merge($head, $historyMessages, $volatileSystemMessages, $prompt);
        }  else {
            // Ensure CURRENT_CONNECTOR is set
            if (!\Synth\Bootstrap::has('CURRENT_CONNECTOR') || empty(\Synth\Bootstrap::config('CURRENT_CONNECTOR'))) {
                if (isset(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA')["driver"])) {
                    \Synth\Bootstrap::set('CURRENT_CONNECTOR', \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_CONNECTOR_DATA")["driver"]);
                } else {
                    \Logger::error("CURRENT_CONNECTOR not set and SYNTH_CORE_CURRENT_CONNECTOR_DATA not available!");
                    \Synth\Bootstrap::set('CURRENT_CONNECTOR', "unknown");
                }
            }

            {
                $explicitDirectNarratorInput = false;
                if ($currentPlayerInput === [] && !empty(\Synth\Bootstrap::config('DIRECT_NARRATOR_DIALOGUE')) && $gameRequest[0] === "narrator_inputtext" && !empty($gameRequest[3])) {
                    $explicitDirectNarratorInput = true;
                    if (!empty($contextDataFull)) {
                        $lastContextEntry = end($contextDataFull);
                        if (is_array($lastContextEntry)
                            && (($lastContextEntry["role"] ?? "") === "user")
                            && trim((string)($lastContextEntry["content"] ?? "")) === trim((string)$gameRequest[3])) {
                            $explicitDirectNarratorInput = false;
                        }
                        reset($contextDataFull);
                    }
                }
                if (!empty($request)) {
                    if ($explicitDirectNarratorInput) {
                        $prompt[] = array('role' => 'user', 'content' => $gameRequest[3]);
                    }
                    $prompt[] = array('role' => $LAST_ROLE, 'content' => $request);
                    if (sizeof($memoryInjectionCtx)>0) {
                        array_splice($prompt, -1, 0, $memoryInjectionCtx); // add memory as second-to-last entry
                        \Logger::info("Injected memory");
                    }

                } else {
                    $connectorName = \Synth\Bootstrap::has('CURRENT_CONNECTOR') ? \Synth\Bootstrap::config("CURRENT_CONNECTOR") : "unknown";
                    \Logger::error("CRITICAL? :: Empty request, prompt empty. Type: {$gameRequest[0]} Connector: {$connectorName}");
                    $prompt=[];
                }
            }

            $contextData = array_merge($head, $historyMessages, $volatileSystemMessages, $prompt);

        }

        // Keep the exact responder's current combat evidence after historical species
        // claims and cues. This does not create an observation when its target is unknown.
        $contextData = synth_append_combat_observer_context(
            $contextData ?? [],
            \Synth\Bootstrap::requestEvent()['json'] ?? [],
            $turnActorStates,
            $targetIdentity,
            $playerIdentity
        );

        // The accepted current utterance is not historical context. Append it once after
        // the cue/memory blocks, whether prior history is compact, expanded, or empty.
        require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/synth_wait_actions.php';
        $waitObserver=synth_wait_observer_message(\Synth\Bootstrap::requestEvent()['json']??[],
            $equipmentActorStates,$targetIdentity);
        if($waitObserver!==[]) {
            if(!isset($contextData)||!is_array($contextData))$contextData=[];
            $contextData[]=$waitObserver;
        }
        // Keep the displayed item label in the user data, before the actual utterance.
        if ($currentPlayerInput !== []) {
            $offer = \Synth\Managers\BglManager\BglTracker::dialogueOffer($turn, $targetIdentity);
            if ($offer !== '') {
                $contextData[] = ['role' => 'user', 'content' => $offer];
            }
        }
        // Current observed equipment is already injected once in the post-history volatile system
        // message (TurnPromptBuilder); append only the current player input here (no duplicate 2nd copy).
        if ($currentPlayerInput !== []) {
            $contextData = array_merge($contextData ?? [], $currentPlayerInput);
        }

        if (isset($contextData) && is_array($contextData) && function_exists('synthApplyNarratorRoleplayNameToContext')) {
            $contextData = synthApplyNarratorRoleplayNameToContext($contextData);
        }

        if ($wantsPromptMessages && isset($contextData) && is_array($contextData) && $contextData !== []) {
            $contextData = ExtensionManager::dialoguePromptMessages($contextData, $extensionContext);
        }


        if (microtime(true) - $startTime > 0.25) {
            $dbExecutionTime = \Synth\Bootstrap::config("DB_EXECUTION_TIME") ?? 0;
            error_log("*TRACE SQL: TOTAL DATABASE query execution time: {$dbExecutionTime} seconds");
            error_log("*TRACE: ".__LINE__. " at ".__FILE__.": ".(microtime(true) - $startTime)." secs building call");
        }

        if (($gameRequest[0] ?? '') !== 'diary') {
            $loggedSections = is_array($promptCompositionSections) ? $promptCompositionSections : [];
            if ($extensionSectionsBlock !== '') {
                $loggedSections['extension_sections'] = $extensionSectionsBlock;
            }
            synthLogPromptComposition(
                strval($gameRequest[0] ?? ''),
                array_merge(
                    $loggedSections,
                    [
                        'history' => $contextDataFull ?? [],
                        'memory_injection' => $memoryInjectionCtx ?? [],
                    ]
                ),
                $contextData ?? []
            );
        }

        return $contextData ?? null;
    }

    /**
     * Builds the bounded turn context passed to dialogue.context.sections and dialogue.prompt.messages.
     *
     * @return array{character_key: string, npc_name: string, player_name: string, world: array<string, mixed>}
     */
    private static function extensionContext(TurnContext $turn, TurnSystemPrompt $systemPrompt): array
    {
        $targetIdentity = is_array($systemPrompt->targetIdentity) ? $systemPrompt->targetIdentity : [];
        $playerIdentity = is_array($systemPrompt->playerIdentity) ? $systemPrompt->playerIdentity : [];
        $payload = is_array($turn->wireEvent['payload'] ?? null) ? $turn->wireEvent['payload'] : [];

        $characterKey = '';
        if (!isset($targetIdentity['playthrough_id']) && is_string($payload['playthrough_id'] ?? null)) {
            $targetIdentity['playthrough_id'] = $payload['playthrough_id'];
        }
        require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';
        require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';
        $resolvedKey = \Synth\Core\CharacterKey::of($targetIdentity);
        if (is_string($resolvedKey) && $resolvedKey !== '') {
            $characterKey = $resolvedKey;
        } elseif (is_string($targetIdentity['character_key'] ?? null)) {
            $characterKey = trim($targetIdentity['character_key']);
        }

        $npcName = trim(strval($targetIdentity['display_name'] ?? (\Synth\Bootstrap::config('SYNTH_NAME') ?? '')));
        $spectating = class_exists(\Synth\Managers\ContextManager\Spectator::class)
            && \Synth\Managers\ContextManager\Spectator::npcTurn();
        $playerName = $spectating
            ? ''
            : trim(strval($playerIdentity['display_name'] ?? (\Synth\Bootstrap::config('PLAYER_NAME') ?? '')));

        $world = [];
        if (is_array($payload['world'] ?? null)) {
            $world = $payload['world'];
        } elseif (is_array(\Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE') ?? null)) {
            $world = \Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE');
        }

        return [
            'character_key' => $characterKey,
            'npc_name' => $npcName,
            'player_name' => $playerName,
            'world' => $world,
        ];
    }

    // A funcret follow-up (formerly processor/funcret.php): the action's tool call and result after the system prompt
    // and context, the follow-up request and whether actions stay enabled. Returns the messages, or null when the
    // payload is not JSON. The private helpers below it were the guarded global functions funcret.php defined.
    private static function functionResult(TurnContext $turn, &$request, $head, $contextDataFull, $LAST_ROLE)
    {
        $gameRequest = &$turn->gameRequest;

        $funcretPayload = $gameRequest[3] ?? '';
        $decodedFuncretPayload = is_string($funcretPayload) ? json_decode($funcretPayload, true) : null;
        if (is_array($decodedFuncretPayload)) {
            $returnFunction = [
                'command',
                trim(strval($decodedFuncretPayload['action'] ?? $decodedFuncretPayload['command'] ?? '')),
                trim(strval($decodedFuncretPayload['target'] ?? $decodedFuncretPayload['arg'] ?? '')),
                trim(strval($decodedFuncretPayload['result'] ?? $decodedFuncretPayload['message'] ?? '')),
            ];
        } else {
            \Logger::warn("Ignoring non-JSON funcret payload");
            return null;
        }

        $nativeActionEvent = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (($nativeActionEvent['protocol_version'] ?? 1) === 2) {
            $lastCallId = synth_protocol_action_tool_call_id($nativeActionEvent, $decodedFuncretPayload);
        } elseif (file_exists(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "data" . DIRECTORY_SEPARATOR . ".last_tool_call_openai.id.txt")) {
            $lastCallId = file_get_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "data" . DIRECTORY_SEPARATOR . ".last_tool_call_openai.id.txt");
        } else {
            $lastCallId = "";
        }

        $functionDisplayName = getFunctionDisplayName($returnFunction[1]);

        $functionCodeName = $functionDisplayName;

        $functionCodeName = $returnFunction[1];

        $useFunctionsAgain = false;
        $argName = "target";
        $currentFollowupChainDepth = 0;
        $followupConfig = function_exists('synthActionCatalogGetResolvedFollowupConfig')
            ? synthActionCatalogGetResolvedFollowupConfig($functionCodeName)
            : [];
        // The native binder populated this fact from the owned, conserved inventory receipt.
        $nativeGiftMenu = ($nativeActionEvent['protocol_version'] ?? 1) === 2
            && ($nativeActionEvent['type'] ?? '') === 'action_result' && $functionCodeName === 'OpenInventory';
        if ($nativeGiftMenu) {
            $menuResult = json_decode($returnFunction[3], true);
            $verifiedGift = $menuResult['verified_gift'] ?? null;
            $followupConfig = [
                'enabled' => ($verifiedGift['schema'] ?? '') === 'synth.player-gift-batch.v1',
                'prompt' => 'React directly to the player in character about the items you actually received. Say what they mean to you based on your own needs, tastes and goals.',
            ];
        }
        $argName = function_exists('synthResolveFuncretArgumentName')
            ? synthResolveFuncretArgumentName($functionCodeName, $followupConfig)
            : trim(strval($followupConfig['arg_name'] ?? 'target'));
        if ($argName === '') {
            $argName = 'target';
        }

        $toolArguments = $nativeGiftMenu ? (object)[] : [$argName => $returnFunction[2] ?? ''];
        $nativeTransfer = ($nativeActionEvent['protocol_version'] ?? 1) === 2 && in_array($functionCodeName,['GiveItemTo','GiveCapsTo','TakeCapsFromPlayer'],true);
        if ($nativeTransfer) {
            // These arguments were restored from the exact owned intent, not supplied by the receipt or follow-up model.
            $toolArguments = $decodedFuncretPayload['arguments'] ?? null;
            if (!synthNativeTransferParametersValid($toolArguments,$functionCodeName!=='GiveItemTo')) throw new \RuntimeException('action_transfer_arguments_unavailable');
        }
        self::synthLogFuncretResultInfoAction($functionCodeName, $argName,
            $nativeTransfer ? $toolArguments : ($returnFunction[2] ?? ''),
            $returnFunction[3] ?? '');

        if (isset($returnFunction[2])) {
            // Patch. 
            $returnFunction[2] = trim($returnFunction[2]);

            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'SYNTH', "Checking <$functionCodeName> <{$returnFunction[1]}>");

            $followupEnabled = !empty($followupConfig['enabled']);
            $followupPrompt = trim(strval($followupConfig['prompt'] ?? ''));

            if (!$followupEnabled) {
                terminate();

            }

            $useFunctionsAgain = !empty($followupConfig['use_functions_again']);
            $currentFollowupChainDepth = function_exists('synthActionCatalogGetLastIssuedActionFollowupChainDepth')
                ? intval(synthActionCatalogGetLastIssuedActionFollowupChainDepth($functionCodeName))
                : 0;
            $followupChainLimit = function_exists('synthActionCatalogGetFollowupChainLimit')
                ? intval(synthActionCatalogGetFollowupChainLimit())
                : 1;

            if ($useFunctionsAgain && $followupChainLimit > 0 && $currentFollowupChainDepth >= $followupChainLimit) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'SYNTH', "Follow-up action chaining disabled for {$functionCodeName}: depth {$currentFollowupChainDepth} reached limit {$followupChainLimit}");
                $useFunctionsAgain = false;
            }

            if ($followupPrompt !== '') {
                $request = self::synthBuildMetadataFollowupRequest($request, $followupPrompt);

            } else {
                terminate();
            }
            $functionCalled[] = array(
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [
                    array(
                        "id" => $lastCallId,
                        "type" => "function",
                        "function" => ["name" => $functionDisplayName, "arguments" => json_encode(
                            $toolArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]
                    )
                ]
            );

        } else {
            $functionCalled[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => [[
                'id' => $lastCallId, 'type' => 'function', 'function' => ['name' => $functionDisplayName,
                    'arguments' => json_encode([$argName => ''], JSON_THROW_ON_ERROR)],
            ]]];
        }

        $debugNotificationText = self::synthSanitizeDebugNotificationText($returnFunction[3] ?? '');
        if ($debugNotificationText !== '' && self::synthActionShouldEmitDebugNotification($functionCodeName)) {
            $notificationSpeaker = trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''));
            if ($notificationSpeaker === '') {
                $notificationSpeaker = 'The Narrator';
            }

            synth_buffer_command_response_line($notificationSpeaker, "DebugNotification", ["message" => $debugNotificationText]);
        }

        $actionToolResult = ['role' => 'tool', 'content' => "{$returnFunction[3]}", 'tool_call_id' => "$lastCallId"];
        if (($nativeActionEvent['protocol_version'] ?? 1) === 2) {
            // Keep the bound effective outcome (including unavailable inventory) with its exact tool pair.
            $actionToolResult['_synth_action_status'] = $decodedFuncretPayload['status'];
        }
        $returnFunctionArray[] = $actionToolResult;

        $returnFunctionArray[] = array('role' => $LAST_ROLE, 'content' => $request);


        $contextData = array_merge($head, ($contextDataFull), $functionCalled, $returnFunctionArray);

        file_put_contents(dirname(__DIR__, 2) . ("/log/context_for_" . \Synth\Bootstrap::config('SYNTH_NAME') . "_after_func.txt"), print_r($contextData, true));

        if ($useFunctionsAgain) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
            \Synth\Bootstrap::config("FUNCTIONS");
            \Synth\Bootstrap::set('FUNCTIONS_FORCE_CALL', "auto");
            \Synth\Bootstrap::set('FOLLOWUP_CHAIN_NEXT_DEPTH', $currentFollowupChainDepth + 1);
        } else {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            \Synth\Bootstrap::forget('FOLLOWUP_CHAIN_NEXT_DEPTH');
        }

        return $contextData;
    }

    private static function synthActionShouldEmitDebugNotification($functionCodeName)
    {
        if (!function_exists('synthGetActionCatalogRow')) {
            return false;
        }

        $row = synthGetActionCatalogRow($functionCodeName);
        if (!is_array($row)) {
            return false;
        }

        $metadata = $row['metadata'] ?? [];
        if (!is_array($metadata)) {
            return false;
        }

        return !empty($metadata['debug_notification']) || !empty($metadata['top_left_notification']);
    }

    private static function synthSanitizeDebugNotificationText($text)
    {
        $text = str_replace(["\r", "\n"], ' ', strval($text));
        $text = str_replace('@', ' at ', $text);
        $text = str_replace('|', '/', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim(strval($text));
    }

    private static function synthBuildMetadataFollowupRequest($requestText, $promptText)
    {
        $requestText = trim(strval($requestText));
        $promptText = trim(strval($promptText));
        if ($promptText === '') {
            return $requestText;
        }
        if ($requestText === '') {
            return "({$promptText})";
        }

        return "({$promptText}) {$requestText}";
    }

    private static function synthShouldSkipFuncretInfoActionLog($functionCodeName)
    {
        $functionCodeName = trim(strval($functionCodeName));
        if ($functionCodeName === '') {
            return true;
        }

        if (function_exists('isNarratorPrivateActionName') && isNarratorPrivateActionName($functionCodeName)) {
            return true;
        }

        return function_exists('synthActionCatalogMetadataFlagEnabled')
            && synthActionCatalogMetadataFlagEnabled($functionCodeName, 'suppress_placeholder_infoaction');
    }

    private static function synthLogFuncretResultInfoAction($functionCodeName, $argName, $argValue, $resultText)
    {
        if (!function_exists('logEvent') || !function_exists('synthBuildFuncretResultInfoActionMessage')) {
            return false;
        }

        $native=\Synth\Bootstrap::requestEvent()['json']??[];
        if (($native['protocol_version']??1)===2 && ($native['type']??'')==='action_result'
            && in_array($functionCodeName,['WaitHere','wait_here','ReleaseWait','release_wait'],true))return false;

        if (self::synthShouldSkipFuncretInfoActionLog($functionCodeName)) {
            return false;
        }

        $message = synthBuildFuncretResultInfoActionMessage($functionCodeName, $argName, $argValue, $resultText);
        if ($message === '') {
            return false;
        }

        $gameRequestCopy = \Synth\Bootstrap::gameRequest() ?? [];
        if (!is_array($gameRequestCopy)) {
            return false;
        }

        $gameRequestCopy[0] = "infoaction";
        $gameRequestCopy[3] = $message;
        logEvent($gameRequestCopy);
        return true;
    }
}

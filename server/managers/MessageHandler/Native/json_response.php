<?php
require_once dirname(__DIR__, 3) . '/lib/autoload.php';
    require_once(dirname(__DIR__, 3)."/managers/CharacterManager/Native/emote_moods.php");

    $FUNC_LIST = &\Synth\Bootstrap::ref('FUNC_LIST');
    $responseTemplate = &\Synth\Bootstrap::ref('responseTemplate');
    $structuredOutputTemplate = &\Synth\Bootstrap::ref('structuredOutputTemplate');
    $grammar = &\Synth\Bootstrap::ref('grammar');
    $FUNC_LIST=[];
    $responseTemplate=[];
    $structuredOutputTemplate=array();
    $grammar = "";

    if (!function_exists('synthIsDirectNarratorDialogue')) {
        function synthIsDirectNarratorDialogue() {
            if (\Synth\Bootstrap::has('DIRECT_NARRATOR_DIALOGUE')) {
                return (bool)\Synth\Bootstrap::config("DIRECT_NARRATOR_DIALOGUE");
            }

            return isset(\Synth\Bootstrap::gameRequest()[0]) && \Synth\Bootstrap::gameRequest()[0] === "narrator_inputtext";
        }
    }

    if (!function_exists('synthIsVisionRequest')) {
        function synthIsVisionRequest() {
            return isset(\Synth\Bootstrap::gameRequest()[0]) && \Synth\Bootstrap::gameRequest()[0] === "vision";
        }
    }

    if (!function_exists('synthShouldExposePromptActions')) {
        function synthShouldExposePromptActions() {
            if (synthIsVisionRequest()) {
                return false;
            }

            if (synthIsDirectNarratorDialogue()) {
                return true;
            }

            return \Synth\Bootstrap::has('FUNCTIONS_ARE_ENABLED') && \Synth\Bootstrap::config("FUNCTIONS_ARE_ENABLED");
        }
    }

    if (!function_exists('synthApplyJsonTemplateHooks')) {
        function synthApplyJsonTemplateHooks() {
            if (\Synth\Bootstrap::has('HOOKS') && isset(\Synth\Bootstrap::config('HOOKS')["JSON_TEMPLATE"]) && is_array(\Synth\Bootstrap::config("HOOKS")["JSON_TEMPLATE"])) {
                foreach (\Synth\Bootstrap::config("HOOKS")["JSON_TEMPLATE"] as $hook) {
                    call_user_func($hook);
                }
            }
            // Extension filter (API 1.1 dialogue.response.schema): may add fields to the answer format, never change one.
            require_once dirname(__DIR__, 3).'/managers/ExtensionManager/ExtensionManager.php';
            $schemaFields = is_array(\Synth\Bootstrap::config("responseTemplate")) ? \Synth\Bootstrap::config("responseTemplate") : [];
            $schemaResult = \Synth\Managers\ExtensionManager\ExtensionManager::filterHook(\Synth\Managers\ExtensionManager\Hooks::DIALOGUE_RESPONSE_SCHEMA, ['fields' => $schemaFields]);
            foreach (array_diff_key($schemaResult['fields'], $schemaFields) as $schemaName => $schemaDescription) {
                \Synth\Bootstrap::setAt('responseTemplate', $schemaName, $schemaDescription);
            }
            // NPC private thoughts (managers/PrivateThoughts): asks for internal_thought only when the setting is on.
            require_once dirname(__DIR__, 3).'/managers/PrivateThoughts/PrivateThoughts.php';
            try {
                \Synth\Managers\PrivateThoughts\PrivateThoughts::addToReplyFormat();
            } catch (\Throwable $exception) {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'PrivateThoughts', 'Reply format not extended (' . $exception::class . ').');
            }
        }
    }

    if (!function_exists('synthEnsureRecursiveRequireHelper')) {
        function synthEnsureRecursiveRequireHelper() {
            if (!function_exists('requireFilesRecursively')) {
                require_once(dirname(__DIR__, 3).DIRECTORY_SEPARATOR."lib".DIRECTORY_SEPARATOR."data_functions.php");
            }
        }
    }

    if (!function_exists('synthRefreshJsonResponseState')) {
        function synthRefreshJsonResponseState($loadExtensionCustomizers = false) {
            $FUNC_LIST = &\Synth\Bootstrap::ref('FUNC_LIST');
            $responseTemplate = &\Synth\Bootstrap::ref('responseTemplate');
            $structuredOutputTemplate = &\Synth\Bootstrap::ref('structuredOutputTemplate');
            $grammar = &\Synth\Bootstrap::ref('grammar');

            $FUNC_LIST = [];
            $responseTemplate = [];
            $structuredOutputTemplate = array();
            $grammar = "";

            setActions();
            setResponseTemplate();
            setStructuredOutputTemplate();
            setGBNFGrammar();

            synthApplyJsonTemplateHooks();
        }
    }

    if (!function_exists('synthGetNarratorJsonResponseStateSummary')) {
        function synthGetNarratorJsonResponseStateSummary(): array
        {
            $actionTemplate = trim(strval(\Synth\Bootstrap::config("responseTemplate")["action"] ?? ""));
            $funcList = array_values(array_filter(
                is_array(\Synth\Bootstrap::config("FUNC_LIST") ?? null) ? \Synth\Bootstrap::config("FUNC_LIST") : [],
                function ($value) {
                    return trim(strval($value)) !== "";
                }
            ));

            $structuredActionProperty = \Synth\Bootstrap::config("structuredOutputTemplate")["json_schema"]["schema"]["properties"]["action"] ?? null;
            $structuredActionEnum = [];
            if (is_array($structuredActionProperty) && isset($structuredActionProperty["enum"]) && is_array($structuredActionProperty["enum"])) {
                $structuredActionEnum = array_values(array_filter($structuredActionProperty["enum"], function ($value) {
                    return trim(strval($value)) !== "";
                }));
            }

            $hasOnlyTalkAction = count($funcList) === 1 && strcasecmp($funcList[0], "Talk") === 0;

            $needsRefresh = synthIsDirectNarratorDialogue() && (
                empty(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'))
                || empty($funcList)
                || $actionTemplate === ""
                || strcasecmp($actionTemplate, "Talk") === 0
                || empty($structuredActionEnum)
                || $hasOnlyTalkAction
            );

            return [
                "request" => strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? ''))),
                "direct_flag" => !empty(\Synth\Bootstrap::config('DIRECT_NARRATOR_DIALOGUE')) ? '1' : '0',
                "synth" => strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''),
                "func_count" => count($funcList),
                "prompt_actions_len" => strlen(strval(\Synth\Bootstrap::config("PROMPT_ACTIONS_LIST") ?? "")),
                "response_action" => $actionTemplate,
                "structured_action_count" => count($structuredActionEnum),
                "has_only_talk_action" => $hasOnlyTalkAction,
                "needs_refresh" => $needsRefresh,
            ];
        }
    }

    if (!function_exists('synthFormatNarratorJsonResponseStateSummary')) {
        function synthFormatNarratorJsonResponseStateSummary(?array $summary = null): string
        {
            $summary = $summary ?? synthGetNarratorJsonResponseStateSummary();

            return "request=" . strval($summary["request"] ?? '') .
                " direct_flag=" . strval($summary["direct_flag"] ?? '0') .
                " synth=" . strval($summary["synth"] ?? '') .
                " func_count=" . strval($summary["func_count"] ?? 0) .
                " prompt_actions_len=" . strval($summary["prompt_actions_len"] ?? 0) .
                " response_action=" . strval($summary["response_action"] ?? '') .
                " structured_action_count=" . strval($summary["structured_action_count"] ?? 0) .
                " has_only_talk_action=" . (!empty($summary["has_only_talk_action"]) ? '1' : '0');
        }
    }

    if (!function_exists('synthNarratorJsonResponseNeedsRefresh')) {
        function synthNarratorJsonResponseNeedsRefresh(): bool
        {
            if (!synthIsDirectNarratorDialogue()) {
                return false;
            }

            $summary = synthGetNarratorJsonResponseStateSummary();
            return !empty($summary["needs_refresh"]);
        }
    }

    if (!function_exists('synthEnsureNarratorJsonResponseState')) {
        function synthEnsureNarratorJsonResponseState($logContext = 'JSON_RESPONSE')
        {
            if (!function_exists('synthRefreshJsonResponseState')) {
                return;
            }

            $requestType = strtolower(trim(strval(\Synth\Bootstrap::gameRequest()[0] ?? '')));
            $directNarratorDialogue = synthIsDirectNarratorDialogue();
            if (!$directNarratorDialogue) {
                if ($requestType === 'narrator_inputtext' || strcasecmp(trim(strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? '')), 'The Narrator') === 0) {
                    Logger::warn("[{$logContext}] Skipping narrator JSON refresh because synthIsDirectNarratorDialogue() is false (" . synthFormatNarratorJsonResponseStateSummary() . ")");
                }
                return;
            }

            $stateSummary = synthGetNarratorJsonResponseStateSummary();
            if (empty($stateSummary["needs_refresh"])) {
                return;
            }

            Logger::warn("[{$logContext}] Rebuilding narrator JSON response state because prompt actions/schema were incomplete (" . synthFormatNarratorJsonResponseStateSummary($stateSummary) . ")");
            synthRefreshJsonResponseState();
            $stateSummary = synthGetNarratorJsonResponseStateSummary();
            if (!empty($stateSummary["needs_refresh"])) {
                Logger::warn("[{$logContext}] Narrator JSON response state still incomplete after rebuild (" . synthFormatNarratorJsonResponseStateSummary($stateSummary) . ")");
            }
        }
    }

    if (!function_exists('buildFunctionExecutionContextFromResponse')) {
        require_once(dirname(__DIR__, 2) . "/ActionsManager/Native/functions.php");
    }

    // specify the available actions which will be made available in the context
    if (!function_exists('setActions')) {
    Function setActions() {
        $promptCharacterName = function_exists('synthGetPromptCharacterName')
            ? synthGetPromptCharacterName()
            : (\Synth\Bootstrap::config("SYNTH_NAME") ?? 'The Narrator');
        // Initialize actions list
        \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', "");
        \Synth\Bootstrap::set('COMMAND_PROMPT_FUNCTIONS', \Synth\Bootstrap::config("COMMAND_PROMPT_FUNCTIONS") ?? "");
        \Synth\Bootstrap::set('FUNCTIONS', is_array(\Synth\Bootstrap::config("FUNCTIONS") ?? null) ? \Synth\Bootstrap::config("FUNCTIONS") : []);
        \Synth\Bootstrap::set('ENABLED_FUNCTIONS', is_array(\Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? null) ? \Synth\Bootstrap::config("ENABLED_FUNCTIONS") : []);
        \Synth\Bootstrap::set('FUNCTION_PARM_INSPECT', is_array(\Synth\Bootstrap::config("FUNCTION_PARM_INSPECT") ?? null) ? \Synth\Bootstrap::config("FUNCTION_PARM_INSPECT") : []);
        \Synth\Bootstrap::set('FUNCTION_PARM_MOVETO', is_array(\Synth\Bootstrap::config("FUNCTION_PARM_MOVETO") ?? null) ? \Synth\Bootstrap::config("FUNCTION_PARM_MOVETO") : []);
        
        // Narration-style requests should not browse the full action catalog, but
        // they still need a stable Talk action in the response schema.
        if (\Synth\Bootstrap::has('gameRequest') && in_array(\Synth\Bootstrap::gameRequest()[0], ["narration", "vision"], true)) {
            \Synth\Bootstrap::set('FUNC_LIST', ["Talk"]);
            return;
        }

        $shouldExposePromptActions = synthShouldExposePromptActions();
        if ($shouldExposePromptActions && empty(\Synth\Bootstrap::config('FUNCTIONS_ARE_ENABLED'))) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
        }

        // Build actions list separately (not in PROMPT_HEAD)
        if ($shouldExposePromptActions) {
            \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', "\n<available_actions_list>\n");
            \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . (\Synth\Bootstrap::config("COMMAND_PROMPT_FUNCTIONS")));
            
            $actionRowsStart = strlen(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'));
            $actionRows = [];
            foreach (\Synth\Bootstrap::config("FUNCTIONS") as $index => $function) {
                if (!$function) {
                    continue;
                }
                
                $fname=getFunctionCodeName($function["name"]);

                if (!synth_jev_action_code_allowed(strval($fname))) continue;

                if (!in_array($fname,\Synth\Bootstrap::config("ENABLED_FUNCTIONS"))) {
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'FUNCTIONS', "Skipping disabled function: {$function["name"]} <$fname>");
                    continue;
                } else {
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'FUNCTIONS', "NOT Skipping function: {$function["name"]} <$fname>");
                }

                $actionDescription = function_exists('synthGetPromptActionDescription')
                    ? synthGetPromptActionDescription($fname, $function["description"] ?? '')
                    : strval($function["description"] ?? '');

                \Synth\Bootstrap::append('FUNC_LIST', $function["name"]);
                $actionRowStart = strlen(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'));
                if ($fname == "Attack") {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription})"));
                    $attackTargets=\Synth\Bootstrap::config("FUNCTION_PARM_INSPECT");
                    $attackEvent=\Synth\Bootstrap::requestEvent()['json'] ?? [];
                    if (($attackEvent['protocol_version'] ?? 1)===2) {
                        require_once dirname(__DIR__, 3).'/managers/ActionsManager/Native/synth_attack_actions.php';
                        $attackContext=synth_protocol_current_context(\Synth\Bootstrap::db(),$attackEvent);
                        $attackActor=$attackContext ? synth_protocol_response_actor_identity(\Synth\Bootstrap::db(),$attackEvent,$attackContext) : null;
                        $attackTargets=$attackActor ? array_column(synth_attack_targets($attackContext,$attackActor),'display_name') : [];
                    }
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("(available targets: ".implode(",",$attackTargets)."; choose one exact name, otherwise do not attack)"));
                } else if ($fname == "GiveCapsTo") {
                    require_once(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "data_functions.php");
                    $nativeCaps = (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2;
                    $capsAmount = !$nativeCaps && function_exists('getCapsFromMetadata') ? getCapsFromMetadata() : '';
                    $capsText = $nativeCaps ? ' Use only your owned observed Fallout4.esm MISC 0x0000000F inventory count; unavailable is unknown, not zero.'
                        : (trim(strval($capsAmount)) !== '' ? " You currently have {$capsAmount} caps." : "");
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}).{$capsText} Put the recipient in 'target' and the caps amount in 'amount'."));
                } else if ($fname == "TakeCapsFromPlayer") {
                    $paymentTarget = (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2
                        ? " Put the captured player in 'target'; use only that player's observed caps inventory, not your own. Unavailable is unknown, not zero." : '';
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Only after the player agrees. Put the caps amount in 'amount'.{$paymentTarget}"));
                } else if ($fname == "Consume") {
                \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Put the exact item name from <inventory> in the 'target' field. Only use this for food, drinks, chems, or aid items already in inventory. Leave 'item' blank unless you need it as a fallback copy of the same item name. The spoken reply for this action happens after the item is consumed, so use it only when {$promptCharacterName} is actually going to use that item."));
                } else if ($fname == "Barter") {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("
AVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Put the player in 'target', the exact item name from your own <inventory> in 'item', and the price in caps as a whole number in 'amount'. Offer only an item you carry, one unit, at a fair price. Your spoken line is the pitch; the player confirms in a box."));
                } else if ($fname == "GiveItemTo") {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Put the recipient in 'target', exact inventory item name in 'item', and quantity in 'amount'."));
                } else if ($fname == "PickupItem") {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Put the exact nearby item RefID:ItemName in 'item'."));
                } else if ($fname == "TravelTo") {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription}). Put the destination location in 'target' or 'location'."));
                } else {
                    \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: {$function["name"]} ({$actionDescription})"));
                }
                $actionRows[] = [strval($fname), substr(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'), $actionRowStart)];
            }
            if (\Synth\Bootstrap::config('ACTIONS_FAMILY_LINES')) {
                \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', substr(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'), 0, $actionRowsStart)
                    . \Synth\Managers\ActionsManager\ActionFamilyLines::fold($actionRows));
            }
            
            $jevPolicy = synth_jev_action_policy();
            // A combat action decided before the reply (CombatDecideFirst) has its own note in the prompt.
            if ($jevPolicy !== null && empty($jevPolicy['combat_first'])) {
                $selectedName = $jevPolicy['code'] === 'Talk' ? 'Talk' : getFunctionDisplayName($jevPolicy['code']);
                \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nThe current player intent was classified as "
                    .json_encode($selectedName, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                    .". Use that action if willing and its exact arguments are known; otherwise use Talk and explain or ask. "
                    ."A requested action has not run yet. Never claim success before an action result."));
            }
            \Synth\Bootstrap::set('PROMPT_ACTIONS_LIST', \Synth\Bootstrap::config('PROMPT_ACTIONS_LIST') . ("\nAVAILABLE ACTION: Talk (default action, used when no other action is suitable)\n</available_actions_list>"));
            \Synth\Bootstrap::append('FUNC_LIST', "Talk");
            shuffle(\Synth\Bootstrap::ref('FUNC_LIST'));
        }
    }
    }

    // specify the json object that will be requested from the LLM (via prompt, not enforced)
    if (!function_exists('setResponseTemplate')) {
    Function setResponseTemplate() {
        $promptCharacterName = function_exists('synthGetPromptCharacterName')
            ? synthGetPromptCharacterName()
            : (\Synth\Bootstrap::config("SYNTH_NAME") ?? 'The Narrator');
        $moods=normalizeEmoteMoods(\Synth\Bootstrap::config("EMOTEMOODS") ?? "");
        shuffle($moods);
        $moodDescription = empty($moods)
            ? "choose exactly one mood while speaking, never combine moods"
            : "choose exactly one mood while speaking from this list, never combine moods: ".implode("|", $moods);
    
        // Auto-detect language from TTS config if LLM_LANG not set
        if (!\Synth\Bootstrap::has('LLM_LANG') && \Synth\Bootstrap::has('LANG_LLM_XTTS') && \Synth\Bootstrap::config("LANG_LLM_XTTS")) {
            if (isset(\Synth\Bootstrap::config('TTS')["XTTSFASTAPI"]["language"])) {
                \Synth\Bootstrap::set('LLM_LANG', \Synth\Bootstrap::config("TTS")["XTTSFASTAPI"]["language"]);
            } elseif (isset(\Synth\Bootstrap::config('TTS')["OMNIVOICE"]["language"])) {
                \Synth\Bootstrap::set('LLM_LANG', \Synth\Bootstrap::config("TTS")["OMNIVOICE"]["language"]);
            } elseif (isset(\Synth\Bootstrap::config('TTS')["CHATTERBOX"]["language"])) {
                \Synth\Bootstrap::set('LLM_LANG', \Synth\Bootstrap::config("TTS")["CHATTERBOX"]["language"]);
            } elseif (isset(\Synth\Bootstrap::config('TTS')["POCKETTTS"]["language"])) {
                \Synth\Bootstrap::set('LLM_LANG', \Synth\Bootstrap::config("TTS")["POCKETTTS"]["language"]);
            }
        }
    
        // Build listener description - for rechat events, encourage addressing the previous speaker
        $listenerDesc = "specify who {$promptCharacterName} is talking to, comma separated, max two listeners, in addressing order";
        if (synthIsVisionRequest()) {
            $listenerDesc = "leave blank unless {$promptCharacterName} directly addresses someone while explaining the current scene";
        } elseif (
            \Synth\Bootstrap::has('gameRequest') &&
            (
                (function_exists('synthIsStrictResponsePromptContext') && synthIsStrictResponsePromptContext()) ||
                in_array(\Synth\Bootstrap::gameRequest()[0], ["rechat"], true)
            )
        ) {
            $listenerDesc = function_exists('synthLoadManagedRechatListenerPrompt')
                ? synthLoadManagedRechatListenerPrompt()
                : "specify who {$promptCharacterName} is talking to. Address whoever just spoke - can be any person in the conversation.";
        }
    
        // Determine message description based on inline narration mode.
        $inlineNarrationMode = strtolower(trim((string)(\Synth\Bootstrap::config("INLINE_NARRATION_MODE") ?? '')));
        if (!in_array($inlineNarrationMode, ['disabled', 'narrator', 'npc', 'text_only'], true)) {
            $inlineNarrationMode = 'disabled';
        }
        if (synthIsDirectNarratorDialogue()) {
            $inlineNarrationMode = 'disabled';
        }
        $inlineNarrationEnabled = $inlineNarrationMode !== 'disabled';
        $messageDescription = "lines of dialogue";
        if (synthIsVisionRequest()) {
            $messageDescription = ("{$promptCharacterName}'s spoken explanation of the current scene. Describe only what is visibly present right now through " . \Synth\Bootstrap::config('PLAYER_NAME') . "'s eyes, focusing on people, environment, objects, and immediate activity. Do not continue unrelated conversation, do not answer stale dialogue, and do not invent unseen details.");
        } elseif ($inlineNarrationEnabled) {
            $messageDescription = "If needed, start with one brief third-person narration block in single asterisks, then put {$promptCharacterName}'s spoken text after it. Example: *She smiles* It's good to see you again, my friend! Do not wrap the entire reply in asterisks, and keep spoken dialogue outside the asterisks.";
        } elseif (synthIsDirectNarratorDialogue()) {
            $messageDescription = ("plain spoken dialogue addressed directly to " . \Synth\Bootstrap::config('PLAYER_NAME') . ". Keep the spoken reply consistent with the chosen narrator action when you use one. Do not include third-person narration, scene description, stage directions, or text in asterisks.");
        }
    
        if (isset(\Synth\Bootstrap::config('FEATURES')["MISC"]["JSON_DIALOGUE_FORMAT_REORDER"])&&(\Synth\Bootstrap::config("FEATURES")["MISC"]["JSON_DIALOGUE_FORMAT_REORDER"])) {
            if (\Synth\Bootstrap::has('LANG_LLM_XTTS')&&(\Synth\Bootstrap::config("LANG_LLM_XTTS"))) {
                \Synth\Bootstrap::set('responseTemplate', [
                    "character"=>\Synth\Bootstrap::config("SYNTH_NAME"),
                    "listener"=>$listenerDesc,
                    "message"=>$messageDescription,
                    "mood"=>$moodDescription,
                    "action"=>implode("|",\Synth\Bootstrap::config("FUNC_LIST")),
                    "target"=>"action target actor, #PLAYER_NAME#, PLAYER, me, or destination. Required for Attack, Follow, MoveTo, GiveItemTo, GiveCapsTo, Inspect, TravelTo, and similar target-based actions. For Consume, use the exact inventory item name in target. Leave blank when the chosen action does not need a target.",
                    "item"=>"exact inventory item name for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem, or optional caps amount fallback for GiveCapsTo. Leave blank when the chosen action does not need an item.",
                    "amount"=>"caps amount or item quantity when the chosen action supports it. Required for GiveCapsTo or TakeCapsFromPlayer when an amount is known. Optional when action is GiveItemTo or TakeItemFromPlayer. Use a positive integer when needed.",
                    "lang"=>\Synth\Bootstrap::has('LLM_LANG')?\Synth\Bootstrap::config("LLM_LANG"):"en|es|fr|de|it|pt|ru|zh-cn|ja|ko|ar|pl|tr|cs|nl|hu|hi",
                ]);
            } else {
                \Synth\Bootstrap::set('responseTemplate', [
                    "character"=>\Synth\Bootstrap::config("SYNTH_NAME"),
                    "listener"=>$listenerDesc,
                    "message"=>$messageDescription,
                    "mood"=>$moodDescription,
                    "action"=>implode("|",\Synth\Bootstrap::config("FUNC_LIST")),
                    "target"=>"action target actor, #PLAYER_NAME#, PLAYER, me, or destination. Required for Attack, Follow, MoveTo, GiveItemTo, GiveCapsTo, Inspect, TravelTo, and similar target-based actions. For Consume, use the exact inventory item name in target. Leave blank when the chosen action does not need a target.",
                    "item"=>"exact inventory item name for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem, or optional caps amount fallback for GiveCapsTo. Leave blank when the chosen action does not need an item.",
                    "amount"=>"caps amount or item quantity when the chosen action supports it. Required for GiveCapsTo or TakeCapsFromPlayer when an amount is known. Optional when action is GiveItemTo or TakeItemFromPlayer. Use a positive integer when needed."
                ]);
            }
        } else {
            if (\Synth\Bootstrap::has('LANG_LLM_XTTS')&&(\Synth\Bootstrap::config("LANG_LLM_XTTS"))) {
                \Synth\Bootstrap::set('responseTemplate', [
                    "character"=>\Synth\Bootstrap::config("SYNTH_NAME"),
                    "listener"=>$listenerDesc,
                    "mood"=>$moodDescription,
                    "action"=>implode("|",\Synth\Bootstrap::config("FUNC_LIST")),
                    "target"=>"action target actor, #PLAYER_NAME#, PLAYER, me, or destination. Required for Attack, Follow, MoveTo, GiveItemTo, GiveCapsTo, Inspect, TravelTo, and similar target-based actions. For Consume, use the exact inventory item name in target. Leave blank when the chosen action does not need a target.",
                    "item"=>"exact inventory item name for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem, or optional caps amount fallback for GiveCapsTo. Leave blank when the chosen action does not need an item.",
                    "amount"=>"caps amount or item quantity when the chosen action supports it. Required for GiveCapsTo or TakeCapsFromPlayer when an amount is known. Optional when action is GiveItemTo or TakeItemFromPlayer. Use a positive integer when needed.",
                    "lang"=>\Synth\Bootstrap::has('LLM_LANG')?\Synth\Bootstrap::config("LLM_LANG"):"en|es|fr|de|it|pt|ru|zh-cn|ja|ko|ar|pl|tr|cs|nl|hu|hi",
                    "message"=>$messageDescription
                ]);
            } else {
                \Synth\Bootstrap::set('responseTemplate', [
                    "character"=>\Synth\Bootstrap::config("SYNTH_NAME"),
                    "listener"=>$listenerDesc,
                    "mood"=>$moodDescription,
                    "action"=>implode("|",\Synth\Bootstrap::config("FUNC_LIST")),
                    "target"=>"action target actor, #PLAYER_NAME#, PLAYER, me, or destination. Required for Attack, Follow, MoveTo, GiveItemTo, GiveCapsTo, Inspect, TravelTo, and similar target-based actions. For Consume, use the exact inventory item name in target. Leave blank when the chosen action does not need a target.",
                    "item"=>"exact inventory item name for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem, or optional caps amount fallback for GiveCapsTo. Leave blank when the chosen action does not need an item.",
                    "amount"=>"caps amount or item quantity when the chosen action supports it. Required for GiveCapsTo or TakeCapsFromPlayer when an amount is known. Optional when action is GiveItemTo or TakeItemFromPlayer. Use a positive integer when needed.",
                    "message"=>$messageDescription
                ]);
            }
        }

        // emotions expression:
        if (\Synth\Bootstrap::has('use_emotions_expression') && \Synth\Bootstrap::config('use_emotions_expression')) {
            if (!array_key_exists("emotion", \Synth\Bootstrap::config("responseTemplate"))) {
                \Synth\Bootstrap::setAt('responseTemplate', "emotion", "calm|surprised|aroused|desire|love|happy|amusement|gratitude|proud|anxious|fearful|panic|grieving|envious|jealous|sad|disappointed|ashamed|angry|offended|disgusted|sarcastic");
            }
            if (!array_key_exists("emotion_intensity", \Synth\Bootstrap::config("responseTemplate"))) {
                \Synth\Bootstrap::setAt('responseTemplate', "emotion_intensity", "low|moderate|strong");
            }
        }
        
    }
    }
    
    // for use with openai and openrouter providers that support structured outputs to enforce a json schema
    if (!function_exists('setStructuredOutputTemplate')) {
    Function setStructuredOutputTemplate() {
        $promptCharacterName = function_exists('synthGetPromptCharacterName')
            ? synthGetPromptCharacterName()
            : (\Synth\Bootstrap::config("SYNTH_NAME") ?? 'The Narrator');
        $moods=normalizeEmoteMoods(\Synth\Bootstrap::config("EMOTEMOODS") ?? "");
        shuffle($moods);
        $moodDescription = "choose exactly one mood while speaking, never combine moods";
        $listenerDescription = synthIsVisionRequest()
            ? "leave blank unless {$promptCharacterName} directly addresses someone while explaining the current scene"
            : "specify who {$promptCharacterName} is talking to, comma separated, max two listeners, in addressing order";

        // Determine message description based on inline narration mode.
        $inlineNarrationMode = strtolower(trim((string)(\Synth\Bootstrap::config("INLINE_NARRATION_MODE") ?? '')));
        if (!in_array($inlineNarrationMode, ['disabled', 'narrator', 'npc', 'text_only'], true)) {
            $inlineNarrationMode = 'disabled';
        }
        if (synthIsDirectNarratorDialogue()) {
            $inlineNarrationMode = 'disabled';
        }
        $inlineNarrationEnabled = $inlineNarrationMode !== 'disabled';
        $messageDescription = "lines of {$promptCharacterName}'s dialogue";
        if (synthIsVisionRequest()) {
            $messageDescription = ("{$promptCharacterName}'s spoken explanation of the current scene. Describe only what is visibly present right now through " . \Synth\Bootstrap::config('PLAYER_NAME') . "'s eyes, focusing on people, environment, objects, and immediate activity. Do not continue unrelated conversation, do not answer stale dialogue, and do not invent unseen details.");
        } elseif ($inlineNarrationEnabled) {
            $messageDescription = "If needed, start with one brief third-person narration block in single asterisks, then put {$promptCharacterName}'s spoken text after it. Example: *She smiles* It's good to see you again, my friend! Do not wrap the entire reply in asterisks, and keep spoken dialogue outside the asterisks.";
        } elseif (synthIsDirectNarratorDialogue()) {
            $messageDescription = ("plain spoken dialogue addressed directly to " . \Synth\Bootstrap::config('PLAYER_NAME') . ". Keep the spoken reply consistent with the chosen narrator action when you use one. Do not include third-person narration, scene description, stage directions, or text in asterisks.");
        }

        \Synth\Bootstrap::set('structuredOutputTemplate', array(
            "type" => "json_schema",
            "json_schema" => array(
                "name" => "response",
                "schema" => array(
                    "type" => "object",
                    "properties" => array(
                        "character" => array(
                            "type" => "string",
                            "description" => $promptCharacterName
                        ),
                        "listener" => array(
                            "type" => "string",
                            "description" => $listenerDescription,
                        ),
                        "message" => array(
                            "type" => "string",
                            "description" => $messageDescription
                        ),
                        "mood" => empty($moods) ?
                            array(
                                "type" => "string",
                                "description" => $moodDescription
                            ) :
                            array(
                                "type" => "string",
                                "description" => $moodDescription,
                                "enum" => $moods
                            ),
                        "action" => empty(\Synth\Bootstrap::config('FUNC_LIST')) ? 
                            array(
                                "type" => "string",
                                "description" => "a valid action (refer to available actions list)"
                            ) :
                            array(
                                "type" => "string",
                                "description" => "a valid action (refer to available actions list)",
                                "enum" => \Synth\Bootstrap::config("FUNC_LIST")
                            ),
                        "target" => array(
                            "type" => "string",
                "description" => "action target actor, #PLAYER_NAME#, PLAYER, me, destination, or exact inventory item name for Consume. Required for Attack, Follow, MoveTo, GiveItemTo, GiveCapsTo, Inspect, TravelTo, and similar target-based actions. Leave blank when the chosen action does not need a target."
                        ),
                        "item" => array(
                            "type" => "string",
                "description" => "exact inventory item name for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem, or optional caps amount fallback for GiveCapsTo. For Consume, leave item blank unless target is empty and item is the same exact inventory item name fallback."
                        ),
                        "amount" => array(
                            "type" => "integer",
                "description" => "caps amount or item quantity when the chosen action supports it. Required for GiveCapsTo or TakeCapsFromPlayer when an amount is known. Optional when action is GiveItemTo or TakeItemFromPlayer. Use a positive integer."
                        )
                    ),
                    "required" => [
                        "character",
                        "listener",
                        "message",
                        "mood",
                        "action",
                        "target",
                        "item"
                    ],
                    "additionalProperties" => false
                ),
                "strict" => true
            )
        ));

        if (function_exists('synth_protocol_supports_caps_transfer')
            && synth_protocol_supports_caps_transfer(\Synth\Bootstrap::requestEvent()['json'] ?? [])) {
            \Synth\Bootstrap::setPath('structuredOutputTemplate', ['json_schema', 'schema', 'properties', 'item', 'description'], 'Exact inventory item for GiveItemTo or TakeItemFromPlayer or Consume, exact nearby RefID:ItemName for PickupItem. '
                .'For Consume, leave blank unless target is empty and item is its exact inventory fallback. '
                .'For GiveCapsTo or TakeCapsFromPlayer, this shared speech field must be the empty string; it is never an amount fallback.');
            \Synth\Bootstrap::setPath('structuredOutputTemplate', ['json_schema', 'schema', 'properties', 'amount', 'description'], 'Required for GiveCapsTo or TakeCapsFromPlayer: integer 1..1000000, no more than the donor\'s owned observed caps count. Optional quantity for GiveItemTo or TakeItemFromPlayer.');
        }

        if (\Synth\Bootstrap::has('LANG_LLM_XTTS')&&(\Synth\Bootstrap::config("LANG_LLM_XTTS"))) {
            if (\Synth\Bootstrap::has('LLM_LANG')) {

                \Synth\Bootstrap::setPath('structuredOutputTemplate', ["json_schema", "schema", "properties"], array_merge(
                    \Synth\Bootstrap::config("structuredOutputTemplate")["json_schema"]["schema"]["properties"], array(
                        "lang" => array(
                            "type" => "string",
                            "description" => ("Language to use. Must be " . \Synth\Bootstrap::config('LLM_LANG'))
                        )
                    )));
                \Synth\Bootstrap::appendPath('structuredOutputTemplate', ["json_schema", "schema", "required"], "lang");
            } else {
                \Synth\Bootstrap::setPath('structuredOutputTemplate', ["json_schema", "schema", "properties"], array_merge(
                    \Synth\Bootstrap::config("structuredOutputTemplate")["json_schema"]["schema"]["properties"], array(
                        "lang" => array(
                            "type" => "string",
                            "description" => "Language to use"
                        )
                    )));
                \Synth\Bootstrap::appendPath('structuredOutputTemplate', ["json_schema", "schema", "required"], "lang");    
            }

        }

        // emotions expression:
        if (\Synth\Bootstrap::has('use_emotions_expression') && \Synth\Bootstrap::config('use_emotions_expression')) {
            \Synth\Bootstrap::setPath('structuredOutputTemplate', ["json_schema", "schema", "properties"], array_merge(
                \Synth\Bootstrap::config("structuredOutputTemplate")["json_schema"]["schema"]["properties"], array(
                    "emotion" => array(
                        "type" => "string",
                        "description" => "The emotion expressed."
                    ),
                    "emotion_intensity" => array(
                        "type" => "string",
                        "description" => "The intensity of the emotion expressed, possible values 'low', 'moderate' or 'strong'."
                    )
                )));
            \Synth\Bootstrap::appendPath('structuredOutputTemplate', ["json_schema", "schema", "required"], "emotion");
            \Synth\Bootstrap::appendPath('structuredOutputTemplate', ["json_schema", "schema", "required"], "emotion_intensity");
        }
        
    }
    }

    // sets the grammar used by koboldcpp
    if (!function_exists('setGBNFGrammar')) {
    Function setGBNFGrammar() {
        // build the string for moods
        // should look like: ("\"playful\"" | "\"default\"" | ...)
        $moods=normalizeEmoteMoods(\Synth\Bootstrap::config("EMOTEMOODS") ?? "");
        shuffle($moods);

        $moods_quoted = [];
        foreach ($moods as $n=>$mood) {
            $moods_quoted[] = '"\"'.$mood.'\""';
        }
        $moods_str = "(".implode(' | ', $moods_quoted).")";

        if (sizeof($moods) == 0) {
            $moods_str = "string";
        }

        // build the string for actions
        // should look like: ("\"Talk\"" | "\"Attack\"" | ...)
        $actions_quoted = [];
        foreach (\Synth\Bootstrap::config("FUNC_LIST") as $n=>$action) {
            $actions_quoted[] = '"\"'.$action.'\""';
        }
        $actions_str = "(".implode(' | ', $actions_quoted).")";

        if (sizeof(\Synth\Bootstrap::config("FUNC_LIST")) == 0) {
            $actions_str = "string";
        }

        // using a quoted heredoc to avoid having to escape everything
        \Synth\Bootstrap::set('grammar', <<<'EOD'
        root ::= "{" ws root-character "," ws root-listener "," ws root-message "," ws root-mood "," ws root-action "," ws root-target "," ws root-item "," ws root-amount "}" ws
        root-character ::= "\"character\"" ":" ws string
        root-listener ::= "\"listener\"" ":" ws string
        root-message ::= "\"message\"" ":" ws string
        root-mood ::= "\"mood\"" ":" ws {$MOODS}
        root-action ::= "\"action\"" ":" ws {$ACTIONS}
        root-target ::= "\"target\"" ":" ws string
        root-item ::= "\"item\"" ":" ws string
        root-amount ::= "\"amount\"" ":" ws number
        string ::=
        "\"" (
            [^"\\] |
            "\\" (["\\/bfnrt] | "u" [0-9a-fA-F] [0-9a-fA-F] [0-9a-fA-F] [0-9a-fA-F]) # escapes
        )* "\"" ws

        number ::= ("-"? ([0-9] | [1-9] [0-9]*)) ("." [0-9]+)? ([eE] [-+]? [0-9]+)? ws

        # Optional space: by convention, applied in this grammar after literal chars when allowed
        ws ::= ([ \t\n] ws)?
        EOD);

        // replace the mood and action templates with the strings built earlier
        \Synth\Bootstrap::set('grammar', str_replace('{$MOODS}', $moods_str, \Synth\Bootstrap::config("grammar")));
        \Synth\Bootstrap::set('grammar', str_replace('{$ACTIONS}', $actions_str, \Synth\Bootstrap::config("grammar")));
    }
    }

    synthRefreshJsonResponseState(true);

?>

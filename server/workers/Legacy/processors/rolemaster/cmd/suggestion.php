<?php
require_once(__DIR__ . '/../../../../../lib/legacy_logger.php');
require_once(__DIR__ . '/../../../../../drivers/llm/LlmWrapper.php');
require_once(__DIR__ . '/../../../../../managers/ActionsManager/Native/synth_command_payload.php');


\Synth\Bootstrap::set('active_profile', md5("The Narrator"));
\Synth\Bootstrap::set('CURRENT_CONNECTOR', DMgetCurrentModel());
\Synth\Bootstrap::set('SYNTH_NO_EXAMPLES', true); // When no assistant entry in history, will try ti provide a bogus example.



if (!\Synth\Bootstrap::has('CURRENT_CONNECTOR') || (!\Synth\Drivers\Llm\LlmWrapper::hasLegacyConnector(strval(\Synth\Bootstrap::config('CURRENT_CONNECTOR'))))) {
        logMsg(("Choose a LLM model and connector. Used '" . \Synth\Bootstrap::config('CURRENT_CONNECTOR') . "'"),S_LOG_CRITICAL);

    } else {
        logMsg(("Using " . \Synth\Bootstrap::config('CURRENT_CONNECTOR')));

        $contextDataHistoric = DataLastDataExpandedFor("", -50);    // Full context

        $contextDataHistoric =array_merge([["role"=>"user","content"=>"# HISTORIC DIALOGUE AND EVENTS IN CHRONOLOGICAL ORDER"]], $contextDataHistoric);

        $contextDataWorld = DataLastInfoFor("", -2,$includeActorDescriptions=true,$excludeBusy=true);
        $contextDataFull = array_merge($contextDataWorld, $contextDataHistoric);
        $historyData="";


        foreach ($contextDataFull as $element) {

            $historyData.=trim("{$element["content"]}").PHP_EOL.PHP_EOL;

        }


        // Function stuff
        require($enginePath . "managers/ActionsManager/Native/functions_instruction.php");

        if (!function_exists('synthActionCatalogIsActionEnabled') || synthActionCatalogIsActionEnabled("ReturnBackHome")) {
            \Synth\Bootstrap::append('ENABLED_FUNCTIONS', "ReturnBackHome");
            \Synth\Bootstrap::append('FUNCTIONS', \Synth\Bootstrap::config("BASE_FUNCTIONS")["ReturnBackHome"]);
        }

        $fnames=[];
        foreach (\Synth\Bootstrap::config("F_NAMES") as $functionCode=>$functionName) {
            if (in_array($functionCode,\Synth\Bootstrap::config("ENABLED_FUNCTIONS"))) {
                if ($functionCode!="OpenInventory") {
                    $function=findFunctionByName($functionName);
                    if ($function) {
                        $fnames[]=\Synth\Bootstrap::config("F_NAMES")["$functionCode"]." ({$function["description"]})";

                    } else
                        $fnames[]=\Synth\Bootstrap::config("F_NAMES")["$functionCode"];
                    \Synth\Bootstrap::append('FUNCTION_SHORT_LIST', \Synth\Bootstrap::config("F_NAMES")["$functionCode"]);
                }
            }
        }
        if (!\Synth\Bootstrap::config("argv")[3]) {
            $userprompt="";
            $sysprompt="";
        } else {
            $sysprompt=("user request: \"" . \Synth\Bootstrap::config('argv')[3] . "\". (As game director, you now must issue an instruction to any actor to make this wish happen. If user is addressing an actor, use instruction on it)");
            $userprompt="* Fufill the user's request no matter what, even if it means breaking roleplay.";
        }

        $directorSuggestionPrompt = null;
        try {
            $promptData = \Synth\Core\DbManager\Dao\PromptDao::current()->texts('directorSuggestionSystem');
            if ($promptData) {
                $directorSuggestionPrompt = (!empty($promptData['custom_prompt'])) ? $promptData['custom_prompt'] : $promptData['default_prompt'];
            }
        } catch (Exception $e) {
            Logger::warn("Failed to load directorSuggestionSystem from database, using hardcoded fallback: " . $e->getMessage());
        }

        if (!$directorSuggestionPrompt) {
            $directorSuggestionPrompt =
                "You are a game director, and we are roleplaying Fallout in the wasteland. You must create an instruction for an actor to generate new content/events in game.\n\n"
                . "# Examples\n\n"
                . "user request: actor \"a\" leaves the place \n"
                . "{\"instructions\":[{\n"
                . "  \"character\": \"actor a\",\n"
                . "  \"instruction\": \"actor a should say goodbye to everyone, hinting that they may not return for a long time\",\n"
                . "  \"action\": \"ExitLocation\",\n"
                . "  \"target\": \"everyone\",\n"
                . "  \"scene_note\": \"The mood is somber as actor a prepares to leave. Actor b watches in silence, perhaps with regret or longing.\"\n"
                . "},\n"
                . "{\n"
                . "  \"character\": \"actor b\",\n"
                . "  \"instruction\": \"actor b should say goodbye to b\",\n"
                . "  \"action\": \"JustTalk\",\n"
                . "  \"target\": \"Actor a\",\n"
                . "  \"scene_note\": \"\"\n"
                . "}\n"
                . "]\n"
                . "}\n\n"
                . "(no user request, randomly generated content)\n"
                . "{\"instructions\":[\n"
                . " {\n"
                . "  \"character\": \"actor a\",\n"
                . "  \"instruction\": \"actor a should ask actor b for a few coins, claiming they desperately need a drink.\",\n"
                . "  \"action\": \"Talk\",\n"
                . "  \"target\": \"actor b\",\n"
                . "  \"scene_note\": \"actor a looks disheveled but charming, half-joking and half-serious. Actor b is unsure whether to laugh, help, or walk away.\"\n"
                . " }\n"
                . "]\n"
                . "}\n\n"
                . "Just provide instructions! You can also provide more than one instruction, but one per actor (keep limit at 2 or 3 max actors)\n"
                . "In addition, follow these general scene rules as a game director:\n"
                . " * Use any actor in NEARBY ACTORS/NPC IN THE SCENE list ({PLAYER_NAME}, busy actors and far away actors are excluded)\n"
                . " * Continue the scene as naturally and fully as possible, unless the user explicitly requests a new one. You can specify actions to reinforce the actors' dialogue.\n"
                . " * If there are more actors in the room, try to involve them in the conversation.\n"
                . " * When dialogue becomes repetitive, make a plot twist.\n"
                . " * If a character reuses the same argument too often, nudge the scene towards a new topic.\n"
                . " * Occasionally introduce subtle foreshadowing or hint at future events, dangers, or quests.\n"
                . " * Do not resolve everything neatly - keep room for ongoing tension or future continuation.\n"
                . " * You must always provide dialogue instructions for the character, as every request requires a dialogue response.\n"
                . " * Here are a list of actions that can be used:\n{FUNCTION_LIST}\n  ** JustTalk\n"
                . " * Add a Scene Note: A brief description of the topic, mood, or idea introduced by the instruction. Should serve to guide the desired instruction to become reality.\n"
                . " * If scene is getting boring, add a plot twist";
        }

        $functionList = "  ** " . implode("\n  ** ", $fnames);
        $directorSuggestionPrompt = str_replace(
            ['{PLAYER_NAME}', '{FUNCTION_LIST}'],
            [\Synth\Bootstrap::config("PLAYER_NAME"), $functionList],
            $directorSuggestionPrompt
        );

        $prompt[] = array('role' => 'system', 'content' => $directorSuggestionPrompt);
        $prompt[] = array('role' => 'user', 'content' => "# Contextual data\n$historyData");
        $prompt[] = array('role' => 'user', 'content' => trim("$sysprompt\n$userprompt"));



        $customParm["response_format"]=["type"=>"json_object"];


        $customParm["MAX_TOKENS"]=4000;

        \Synth\Bootstrap::appendPath('HOOKS', ["JSON_TEMPLATE"], function() {
            \Synth\Bootstrap::set('responseTemplate', ["instructions"=>[[
                "character"=>"selected actor's full name",
                "instruction"=>"the instruction for the actor, what should be said or done. Use 3rd person here.",
                "action"=>implode("|",\Synth\Bootstrap::config("FUNCTION_SHORT_LIST")),
                "target"=>"action's target",
                "scene_note"=>"Something other actors should know about the instruction, if the instruction also involves another actors"
            ]]]);


        });

        $connectionHandler = \Synth\Drivers\Llm\LlmWrapper::legacyConnector(strval(\Synth\Bootstrap::config('CURRENT_CONNECTOR')), null, false);
        // Force unset json schema
        \Synth\Bootstrap::setPath('CONNECTOR', [\Synth\Bootstrap::config("CURRENT_CONNECTOR"), "json_schema"], false);

        $connectionHandler->open($prompt,$customParm);


        $buffer="";
        $totalBuffer="";
        $breakFlag=false;

        while (true) {

            if ($breakFlag) {
                break;
            }

            $buffer=$connectionHandler->process();
            $totalBuffer.=$buffer;

            if ($connectionHandler->isDone()) {
                $breakFlag=true;
            }

        }

        $rawbuffer=$connectionHandler->close();

        function parseInstruction($response) {
            // Extract the character name and the instruction line

            $characterName = trim($response["character"] ?? 'Unknown');
            $instructionText = trim($response["instruction"] ?? 'No instruction text');
            $action = $response["action"]?"{$response["action"]} {$response["target"]}":"";

            if (!$characterName || !$instructionText) {
                return false;
            }

            // Generate unique task ID
            $taskId = uniqid();

            synthQueueCommandResponse(
                "rolemaster",
                "Suggestion",
                [
                    "character" => make_replacements($characterName),
                    "instruction" => make_replacements("{$instructionText} (must use ACTION $action)"),
                    "task_id" => $taskId,
                ]
            );

            return true;
        }

        function parseSceneNote($response) {
            // Extract scene note after "Scene Note:"
            $characterName = trim($response["character"] ?? 'Unknown');
            $noteContent = trim($response["scene_note"] ?? 'No instruction text');


            // Generate unique task ID
            $taskId = uniqid();

            // Format action string
            $action = make_replacements("$noteContent");

            if (\Synth\Managers\ContextManager\Spectator::enabled(\Synth\Bootstrap::db())) exit(1);
            // Insert into database
            (new \Synth\Core\DbManager\Dao\RolemasterDao(\Synth\Bootstrap::db()))->addSceneNote(300, $action);
        }




        $rawbuffer.=PHP_EOL;
        \Synth\Bootstrap::forget('_JSON_BUFFER');
        $response=__jpd_decode_lazy($rawbuffer);


        if (isset($response[0]["instructions"]))
            $response=$response[0];

        if (isset($response["instructions"]) && is_array($response["instructions"])) {
            $allOk=true;
            foreach ($response["instructions"] as $r) {
                $allOk=$allOk && parseInstruction($r);
                parseSceneNote($r);
            }
        } else
            $allOk=false;


        if (isset(\Synth\Bootstrap::config('argv')[4]) && \Synth\Bootstrap::config("argv")[4]=="notify") {
            $pluginVersionRow = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'plugin_dll_version')];
            if ($pluginVersionRow && isset($pluginVersionRow['value'])) {
                if ($allOk)
                    synthQueueCommandResponse(
                        "rolemaster",
                        "DebugNotification",
                        ["message" => "Director mode instruction processed"]
                    );
                else
                    synthQueueCommandResponse(
                        "rolemaster",
                        "DebugNotification",
                        ["message" => "Director mode instruction failed"]
                    );
            }
        }

        //print_r($response);


    }


    Logger::info("Successfully logged instruction command to responselog");
?>


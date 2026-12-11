<?php

namespace Synth\Managers\PromptManager;

use Synth\Managers\DialogueManager\TurnContext;

// The model request of an admitted legacy turn, formerly processor/request.php: the cue for the request type (funcret
// follow-up, memory, diary, Narrator welcome, quest comment or the type's own cue and player request), the dialogue
// target note, the combat bark limits, then the safe stop ("wake up" halts). Returns the request text. Moved unchanged
// (R07b); $PROMPTS is the prompt table TurnPrompts builds (runtime configuration PROMPTS), bound by reference.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRequestBuilder
{
    // $momentum is the turn's start second; $overrideParameters are the model call overrides (the combat bark cap);
    // $MUST_END is only logged.
    public static function build(TurnContext $turn, $momentum, &$overrideParameters, $MUST_END)
    {
        $gameRequest = &$turn->gameRequest;

        // Take care of override request if needed..
        \Logger::phaseStart("request_processor", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        $request = self::request($turn, $momentum);
        if (!empty(\Synth\Bootstrap::claimedRequest()) && ($gameRequest[0] ?? '') === 'combatbark') {
            // Combat calls are a brief one-shot, not a full conversational reply. Keep the configured lower cap.
            $configuredBarkTokens = intval(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA')['max_tokens'] ?? 0);
            $overrideParameters['MAX_TOKENS'] = $configuredBarkTokens > 0 ? min(192, $configuredBarkTokens) : 192;
            $request .= ' Speak one short combat sentence of at most twelve words. Do not start a conversation.';
        }

        \Logger::phaseEnd("request_processor", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "must_end" => !empty($MUST_END) ? 1 : 0,
        ], "info");



        /*
         Safe stop
        */
        \Logger::info("Current STOPALL_MAGIC_WORD ".STOPALL_MAGIC_WORD);
        if (in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext","cheatmode","instruction"]) && preg_match(STOPALL_MAGIC_WORD, $gameRequest[3]) === 1) {
            if (function_exists('synth_buffer_command_response_line')) {
                synth_buffer_command_response_line((string)\Synth\Bootstrap::config("SYNTH_NAME"), "Halt");
            } else {
                \Logger::warn("[actions] Halt command requested before JSON response buffer was available");
            }

        }

        return $request;
    }

    // The request text and the player request override for the request type (processor/request.php).
    private static function request(TurnContext $turn, $momentum)
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $PROMPTS = &\Synth\Bootstrap::ref('PROMPTS');
        $DIALOGUE_TARGET = \Synth\Bootstrap::config('DIALOGUE_TARGET');

        
        $PROMPTS = is_array($PROMPTS ?? null) ? $PROMPTS : [];
        $fallout_date = convert_gamets2fallout_date($gameRequest[2]); //fallout date

        if ($gameRequest[0] == "funcret") { // Take out the functions part

            $funcretPayload = $gameRequest[3] ?? '';
            $decodedFuncretPayload = is_string($funcretPayload) ? json_decode($funcretPayload, true) : null;
            if (!is_array($decodedFuncretPayload)) {
                \Logger::warn("Ignoring non-JSON funcret payload in request processor");
                $request = '';
                return $request;
            }
            $returnFunction = [
                'command',
                trim(strval($decodedFuncretPayload['action'] ?? $decodedFuncretPayload['command'] ?? '')),
                trim(strval($decodedFuncretPayload['target'] ?? $decodedFuncretPayload['arg'] ?? '')),
                trim(strval($decodedFuncretPayload['result'] ?? $decodedFuncretPayload['message'] ?? '')),
            ];
            $functionCodeName=$returnFunction[1];

            //$request = str_replace("call function if needed,", "continue chat as $SYNTH_NAME,", $PROMPTS["inputtext"][0]);
            if (isset($PROMPTS["afterfunc"]["cue"][$functionCodeName])) {
                $request =$PROMPTS["afterfunc"]["cue"][$functionCodeName];

            } else
                $request =$PROMPTS["afterfunc"]["cue"]["default"];

            /*
            Functions of which return value is provided by server
            $returnFunction is built from a structured JSON payload.
            So here we will override the result (which probably will be nothing)
            */

            if ($functionCodeName == "Attack") {
                if (strpos($returnFunction[3],"Error")!==false) {
                    \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);	// RE-Enable functions	// Endless loop if enabled
                    $request="Specify a valid target:(available targets: ".implode(",",\Synth\Bootstrap::config("FUNCTION_PARM_INSPECT")).")";
                    \Logger::info("Request function again {$returnFunction[3]}");
                }

            } else {
                if (isset(\Synth\Bootstrap::config('FUNCSERV')[$functionCodeName])) {
                    call_user_func_array(\Synth\Bootstrap::config("FUNCSERV")[$functionCodeName],[]);
                }

            }

        } else if ($gameRequest[0] == "memory") {

            $memoriesFound=queryMemory($gameRequest[3],null,\Synth\Bootstrap::config("SYNTH_NAME"));
            $selectedMemory = [];
            if (is_array($memoriesFound) && isset($memoriesFound["content"]) && is_array($memoriesFound["content"])) {
                $currentMemory = current($memoriesFound["content"]);
                if (is_array($currentMemory)) {
                    $selectedMemory = $currentMemory;
                }
            }
            \Synth\Bootstrap::setPath('DEBUG_DATA', ["memories", "selected"], $selectedMemory);
            \Synth\Bootstrap::set('MEMORY_INJECTION_RESULT', $selectedMemory["briefing"] ?? "No relevant memory was found.");

            $request=strtr(selectRandomInArray($PROMPTS[$gameRequest[0]]["cue"]),["#MEMORY_INJECTION_RESULT#"=>\Synth\Bootstrap::config("MEMORY_INJECTION_RESULT")]);


        } else if ($gameRequest[0] == "diary") {
            // Check if this is a narrator diary request and if narrator diary is disabled
            if (\Synth\Bootstrap::has('SYNTH_NAME') && \Synth\Bootstrap::config("SYNTH_NAME") === "The Narrator") {
                if (!\Synth\Bootstrap::has('NARRATOR_DIARY_ENABLED') || !\Synth\Bootstrap::config("NARRATOR_DIARY_ENABLED")) {
                    \Logger::info("[DIARY] Narrator diary is disabled, skipping");
                    synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator's diary is disabled"]);
                    terminate();
                }
            }

            // Use configurable DIARY_PROMPT or fallback to default
            $diaryCharacterName = function_exists('synthGetPromptCharacterName')
                ? synthGetPromptCharacterName()
                : \Synth\Bootstrap::config("SYNTH_NAME");
            $diaryPrompt = \Synth\Bootstrap::has('DIARY_PROMPT') && !empty(\Synth\Bootstrap::config('DIARY_PROMPT'))
                ? strtr(\Synth\Bootstrap::config("DIARY_PROMPT"),['{$GLOBALS["SYNTH_NAME"]}'=>$diaryCharacterName,'{$GLOBALS["PLAYER_NAME"]}'=>\Synth\Bootstrap::config("PLAYER_NAME"),'#SYNTH_NAME#'=>$diaryCharacterName,'#NARRATOR_NAME#'=>function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator','#PLAYER_NAME#'=>\Synth\Bootstrap::config("PLAYER_NAME")])
                : ("Please write a short summary of " . \Synth\Bootstrap::config('PLAYER_NAME') . " and {$diaryCharacterName}s last dialogues and events written above into {$diaryCharacterName}s diary . WRITE AS IF YOU WERE {$diaryCharacterName}.");

            // Add current game date/time context to the prompt
            $diaryPrompt = "Current date and time: {$fallout_date}. " . $diaryPrompt;

            $request = $diaryPrompt;

            logMemory(\Synth\Bootstrap::config("PLAYER_NAME"), \Synth\Bootstrap::config("SYNTH_NAME"),
                ("(Important note: Something important happened here for " . \Synth\Bootstrap::config('PLAYER_NAME') . " on {$fallout_date}. You should use the tag #PlotRelevantEvent)"),
                $momentum, $gameRequest[2],'diary_intent',$gameRequest[1]);

        } else if ($gameRequest[0] == "narrator_welcome") {
            // Handle narrator welcome message
            if (isset($PROMPTS["narrator_welcome"]["cue"]) && is_array($PROMPTS["narrator_welcome"]["cue"]) && count($PROMPTS["narrator_welcome"]["cue"]) > 0) {
                $request = selectRandomInArray($PROMPTS["narrator_welcome"]["cue"]);
            } else {
                \Logger::error("[NARRATOR_WELCOME] Cue not found or empty in request.php!");
                $request = "Give a brief (2-3 sentence) recap of recent events and adventures. Welcome the player back to their journey.";
            }

        } else if ($gameRequest[0] == "quest" || $gameRequest[0] == "narrator_quest_comment") {
            $questCharacterName = function_exists('synthGetPromptCharacterName')
                ? synthGetPromptCharacterName()
                : \Synth\Bootstrap::config("SYNTH_NAME");
            // Load quest comment prompt from database with fallback
            $questPromptText = null;
            try {
                $questPromptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('quest_comment_prompt');
                if ($questPromptData) {
                    $questPromptText = (!empty($questPromptData['custom_prompt']))
                        ? $questPromptData['custom_prompt']
                        : $questPromptData['default_prompt'];
                }
            } catch (\Exception $e) {
                \Logger::warn("[QUEST] Failed to load prompt from database: " . $e->getMessage());
            }

            // Hardcoded fallback
            if (!$questPromptText) {
                $questPromptText = "{$questCharacterName}, what should we do about this new quest?";
            }

            $questPromptText = strtr($questPromptText, [
                '{SYNTH_NAME}' => function_exists('synthGetPromptCharacterName') ? synthGetPromptCharacterName() : \Synth\Bootstrap::config("SYNTH_NAME"),
                '{NARRATOR_NAME}' => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
            ]);

            // Override the player_request in PROMPTS array
            $promptKey = $gameRequest[0];
            if (!isset($PROMPTS[$promptKey])) {
                $PROMPTS[$promptKey] = [];
            }
            $PROMPTS[$promptKey]["player_request"] = [$questPromptText];

        } else {

            if ($gameRequest[0] == "instruction" || $gameRequest[0] == "suggestion") {
                // Override some descriptions when in instruction mode
                require_once(dirname(__DIR__)."/ActionsManager/Native/functions_instruction.php");
            }


            if (isset($PROMPTS[$gameRequest[0]]["player_request"])) {
                $request = selectRandomInArray($PROMPTS[$gameRequest[0]]["cue"]); // Add support for arrays here
                $playerRequestOptions = $PROMPTS[$gameRequest[0]]["player_request"];
                if (is_array($playerRequestOptions)) {
                    $playerRequestOptions = array_values(array_filter($playerRequestOptions, static fn($item) => trim((string)$item) !== ""));
                    if (count($playerRequestOptions) > 0) {
                        $gameRequest[3]=selectRandomInArray($playerRequestOptions);	// Overwrite
                    }
                }
                // error_log(__FILE__." ".__LINE__." $request {$gameRequest[3]}");
            }
            else {
                $requestPromptData = $PROMPTS[$gameRequest[0]] ?? [];
                if (isset($requestPromptData["cue"]))
                    $request = selectRandomInArray($requestPromptData["cue"]); // Add support for arrays here
                else {
                    \Logger::warn("Request cue is empty! - ".$gameRequest[0]." - ".print_r($requestPromptData,true)." - ".__FILE__.":".__LINE__);
                    $request = ((string)\Synth\Bootstrap::config('TEMPLATE_DIALOG'));
                }
            }
        }






        $commandSent = false;

        // Add
        if (($gameRequest[0] == "inputtext") || ($gameRequest[0] == "inputtext_s")) {
            $hasDialogueTarget = preg_match('/\(\s*(?:(?:talking|whispering|shouting|speaking\s+privately)\s+to|speaking\s+loudly\s+to)\s+[^()]+(?:\s+from\s+far\s+away)?\s*\)/i', (string)$gameRequest[3]) === 1;
            if (!$hasDialogueTarget) {
                $gameRequest[3] = $gameRequest[3]." $DIALOGUE_TARGET";
            }
        }

        return $request ?? null;
    }
}

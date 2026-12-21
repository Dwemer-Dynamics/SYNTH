<?php

namespace Synth\Managers\ContextManager;

use Synth\Managers\DialogueManager\TurnContext;

// Loads the context of an admitted legacy dialogue turn: the narrator stop, the speaker's history window, the world
// context, the current task, the offered memory, the speaking-mode and audience notes on the command prompt, and the
// disabled action enforcement. Moved unchanged from main_synth_pipeline.php (R07a).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnHistoryLoader
{
    // Preserve receipt evidence only for native chat rows until the final visibility filter.
    public static function chatReceipt(bool $nativeHistory, array $row): array
    {
        if (!$nativeHistory || $row['type'] !== 'chat') {
            return [];
        }
        return ['_synth_cut_off' => ($row['delivery_state'] ?? '') === 'interrupted' && !empty($row['utterance_id'])];
    }

    // Only the latest visible chat counts. Remove internal fields before messages reach a provider.
    public static function stripReceiptMetadata(array &$filtered): bool
    {
        $cutOff = false;
        foreach ($filtered as &$entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['_synth_cut_off'])) {
                $cutOff = $entry['_synth_cut_off'] === true;
            }
            unset($entry['_synth_cut_off'], $entry['_synth_history_speech'], $entry['_synth_history_listener']);
        }
        unset($entry);
        return $cutOff;
    }

    // $sqlfilter is the history type filter the pipeline built; $request is the pipeline's model request, from which an
    // unused memory statement is removed.
    public static function load(TurnContext $turn, $sqlfilter, &$request): TurnHistory
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;
        $startTime = $turn->startTime;

        // Narrator stop (from config)

        if (\Synth\Bootstrap::has('NARRATOR_TALKS')&&(\Synth\Bootstrap::config("NARRATOR_TALKS")==false)) {
            if (synth_protocol_response_is_narrator())
                terminate();
        }

        // Use diary-specific context history if this is a diary request and CONTEXT_HISTORY_DIARY is set
        if (($gameRequest[0] == "diary" || $gameRequest[0] == "diary_followers") && \Synth\Bootstrap::has('CONTEXT_HISTORY_DIARY') && \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY") > 0) {
            $lastNDataForContext = \Synth\Bootstrap::config("CONTEXT_HISTORY_DIARY");
        } else {
            $lastNDataForContext = (\Synth\Bootstrap::has('CONTEXT_HISTORY')) ? (\Synth\Bootstrap::config("CONTEXT_HISTORY")) : "25";
        }

        if (\Synth\Bootstrap::config("CLEAN_CONTEXT_FOCUS_CHAT")==1) {
            $lastNDataForContext=\Synth\Bootstrap::config("CLEAN_CONTEXT_FOCUS_CHAT_HISTORY");
        }

        // Historic context (last dialogues, events,...)
        //if ((!\Synth\Bootstrap::config("IS_NPC"))||(\Synth\Bootstrap::config("SYNTH_NAME")=="The Narrator"))
        \Logger::phaseStart("context_history_fetch", [
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "limit" => $lastNDataForContext,
        ]);
        $cutOff = false;
        if (synth_protocol_response_is_narrator()) {
            $contextDataHistoric = DataLastDataExpandedFor("", $lastNDataForContext * -1, $sqlfilter);
        } else {
            $contextDataHistoric = DataLastDataExpandedFor((string) \Synth\Bootstrap::config('SYNTH_NAME'),
                -$lastNDataForContext, $sqlfilter, $cutOff);
            // A receipt can qualify an existing player turn. It never starts a reply or supplies unheard words.
            if ($cutOff && in_array($gameRequest[0], ['inputtext', 'inputtext_s'], true)
                && in_array('dialogue.conversation', $turn->wireEvent['capabilities'] ?? [], true)) {
                $cue = \Synth\Managers\PromptManager\PromptControls::instruction('interrupted_reply');
                if ($cue !== '') {
                    $request = $cue . ' Do not infer or quote any unheard words. ' . $request;
                }
            }
        }

        // Ensure contextDataHistoric is an array
        if (!is_array($contextDataHistoric)) {
            $contextDataHistoric = [];
        }
        \Logger::phaseEnd("context_history_fetch", [
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "rows" => count($contextDataHistoric),
        ], "info");

        // Info about location and npcs in first position
        // Check $nearbySections
        \Logger::phaseStart("context_world_fetch", [
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        $contextDataWorld = DataLastInfoFor("", -2, true, false, \Synth\Bootstrap::requestEvent()['json'] ?? []);

        // Ensure contextDataWorld is an array
        if (!is_array($contextDataWorld)) {
            $contextDataWorld = [];
        }
        \Logger::phaseEnd("context_world_fetch", [
            "rows" => count($contextDataWorld),
        ], "info");

        // Automatic quest context follows the speaker's admitted scope; the player's
        // private journal is not general NPC knowledge. Context Selections still apply.
        if ($gameRequest[0] != "diary") {
            \Logger::phaseStart("current_task_fetch", [
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            ]);
            $task = Spectator::npcTurn() && ($turn->wireEvent['protocol_version'] ?? 1) !== 2
                ? '' : DataGetCurrentTask('speaker');
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . ($task));
            \Logger::phaseEnd("current_task_fetch", [
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                "chars" => strlen((string)$task),
            ], "info");
            \Logger::info(("Task injected for " . \Synth\Bootstrap::config('SYNTH_NAME')));
            // Only notes the player explicitly handed to this responder; prompt-only, never written to history, memory or diary.
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT')
                . \Synth\Managers\ReadingManager\ReadableNotes::legacyPrompt($db, \Synth\Bootstrap::requestEvent()['json'] ?? [])
                . \Synth\Managers\ReadingManager\RecentReads::legacyPrompt($db, \Synth\Bootstrap::requestEvent()['json'] ?? []));
        }

        // The game answers serially. Start after nearby items and overlap the scan with recall.
        $turn->pendingPerception = NpcPerception::startForCurrentRequest($turn->wireEvent);

        // Offer memory in CONTEXT

        error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

        if (in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext","cheatmode","rechat","narration","continue"]) ) {

            \Logger::phaseStart("memory_offer", [
                "type" => $gameRequest[0] ?? "",
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            ]);
            $memoryInjection=offerMemory($gameRequest);
            \Logger::phaseEnd("memory_offer", [
                "type" => $gameRequest[0] ?? "",
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                "chars" => strlen((string)$memoryInjection),
            ], "info");
            //\Logger::info("Memory injection:".json_encode($memoryInjection));

            if (!empty($memoryInjection)) {

                //$memoryInjectionCtx[]= array('role' => 'user', 'content' => $gameRequest[3]);
                $memoryInjectionCtx[]= array('role' => 'user', 'content' => ("#MEMORY: " . \Synth\Bootstrap::config('SYNTH_NAME') . " remembers this: [$memoryInjection]"));
                //\Synth\Bootstrap::config("COMMAND_PROMPT").="'{$gameRequest[3]}'\n{\Synth\Bootstrap::config("SYNTH_NAME")}:$memoryInjection\n";

            } else {
                $memoryInjectionCtx=[];
                $request=str_replace(\Synth\Bootstrap::config("MEMORY_STATEMENT"),"",$request);//Cleans the memory statement.

            }
        } else
             $memoryInjectionCtx=[];

        error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

        // Mode-specific response behavior keeps private and projected speech distinct.
        // Owned continuations inherit the proven chain root's captured-group audience (Close or Everyone).
        require_once $path.'managers/Conversation/Rechat/synth_rechat_routes.php';
        require_once $path.'managers/ContextManager/Native/synth_control.php';
        $rechatRootAudience = synth_rechat_root_audience($db, \Synth\Bootstrap::requestEvent()['json'] ?? []);
        if (Spectator::npcTurn()) {
            // A captured root audience remains history, not a new instruction from the player.
        } elseif (\Synth\Bootstrap::has('SYNTH_EXECUTION_MODE') && strtoupper((string)\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE")) === "WHISPER") {
            if (!\Synth\Bootstrap::has('COMMAND_PROMPT') || !is_string(\Synth\Bootstrap::config("COMMAND_PROMPT"))) {
                \Synth\Bootstrap::set('COMMAND_PROMPT', "");
            }
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . (("\n\n[Whisper mode is active. " . \Synth\Bootstrap::config('PLAYER_NAME') . " is whispering to you. Reply by whispering back in a quiet, discreet, close-range tone and keep the delivery private.]")));
        } elseif ((\Synth\Bootstrap::has('SYNTH_EXECUTION_MODE') && strtoupper((string)\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE")) === "CLOSE")
            || $rechatRootAudience === 'close') {
            // Owned continuations execute as STANDARD; their Close semantics come from the proven chain root.
            if (!\Synth\Bootstrap::has('COMMAND_PROMPT') || !is_string(\Synth\Bootstrap::config("COMMAND_PROMPT"))) {
                \Synth\Bootstrap::set('COMMAND_PROMPT', "");
            }
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . (("\n\n[Close mode is active. " . \Synth\Bootstrap::config('PLAYER_NAME') . " is talking at close range in a small group; only the people nearby can hear. Reply only as yourself at a quiet conversational volume and do not speak for anyone else.]")));
        } elseif (\Synth\Bootstrap::has('SYNTH_EXECUTION_MODE') && strtoupper((string)\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE")) === "SHOUT") {
            if (!\Synth\Bootstrap::has('COMMAND_PROMPT') || !is_string(\Synth\Bootstrap::config("COMMAND_PROMPT"))) {
                \Synth\Bootstrap::set('COMMAND_PROMPT', "");
            }
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . (("\n\n[Shout mode is active. " . \Synth\Bootstrap::config('PLAYER_NAME') . " is speaking loudly across the area. Reply loudly enough to be heard and treat the exchange as public, audible dialogue.]")));
        }
        // Explicit public audience: the responder is only the transport, never the sole addressee.
        if (!Spectator::npcTurn() && (\synth_control_everyone_input(\Synth\Bootstrap::requestEvent()['json'] ?? []) || $rechatRootAudience === 'everyone')) {
            if (!\Synth\Bootstrap::has('COMMAND_PROMPT') || !is_string(\Synth\Bootstrap::config("COMMAND_PROMPT"))) {
                \Synth\Bootstrap::set('COMMAND_PROMPT', "");
            }
            \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . (("\n\n[" . \Synth\Bootstrap::config('PLAYER_NAME') . " addressed everyone nearby, not you alone. Reply only as yourself, as one voice in the group, and do not speak for anyone else.]")));
        }


        // array('role' => $currentSpeaker, 'content' => implode("\n", $buffer));

        // Action-enforcement prompt is hard-disabled globally.
        \Synth\Bootstrap::set('ENFORCE_ACTIONS_PROMPT', false);
        \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
        \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");

        $history = new TurnHistory();
        $history->contextDataHistoric = $contextDataHistoric;
        $history->contextDataWorld = $contextDataWorld;
        $history->memoryInjectionCtx = $memoryInjectionCtx;
        return $history;
    }
}

<?php

namespace Synth\Managers\ListenerManager;

use Synth\Managers\DialogueManager\TurnContext;

// The player's input for an admitted legacy dialogue turn, before the MAIN lock: the original dialogue policy, the Auto
// Chat rewrite, the structured input and PipVision adapters, the transcript echo, the speaking-mode tags, the
// user_input mark and the optional "**" player rewrite. Moved unchanged from main_synth_pipeline.php (R07a).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnInput
{
    public static function prepare(TurnContext $turn): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;

        // Capture settings before any target profile overrides; rechat inherits the original owned mode, not today's global mode.
        if (!empty(\Synth\Bootstrap::claimedRequest())) {
            require_once $path.'managers/ContextManager/Native/synth_dialogue_policy.php';
            try {
                synth_dialogue_capture_origin_policy($db,\Synth\Bootstrap::requestEvent()['json'],\Synth\Bootstrap::snapshot(),
                    strval(\Synth\Bootstrap::config('SYNTH_EXECUTION_MODE') ?? 'STANDARD'),
                    $turn->transcript);
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('dialogue_policy_unavailable','The original dialogue policy could not be captured.');
                exit;
            }
        }

        // Only the player's own words can invite a toast. Ignore generated dialogue and direction.
        $event = $turn->wireEvent;
        $input = match ($event['type'] ?? '') {
            'input_text' => $event['payload']['text'] ?? null,
            'input_audio' => $turn->transcript,
            default => null,
        };
        \Synth\Managers\DialogueManager\TurnState::current()->toastRequested = !$turn->autoChat
            && \Synth\Bootstrap::config('SYNTH_EXECUTION_MODE') === 'STANDARD'
            && ($event['payload']['control']['mode'] ?? 'STANDARD') === 'STANDARD'
            && is_string($input)
            && preg_match("/^(?:cheers|a toast|let['’]s (?:make a toast|raise a glass))[.!]*$/iuD", trim($input)) === 1;

        // Auto Chat: the raw intent is frozen above; one rewrite call replaces only the derived structured text before any
        // echo, shortcut, history row or NPC prompt reads it. A failed or uncertain rewrite ends the turn here with no NPC
        // provider call, no echo and no history; it is not retried (the request claim replays the stored failure).
        if ($turn->autoChat) {
            try {
                synth_autochat_prepare($db, \Synth\Bootstrap::requestEvent()['json'], $gameRequest, $turn->transcript);
                $turn->inventoryPromptText = synth_autochat_line()['text'];
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('provider_failed', synth_autochat_failure($error));
                exit;
            }
        }

        if (function_exists("synth_adapt_json_input_payload_for_pipeline")) {
            $normalizedInputPayload = synth_adapt_json_input_payload_for_pipeline($gameRequest);
            if (!empty($normalizedInputPayload["changed"])) {
                \Logger::info("[main] Adapted structured JSON input payload for dialogue pipeline" . \Logger::formatContext([
                    "player" => $normalizedInputPayload["player"] ?? "",
                    "target" => $normalizedInputPayload["target"] ?? "",
                    "chars" => strlen((string)($normalizedInputPayload["text"] ?? "")),
                    "skip_player_tts" => !empty($normalizedInputPayload["skip_player_tts"]) ? "true" : "false",
                ]));
            }
        }
        // History, the NPC prompt and the published player line must all carry the exact accepted line; the adapter's exact
        // derived text for the bound player and target is frozen here for the history row.
        if ($turn->autoChat) synth_autochat_freeze_input($normalizedInputPayload ?? [], $gameRequest);

        // Echo admitted native input before semaphore waits, memory lookup and NPC prompt construction.
        // This uses the same generation/turn ownership checks as later streamed speech, with no TTS work.
        synth_emit_native_player_transcript($gameRequest);

        if (function_exists("synth_adapt_json_vision_payload_for_pipeline")) {
            $normalizedVisionPayload = synth_adapt_json_vision_payload_for_pipeline($gameRequest);
            if (!empty($normalizedVisionPayload["changed"])) {
                \Logger::info("[main] Adapted structured PipVision payload for vision pipeline" . \Logger::formatContext([
                    "target" => $normalizedVisionPayload["target"] ?? "",
                    "chars" => strlen((string)($normalizedVisionPayload["description"] ?? "")),
                ]));
            }
        }

        // In directed SYNTH modes, normalize incoming dialogue tags so logs/prompts stay aligned
        // with the active speaking style.
        $synthExecutionMode = strtoupper((string)(\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") ?? ""));
        if (isset($gameRequest[3]) && is_string($gameRequest[3]) &&
            in_array($gameRequest[0], ["inputtext", "inputtext_s", "narrator_inputtext", "chat", "prechat", "rechat", "continue"], true)) {
            if ($synthExecutionMode === "WHISPER") {
                $gameRequest[3] = convertTalkingTagsToWhispering($gameRequest[3]);
            } elseif ($synthExecutionMode === "CLOSE") {
                $gameRequest[3] = convertTalkingTagsToPrivate($gameRequest[3]);
            } elseif ($synthExecutionMode === "SHOUT") {
                $gameRequest[3] = convertTalkingTagsToShouting($gameRequest[3]);
            }
        }

        if (in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext","cheatmode","instruction","init"])) {
            // This is just a mark that user has made an input request. We will check later when waiting for LLm response
            // if user has made input after initial request, so we can abort it.
            (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
                array(
                    'ts' => $gameRequest[1],
                    'gamets' => $gameRequest[2],
                    'type' => "user_input",
                    'data' => $gameRequest[0],
                    'sess' => 'pending',
                    'localts' => time(),
                    'people'=> '',
                    'location'=>'',
                    'party'=>''
                )
            );
        }
    }

    // Player rewrite (PLAYER_RESPEECH): a player line starting with "**" is rewritten by player_rewrite.php and replaces
    // $gameRequest[3]. Returns the rewritten speech, or "" when nothing was rewritten.
    public static function rewritePlayerSpeech(TurnContext $turn): string
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $player_rewrite_speech = "";
        if (!$turn->autoChat && in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext"]) && \Synth\Bootstrap::has('PLAYER_RESPEECH') && \Synth\Bootstrap::config("PLAYER_RESPEECH")) {
            // Use preg_replace to remove the name and colon before the dialogue
            $cleaned_player_dialogue = addcslashes(preg_replace('/^[^:]+:/', '', $gameRequest[3]),'"');
            error_log($cleaned_player_dialogue);
            if (strpos($gameRequest[3],"**")===0 || strpos($cleaned_player_dialogue,"**")===0 ) {
                if (\Synth\Drivers\Llm\ModelSlot::enabled()) {
                    $player = \Synth\Core\Entities\System\LlmConnector::destination(\Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_PLAYER'));
                    $reply = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA');
                    if (!is_array($reply) || empty($reply['url'])) {
                        $reply = \Synth\Core\Entities\System\LlmConnector::standardDestination();
                    }
                    if (!$player || !is_array($reply) || \Synth\Drivers\Llm\ModelSlot::same($player, $reply)) {
                        // The target profile may still be unresolved. Keep the original words without the rewrite marker.
                        $gameRequest[3] = preg_replace('/^((?:[^:]+:\s*)?)\*\*/u', '$1', $gameRequest[3], 1);
                        return '';
                    }
                }
                // If player speech starts with **
                error_log("Overwritting user prompt $cleaned_player_dialogue");

                // Profile isn't loaded yet at this point, so derive the NPC name from the DB using the profile MD5
                $npcTarget = '';
                $activeProfileForRewrite = synthRuntimeGetActiveProfile();
                if ($activeProfileForRewrite !== null && $activeProfileForRewrite !== md5('The Narrator')) {
                    $npcRowName = \Synth\Core\DbManager\Dao\NpcDao::current($db)->nameByMd5($activeProfileForRewrite);
                    if (!empty($npcRowName)) {
                        $npcTarget = $npcRowName;
                    }
                }
                $escapedDialogue = escapeshellarg($cleaned_player_dialogue);
                $escapedNpc = escapeshellarg($npcTarget);
                $player_rewrite_speech=`php player_rewrite.php $escapedDialogue $escapedNpc`;
                $player_rewrite_speech=cleanResponse($player_rewrite_speech);
                $player_rewrite_speech=sanitizePlayerRespeechText($player_rewrite_speech, \Synth\Bootstrap::config("PLAYER_NAME") ?? null);
                $gameRequest[3]=(\Synth\Bootstrap::config('PLAYER_NAME') . ":$player_rewrite_speech");
                \Synth\Bootstrap::set('SYNTH_EXECUTION_MODE', "AUTOCHAT"); //required when using STANDARD/WHISPER and ** prefix triggers speech database fix
            }
        }
        return $player_rewrite_speech;
    }
}

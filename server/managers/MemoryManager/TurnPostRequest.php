<?php

namespace Synth\Managers\MemoryManager;

use Synth\Managers\DialogueManager\TurnContext;

// The work after an admitted legacy turn's reply was sent, formerly processor/postrequest.php: the topic of what was
// said (MiniMe), the post-reply memory search, and the scene classifier's genre for the speaker. Output it prints is
// discarded when the reply was already emitted. Moved unchanged (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnPostRequest
{
    // $responseEmitted: the reply was emitted before this ran; $memoryInjectionCtx is the memory the turn offered.
    public static function run(TurnContext $turn, $responseEmitted, $memoryInjectionCtx): void
    {
        $synthResponseEmittedBeforePostrequest = $responseEmitted;

        if ($synthResponseEmittedBeforePostrequest && !getenv("PHPUNIT_TEST")) {
            ob_start();
            $synthPostrequestBufferLevel = ob_get_level();
        }
        synth_protocol_assert_request_active();
        self::postTasks($turn, $memoryInjectionCtx);
        // Shadow quest decision: logged only, never sent to the game; off by default (QuestManager).
        \Synth\Managers\QuestManager\QuestShadowDecision::afterReply($turn);
        // Authored AI quests: whether this exchange completed the NPC's current quest step; off by default (QuestManager).
        \Synth\Managers\QuestManager\AuthoredQuestProgression::afterReply($turn);
        // Introductions and overheard names for gameplay World Knowledge; no model call.
        \Synth\Managers\WorldKnowledgeManager\GameplayLearning::afterReply($turn);
        if ($synthResponseEmittedBeforePostrequest && !getenv("PHPUNIT_TEST")) {
            $synthPostrequestBufferLevel = intval($synthPostrequestBufferLevel ?? 0);
            while ($synthPostrequestBufferLevel > 0 && ob_get_level() >= $synthPostrequestBufferLevel) {
                @ob_end_clean();
            }
        }
    }

    // The topic, post-reply memory search and scene classifier (processor/postrequest.php).
    private static function postTasks(TurnContext $turn, $memoryInjectionCtx): void
    {
        $gameRequest = &$turn->gameRequest;

        $minimeEnabled = isMinimeT5Enabled();
        $worldknowledgeInfiniumEnabled = \Synth\Managers\WorldKnowledgeManager\TurnWorldKnowledge::settingEnabled(\Synth\Bootstrap::config("WORLDKNOWLEDGE_INFINIUM") ?? false);

        $native = (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1) === 2;
        if (!$native && $minimeEnabled) {
            // Use the managed WORLDKNOWLEDGE_INFINIUM global setting.
            if ($worldknowledgeInfiniumEnabled) {
                if (in_array($gameRequest[0], ["inputtext", "inputtext_s", "rechat", "continue"])) {

                    //$TEST_TEXT=lastSpeech(\Synth\Bootstrap::config("SYNTH_NAME"));
                    //$TEST_TEXT="{\Synth\Bootstrap::config("SYNTH_NAME")}:".implode(" ",\Synth\Bootstrap::config("talkedSoFar"));
                    $TEST_TEXT = implode(" ", \Synth\Managers\DialogueManager\TurnState::current()->talkedSoFar);

                    $topic = json_decode(minimePostTopic($TEST_TEXT), true);

                }
            }
        }
        // Native post-reply text recall remains available when the embedding service is offline.
        if ($native || $minimeEnabled) {
            if (in_array($gameRequest[0], ["inputtext", "inputtext_s"])) {
                if (sizeof($memoryInjectionCtx) == 0 && empty(\Synth\Bootstrap::config('MEMORY_STRICT_FALLBACK_ATTEMPTED'))) {
                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'POST MEMORY SEARCH', "");
                    if ($native) {
                        $reply = implode(' ', array_filter((array) \Synth\Managers\DialogueManager\TurnState::current()->talkedSoFar, 'is_string'));
                        $memoryInjection = offerMemory($gameRequest, $reply);
                    } else {
                        \Synth\Bootstrap::set('PATCH_BYPASS_MINIME_EXTRACT', true);
                        \Synth\Bootstrap::set('MEMORY_THRESHOLD_MODIFIER', 0.5);
                        $memoryInjection = offerMemory($gameRequest);
                    }
                    if ($memoryInjection) {

                        $gameRequestCopy    = $gameRequest;
                        $gameRequestCopy[0] = "infoaction";
                        $gameRequestCopy[3] = ("#MEMORY: " . \Synth\Bootstrap::config('SYNTH_NAME') . " remembers this: [$memoryInjection]");
                        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'POST MEMORY SEARCH', ", memory found ($memoryInjection)");
                        logEvent($gameRequestCopy, \Synth\Bootstrap::config("SYNTH_NAME")); // Memory log only avaibale to current NPC.
                    }

                }

                // Keep the original scene classifier eligibility independent of the text fallback.
                if (!$minimeEnabled) {
                    return;
                }
                $historyData  = "";
                $lastPlace    = "";
                $lastListener = "";
                $lastDateTime = "";

                foreach (json_decode(DataSpeechJournal(\Synth\Bootstrap::config("SYNTH_NAME"), 10), true) as $element) {
                    if ($element["listener"] == "The Narrator") {
                        continue;
                    }
                    if ($lastListener != $element["listener"]) {
                        $listener     = " (talking to {$element["listener"]})";
                        $lastListener = $element["listener"];
                    } else {
                        $listener = "";
                    }

                    if ($lastPlace != $element["location"]) {
                        $place     = " (at {$element["location"]})";
                        $lastPlace = $element["location"];
                    } else {
                        $place = "";
                    }

                    if ($lastDateTime != substr($element["fallout_date"], 0, 15)) {
                        $date         = substr($element["fallout_date"], 0, 10);
                        $time         = substr($element["fallout_date"], 11);
                        $dateTime     = "(on date {$date} at {$time})";
                        $lastDateTime = substr($element["fallout_date"], 0, 15);
                    } else {
                        $dateTime = "";
                    }

                    $historyData .= trim("{$element["speaker"]}:" . trim($element["speech"]) . " $listener $place $dateTime") . PHP_EOL;
                }

                $status = "default";
                //$topic  = json_decode(minimePostScene($historyData), true);// Not working well for now.
                $sceneClassifierEnabled = true;
                if (\Synth\Bootstrap::exists("SCENE_CLASSIFIER_ENABLED")) {
                    $sceneClassifierEnabledValue = \Synth\Bootstrap::config("SCENE_CLASSIFIER_ENABLED");
                    if (is_string($sceneClassifierEnabledValue)) {
                        $sceneClassifierEnabled = !in_array(strtolower(trim($sceneClassifierEnabledValue)), ["", "0", "false", "off", "no"], true);
                    } else {
                        $sceneClassifierEnabled = !empty($sceneClassifierEnabledValue);
                    }
                }

                $topic = ["generated_tags" => "default"];
                if ($sceneClassifierEnabled && \Synth\Managers\DecisionManager\DecisionRoute::enabled()) {
                    $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                    $sceneClassifierLabels = [
                        "Gemma 3N E4B",
                        "Scene Classifier (Gemma 3N E4B)",
                        "Scene Classifier (Gemini 2.5 Flash Lite)"
                    ];
                    $sceneClassifierConnectorId = intval(\Synth\Bootstrap::config("CORE_CONNECTOR_SCENECLASSIFIER") ?? 0);
                    $mediumTermConnectorId = intval(\Synth\Bootstrap::config("CORE_CONNECTOR_MEDIUMTERM") ?? 0);
                    $currentConnectorData = null;
                    $connectionHandler = null;

                    if ($sceneClassifierConnectorId <= 0) {
                        $sceneClassifierConnectorId = \Synth\Managers\DecisionManager\DecisionRoute::chat();
                    }
                    if ($sceneClassifierConnectorId > 0) {
                        $currentConnectorData = $connector->getById($sceneClassifierConnectorId);
                    }

                    if (empty($currentConnectorData) && \Synth\Bootstrap::has('db') && \Synth\Bootstrap::db()) {
                        foreach ($sceneClassifierLabels as $sceneClassifierLabel) {
                            $sceneClassifierRow = ['id' => \Synth\Core\DbManager\Dao\LlmConnectorDao::current(\Synth\Bootstrap::db())->findIdByLabel($sceneClassifierLabel)];
                            if (is_array($sceneClassifierRow) && !empty($sceneClassifierRow["id"])) {
                                $sceneClassifierConnectorId = intval($sceneClassifierRow["id"]);
                                $currentConnectorData = $connector->getById($sceneClassifierConnectorId);
                                if (!empty($currentConnectorData)) {
                                    \Logger::info("[SCENE CLASSIFIER] Auto-selected dedicated scene classifier connector ID {$sceneClassifierConnectorId}");
                                    break;
                                }
                            }
                        }
                    }

                    if (empty($currentConnectorData) && $mediumTermConnectorId > 0) {
                        \Logger::info("[SCENE CLASSIFIER] CORE_CONNECTOR_SCENECLASSIFIER not configured or invalid, falling back to CORE_CONNECTOR_MEDIUMTERM");
                        $currentConnectorData = $connector->getById($mediumTermConnectorId);
                    }

                    if (!empty($currentConnectorData)) {
                        $connector->setOldGlobals($currentConnectorData);
                        $connectionHandler = $connector->getConnector($currentConnectorData);
                    } else {
                        \Logger::warn("[SCENE CLASSIFIER] No connector configured for scene classification, skipping scene genre detection");
                    }
                    
                    $allowedGenres = ["horror", "action", "thriller", "mystery", "romance", "comedy", "drama","nsfw"];

                    $prompt = [];
                    $prompt[] = ['role' => 'system', 'content' => "Classify the following dialogue into one of these genres: ".
                        implode(", ", $allowedGenres)];
                    
                    $prompt[] = ['role' => 'user', 'content' => "Dialogue:\n$historyData"];
                    $prompt[] = ['role' => 'user', 'content' => "Respond only with the genre name."];

                    $buffer = "";
                    if ($connectionHandler) {
                        $buffer = $connectionHandler->fast_request(
                            $prompt,
                            ["MAX_TOKENS" => 64],
                            "sceneclassifier"
                        );
                    }

                    // Parse LLM output to find matching genre
                    $detectedGenre = "default";
                    $bufferLower = strtolower(trim((string)$buffer));
                    foreach ($allowedGenres as $genre) {
                        if (stripos($bufferLower, strtolower($genre)) !== false) {
                            $detectedGenre = $genre;
                            break;
                        }
                    }
                    
                    $topic = ["generated_tags" => $detectedGenre];

                    \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'minimePostScene', "Detected genre: {$topic["generated_tags"]} from buffer $buffer");
                } else {
                    \Logger::info("[SCENE CLASSIFIER] Disabled, skipping scene genre detection");
                }
                if ($topic["generated_tags"] == "relax") {
                    (new \Synth\Core\DbManager\Dao\EventWriterDao(\Synth\Bootstrap::db()))->recordDirectorNote(
                        [
                            'localts' => time(),
                            'ttl'     => 60,
                            'type'    => "scenenote",
                            'data'    => "Overall ambient seems relaxed. Actors should behave in a relaxed way",
                        ]
                    );

                    $status = "relax";

                } else if ($topic["generated_tags"] == "romance") {
                    (new \Synth\Core\DbManager\Dao\EventWriterDao(\Synth\Bootstrap::db()))->recordDirectorNote(
                        [
                            'localts' => time(),
                            'ttl'     => 60,
                            'type'    => "scenenote",
                            'data'    => "Overall ambient seems intimate. Actors should behave in a intimate way",
                        ]
                    );

                    $status = "intimate";
                }

                $npcManager = new \Synth\Core\DbManager\Characters\NpcMaster();
                $npcData    = $npcManager->getByName(\Synth\Bootstrap::config("SYNTH_NAME"));
                if ($npcData) {
                    if (isset($npcData["extended_data"])) {
                        $extended = json_decode($npcData["extended_data"], true);
                    } else {
                        $extended = [];
                    }
                    $extended["scene_status"] = $status;
                    $npcData["extended_data"] = json_encode($extended);
                    //$npcData["gamets_last_updated"]=$gameRequest[2];
                    $npcManager->updateByArray($npcData);
                }

            }
        }
    }
}

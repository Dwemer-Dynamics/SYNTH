<?php

namespace Synth\Managers\CharacterManager;

use Synth\Managers\DialogueManager\TurnContext;

// The runtime profile of an admitted legacy dialogue turn after comm.php and rechat pre-management: the default NPC
// profile when input arrived without a connector, the funcret follow-up's actor, the Narrator profile for a welcome or
// quest comment, then the early end of a turn that needs no model (MUST_END, INJECTION_LOG) and the previous speaker of
// a "continue". Moved unchanged from main_synth_pipeline.php (R07b); the welcome and quest comment loaders, which were
// the same code with different log tags, are one method.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRuntimePreparation
{
    // $mustEnd is comm.php's MUST_END: the request needs no model call.
    public static function prepare(TurnContext $turn, $mustEnd): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $startTime = $turn->startTime;
        $MUST_END = $mustEnd;

        \Logger::phaseStart("post_rechat_runtime_prepare", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);

        if (
            in_array($gameRequest[0], ["inputtext", "inputtext_s", "vision"], true) &&
            empty(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA'))
        ) {
            $jsonSpeaker = function_exists('synth_extract_conversation_target')
                ? synth_extract_conversation_target((string)($gameRequest[3] ?? ""))
                : "";

            if ($jsonSpeaker !== "" && strcasecmp($jsonSpeaker, "The Narrator") !== 0) {
                if (!synthSwitchActiveNpcProfile($jsonSpeaker)) {
                    \Logger::warn("[PROFILE_SELECT] Could not bind active NPC profile for {$jsonSpeaker}; falling back to default NPC profile");
                }
            }

            if (empty(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_CONNECTOR_DATA'))) {
                $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
                $currentProfileData = $profile->getDefaultNpc();
                if ($currentProfileData) {
                    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
                    $npcData = [];
                    if ($jsonSpeaker !== "" && strcasecmp($jsonSpeaker, "The Narrator") !== 0) {
                        $maybeNpcData = $npcMaster->getByName($jsonSpeaker);
                        if (is_array($maybeNpcData)) {
                            $npcData = $maybeNpcData;
                        }
                    }

                    $choice = ChatModes::exchange(\Synth\Bootstrap::requestEvent()['json'] ?? []);
                    if ($choice !== null && strcasecmp($jsonSpeaker, "The Narrator") !== 0) {
                        $connectorId = ChatModes::legacyConnector($currentProfileData, $choice);
                    } else {
                        $connectorSlot = !empty($npcData) ? \LLMRandomizer::getConnectorSlot($currentProfileData, $npcData, $npcMaster) : 1;
                        $connectorId = intval(\LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot));
                    }
                    $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                    $currentConnectorData = $connectorId > 0 ? $connector->getById($connectorId) : null;
                    if ($currentConnectorData) {
                        $connector->setOldGlobals($currentConnectorData);
                        $profile->setOldGlobals($currentProfileData);
                        if (!empty($npcData)) {
                            $npcMaster->setOldGlobalsFromCurrentNpcData($npcData, false);
                        } elseif ($jsonSpeaker !== "") {
                            \Synth\Bootstrap::set('SYNTH_NAME', $jsonSpeaker);
                        }
                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);
                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
                        \Synth\Bootstrap::set('CURRENT_CONNECTOR', $currentConnectorData["driver"] ?? "");
                    } else {
                        \Logger::error("[PROFILE_SELECT] Default NPC profile has no usable LLM connector");
                    }
                } else {
                    \Logger::error("[PROFILE_SELECT] No default NPC profile available");
                }
            }
        }

        if ($gameRequest[0] === "funcret") {
            $funcretActor = function_exists('synth_extract_funcret_actor')
                ? synth_extract_funcret_actor((string)($gameRequest[3] ?? ""))
                : "";

            if ($funcretActor !== "" && strcasecmp($funcretActor, "The Narrator") !== 0) {
                if (!synthSwitchActiveNpcProfile($funcretActor)) {
                    \Logger::warn("[FUNCRET_SELECT] Could not bind active NPC profile for {$funcretActor}; follow-up will use current profile");
                } else {
                    \Logger::info("[FUNCRET_SELECT] Bound funcret follow-up to NPC profile {$funcretActor}");
                }
            }
        }


        // Handle narrator_welcome events after the request processor converts init to narrator_welcome.
        if ($gameRequest[0] == "narrator_welcome") {
            self::loadNarratorProfile("[NARRATOR_WELCOME]", true);
        }

        // Handle narrator_quest_comment events after the request processor converts quest to narrator_quest_comment.
        if ($gameRequest[0] == "narrator_quest_comment") {
            self::loadNarratorProfile("[NARRATOR_QUEST_COMMENT]", false);
        }

        if ($MUST_END) {  // Shorthand for non LLM processing
            synth_buffer_response_close();
            if (microtime(true) - $startTime > 0.5) {
                $dbExecutionTime = \Synth\Bootstrap::config("DB_EXECUTION_TIME") ?? 0;
                error_log("*TRACE EARLY END SQL: TOTAL DATABASE query execution time: {$dbExecutionTime} seconds");
                error_log("*TRACE EARLY END: ".__LINE__. " at ".__FILE__.": ".(microtime(true) - $startTime)." resolving request");
            }
            terminate();

        }
        $executionMode = strtoupper((string)(\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") ?? ""));
        if ($executionMode=="INJECTION_LOG") {

            terminate();

        }

        // What is this for?
        if ($gameRequest[0] === "continue" && empty(\Synth\Bootstrap::config('RECHAT_PREVIOUS_SPEAKER'))) {
            try {
                \Synth\Bootstrap::set('RECHAT_PREVIOUS_SPEAKER', trim((string)(\Synth\Core\DbManager\Dao\SpeechDao::current($db)->lastSpeaker() ?? "")));
            } catch (\Throwable $e) {
                \Synth\Bootstrap::set('RECHAT_PREVIOUS_SPEAKER', "");
            }
        }

        \Logger::phaseEnd("post_rechat_runtime_prepare", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "must_end" => !empty($MUST_END) ? 1 : 0,
            "execution_mode" => $executionMode ?? "",
        ], "info");
    }

    // Loads the Narrator's profile, connector (from the in-game model slot) and character for a welcome or quest
    // comment, or ends the request when one is missing. $tag prefixes the log lines; a welcome also loads its prompt.
    private static function loadNarratorProfile(string $tag, bool $welcome): void
    {
        // Load narrator profile with full connector configuration
        $narrator = new \Synth\Core\DbManager\Settings\Narrator();
        $narratorData = $narrator->getNarratorData();

        if ($narratorData && isset($narratorData["profile_id"])) {
            // Load Narrator profile - set connector and profile first, character data last
            $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
            $currentProfileData = $profile->getById($narratorData["profile_id"]);

            if (!$currentProfileData) {
                \Logger::error("{$tag} Profile ID {$narratorData['profile_id']} not found in core_profiles table");
                \Logger::error("{$tag} Please ensure The Narrator has a valid profile assigned");
                terminate();
            }

            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

            $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();

            // Get global connector slot (respects in-game mode)
            $db = \Synth\Bootstrap::db();
            $result = isset(\Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot'])
                ? ['value'=>\Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot']]
                : ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_profile_model')];
            $connectorSlot = (isset($result['value']) && $result['value'] >= 1 && $result['value'] <= 4)
                ? (int)$result['value']
                : 1;

            $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);

            $slotName = \LLMRandomizer::getSlotName($connectorSlot);

            if (!$connectorId) {
                \Logger::error("{$tag} No connector assigned to {$slotName} slot (slot {$connectorSlot}) for profile '{$currentProfileData['label']}'");
                \Logger::error("{$tag} Please configure connectors for The Narrator's profile:");
                \Logger::error("{$tag}   - Go to Profile Management > Edit The Narrator's profile");
                \Logger::error("{$tag}   - Assign connectors to: Standard (slot 1), Fast (slot 2), Powerful (slot 3), Experimental (slot 4)");
                \Logger::error("{$tag}   - The system uses the ingame mode setting to pick which connector to use");
                terminate();
            }

            $currentConnectorData = $connector->getById($connectorId);

            if (!$currentConnectorData) {
                \Logger::error("{$tag} Connector ID {$connectorId} not found in core_connectors table");
                terminate();
            }

            $connector->setOldGlobals($currentConnectorData);
            $profile->setOldGlobals($currentProfileData);

            // Load narrator character data into GLOBALS
            $narrator->loadCharacterIntoGlobals();

            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);

            // Keep connector globals populated for shared connector helpers.
            \Synth\Bootstrap::set('CURRENT_CONNECTOR', $currentConnectorData['driver']);

            if ($welcome) {
                // Load welcome prompt from prompts table with hardcoded fallback
                $welcomePrompt = null;
                try {
                    $promptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('narrator_welcome_prompt');
                    if ($promptData) {
                        $welcomePrompt = (!empty($promptData['custom_prompt']))
                            ? $promptData['custom_prompt']
                            : $promptData['default_prompt'];
                    }
                } catch (\Exception $e) {
                    \Logger::warn("[NARRATOR_WELCOME] Failed to load prompt from database: " . $e->getMessage());
                }

                // Hardcoded fallback if database query failed
                if (!$welcomePrompt) {
                    $welcomePrompt = "Give a brief (2-3 sentence) recap of recent events and adventures. Welcome the player back to their journey.";
                }

                \Synth\Bootstrap::set('NARRATOR_WELCOME_PROMPT', $welcomePrompt);
            }
        } else {
            \Logger::error("{$tag} Narrator profile_id not found in core_narrator table");
            \Logger::error("{$tag} Please configure The Narrator in Narrator Management");
            terminate();
        }
    }
}

<?php

namespace Synth\Managers\Conversation;

use Synth\Managers\DialogueManager\TurnContext;

// Rechat pre-management for an admitted legacy dialogue turn: a protocol-owned rechat round is consumed once; a legacy
// rechat or narration picks its responder, rolls and spends the round budget, waits for the MAIN lock on later rounds
// and may hand the round to the Narrator as a random narration. Returns the history type filter the turn's context
// uses. Moved unchanged from main_synth_pipeline.php (R07b); the pipeline's global $FUNCTIONS_ARE_ENABLED is written
// through Bootstrap, which is the same variable.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRechatPreparation
{
    public static function prepare(TurnContext $turn): string
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        if (synth_protocol_owns_rechat(\Synth\Bootstrap::requestEvent()['json'] ?? [])) {
            // Consume the admitted round once; do not rerun the legacy selector, temp-file budget, wait or narrator roll.
            try {
                $ownedRound=synth_rechat_prepared_selection($db,\Synth\Bootstrap::requestEvent()['json']);
                if ($ownedRound['role']==='terminal') throw new \LogicException('rechat_round_terminal');
                \Synth\Bootstrap::set('RECHAT_PREVIOUS_SPEAKER', $ownedRound['previous_speaker']['display_name']);
                \Synth\Bootstrap::set('RECHAT_REQUEST_PAYLOAD', ['speaker'=>\Synth\Bootstrap::config('RECHAT_PREVIOUS_SPEAKER'),
                    'speaker_formid'=>$ownedRound['previous_speaker']['form_id']]);
                \Synth\Bootstrap::set('RECHAT_RESOLVED_TARGET', ['selected'=>\Synth\Bootstrap::config('SYNTH_NAME'),'mode'=>$ownedRound['policy']['mode'],
                    'chain_id'=>strval($ownedRound['chain_id']),'people_pipe'=>strval($gameRequest[4] ?? '')]);
                if (intval($ownedRound['round_number'])>=intval($ownedRound['budget'])) {
                    self::appendVolatileRechatNote("[This is your final response in this exchange. Conclude your current thought naturally - you are not leaving, just finishing what you were saying for now.]");
                }
                self::injectSealedGroupOrders(
                    strval($ownedRound['root_request_id'] ?? $ownedRound['origin_request_id'] ?? $ownedRound['chain_id'] ?? ''),
                    is_array($ownedRound['identity'] ?? null)
                        ? $ownedRound['identity']
                        : (is_array($ownedRound['selected_identity'] ?? null) ? $ownedRound['selected_identity'] : null)
                );
                if ($ownedRound['role']==='narrator') {
                    $narrationRow=\Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('random_narration_prompt');
                    $narrationPrompt=!empty($narrationRow['custom_prompt']) ? $narrationRow['custom_prompt'] : ($narrationRow['default_prompt'] ?? '');
                    if (!$narrationPrompt) {
                        $narrationPrompt='Describe the current scene visually using ONLY details from the provided context. Focus on the characters present - their appearance, expressions, body language, and what they are wearing. Include environmental details like lighting and atmosphere. Keep it grounded and concise (2-3 sentences). Do not invent new information, advance the plot, or include dialogue.';
                    }
                    \Synth\Bootstrap::set('RANDOM_NARRATION_PROMPT', $narrationPrompt);
                }
                $visibleChatStateSql=synthBuildChatDeliveryStateSql('delivery_state');
                $sqlfilter=" and (type in ('prechat','inputtext','logaction','infoaction','death','itemfound','itemtransfer','backgroundchat') or (type='chat' and {$visibleChatStateSql} and data like '(Context%') )";
                if (!$ownedRound['policy']['allow_actions']) {
                    \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
                }
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('rechat_round_unavailable','The admitted dialogue round is no longer available.');
                exit;
            }
        } elseif (in_array($gameRequest[0],["rechat","narration"]) ) {
            if (function_exists('isPrivateConversationExecutionMode') && isPrivateConversationExecutionMode()) {
                \Logger::info("[RECHAT_SELECT] Terminating " . ($gameRequest[0] ?? "rechat") .
                    " because " . (\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") ?? "private") . " mode is private");
                terminate();
            }
            \Logger::phaseStart("rechat_pre_management", [
                "type" => $gameRequest[0] ?? "",
                "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            ]);

            //RECHAT. Must choose if we continue conversation or no.
            // Note: narration is part of rechat system (random narrator interjections count as rechat rounds)

            if ($gameRequest[0] === "rechat") {
                $rechatPayload = synthParseServerSideRechatPayload($gameRequest[3] ?? "");
                \Synth\Bootstrap::set('RECHAT_PREVIOUS_SPEAKER', trim((string)($rechatPayload["speaker"] ?? "")));
                if (function_exists('synthRechatActorBlockReason')) {
                    $rechatSpeakerName = trim((string)($rechatPayload["speaker"] ?? ""));
                    $rechatSpeakerData = null;
                    if ($rechatSpeakerName !== "") {
                        try {
                            $rechatSpeakerData = (new \Synth\Core\DbManager\Characters\NpcMaster())->getByName($rechatSpeakerName);
                        } catch (\Throwable $e) {
                            $rechatSpeakerData = null;
                        }
                    }
                    $speakerBlockReason = synthRechatActorBlockReason($rechatSpeakerName, $rechatSpeakerData);
                    if ($speakerBlockReason !== "") {
                        \Logger::info("[RECHAT_SELECT] Terminating rechat for {$rechatSpeakerName}: {$speakerBlockReason}");
                        terminate();
                    }
                }
                \Logger::phaseStart("rechat_target_selection", [
                    "speaker" => $rechatPayload["speaker"] ?? "",
                    "listener_hint" => $rechatPayload["listener_hint"] ?? "",
                    "target_hint" => $rechatPayload["rechat_target_hint"] ?? "",
                    "audience_count" => is_array($rechatPayload["audience"] ?? null) ? count($rechatPayload["audience"]) : 0,
                ]);
                $resolvedRechatTarget = synthResolveServerSideRechatTarget($rechatPayload);
                \Logger::phaseEnd("rechat_target_selection", [
                    "speaker" => $resolvedRechatTarget["speaker"] ?? "",
                    "selected" => $resolvedRechatTarget["selected"] ?? "",
                    "mode" => $resolvedRechatTarget["mode"] ?? "",
                    "candidate_count" => is_array($resolvedRechatTarget["candidates"] ?? null) ? count($resolvedRechatTarget["candidates"]) : 0,
                ], "info");
                \Synth\Bootstrap::set('RECHAT_REQUEST_PAYLOAD', $rechatPayload);
                \Synth\Bootstrap::set('RECHAT_RESOLVED_TARGET', $resolvedRechatTarget);

                if (empty($resolvedRechatTarget["selected"])) {
                    \Logger::info("[RECHAT_SELECT] No valid responder selected; terminating rechat");
                    terminate();
                }

                \Logger::phaseStart("rechat_profile_switch", [
                    "selected" => $resolvedRechatTarget["selected"],
                ]);
                $synthRechatProfileSwitched = synthSwitchActiveNpcProfile($resolvedRechatTarget["selected"]);
                \Logger::phaseEnd("rechat_profile_switch", [
                    "selected" => $resolvedRechatTarget["selected"],
                    "status" => $synthRechatProfileSwitched ? "ok" : "failed",
                    "connector" => \Synth\Bootstrap::config("TTSFUNCTION") ?? "",
                    "llm" => \Synth\Bootstrap::config("CONNECTOR") ?? (\Synth\Bootstrap::config("CURRENT_CONNECTOR") ?? ""),
                ], $synthRechatProfileSwitched ? "info" : "warn");
                if (!$synthRechatProfileSwitched) {
                    \Logger::warn("[RECHAT_SELECT] Failed to switch active NPC profile to " . $resolvedRechatTarget["selected"]);
                    terminate();
                }
            }

            $rechatHistory=DataRechatHistory();
            $currentSpeakerName = trim((string)(\Synth\Bootstrap::config("SYNTH_NAME") ?? ""));

            // Pre-calculated rechat budget with final-round closing prompt

            $sessionKey = \Synth\Bootstrap::has('RECHAT_RESOLVED_TARGET')
                ? synthBuildServerSideRechatSessionKey(\Synth\Bootstrap::config("RECHAT_RESOLVED_TARGET"))
                : md5(\Synth\Bootstrap::config("SYNTH_NAME") . "_" . floor(time() / 120));
            $budgetFile = \Synth\Lib\RuntimeTemp::path("synth_rechat_" . $sessionKey . ".json");
            $budgetStateWindow = 120;
            $budgetState = null;

            if (file_exists($budgetFile)) {
                $loadedBudgetState = json_decode(file_get_contents($budgetFile), true);
                if (is_array($loadedBudgetState) &&
                    isset($loadedBudgetState["budget"]) &&
                    isset($loadedBudgetState["used"]) &&
                    isset($loadedBudgetState["ts"]) &&
                    (time() - intval($loadedBudgetState["ts"]) <= $budgetStateWindow)) {
                    $budgetState = $loadedBudgetState;
                } else {
                    @unlink($budgetFile);
                }
            }

            if (!is_array($budgetState)) {
                $budget = 0;
                for ($i = 0; $i < intval(\Synth\Bootstrap::config("RECHAT_H")); $i++) {
                    if (rand(1, 100) <= intval(\Synth\Bootstrap::config("RECHAT_P"))) {
                        $budget++;
                    } else {
                        break; // probability failed - chain ends here
                    }
                }
                if ($budget === 0) {
                    \Logger::info("Rechat: pre-roll determined 0 rounds - terminating");
                    terminate();
                }
                $budgetState = ['budget' => $budget, 'used' => 0, 'ts' => time()];
            }

            $budget = intval($budgetState['budget'] ?? 0);
            $currentRound = intval($budgetState['used'] ?? 0);
            if ($currentRound >= $budget) {
                \Logger::info("Rechat: pre-roll budget exhausted ({$currentRound}/{$budget}) - terminating");
                \Logger::info(("[RECHAT_COUNT] exhausted speaker=" . \Synth\Bootstrap::config('SYNTH_NAME') . " chain_id=") .
                    (isset(\Synth\Bootstrap::config('RECHAT_RESOLVED_TARGET')["chain_id"]) ? \Synth\Bootstrap::config("RECHAT_RESOLVED_TARGET")["chain_id"] : "") .
                    " used={$currentRound} budget={$budget}");
                @unlink($budgetFile);
                terminate();
            }

            $budgetState['used'] = $currentRound + 1;
            $budgetState['ts'] = time();
            file_put_contents($budgetFile, json_encode($budgetState));
            \Logger::info(("[RECHAT_COUNT] speaker=" . \Synth\Bootstrap::config('SYNTH_NAME') . " chain_id=") .
                (isset(\Synth\Bootstrap::config('RECHAT_RESOLVED_TARGET')["chain_id"]) ? \Synth\Bootstrap::config("RECHAT_RESOLVED_TARGET")["chain_id"] : "") .
                " used={$budgetState['used']} budget={$budget}");

            // All gates passed - detect final round and inject closing prompt
            if ($currentRound + 1 >= $budget) {
                self::appendVolatileRechatNote("[This is your final response in this exchange. Conclude your current thought naturally - you are not leaving, just finishing what you were saying for now.]");
                \Logger::info("Rechat: final round ({$currentRound}/{$budget}) - closing prompt injected");
            }


            if ($currentRound > 1) {
                // Lets make rechat wait a bit, so events while NPCs are speaking get into context// disabled if using new rechat fire event
                \SemaphoreManager::release("MAIN");
                // Check if this conflicts with smart rechat
                // Is this doing something?
                $semaphore_timeout = \Synth\Bootstrap::config("SEMAPHORES_TIMEOUT") ?? 300;
                if (!SemaphoreWait("MAIN", $semaphore_timeout, 1007, function() use ($db, $gameRequest) {
                    if (\Synth\Core\DbManager\Dao\ContextEventDao::current($db)->hasUserInputAfter($gameRequest[1])) {
                        \Logger::warn("[main] rechat event - generation stopped because user_input. " .__FILE__ . " " . __LINE__); // debug
                        terminate();
                    }
                    return true;
                })) {
                    \Logger::warn("[main] rechat event - semaphore wait failed in " .__FILE__ . " " . __LINE__);
                    terminate();
                }
            }

            // RANDOM NARRATION - Narrator visual scene descriptions
            // Trigger after any NPC response (after first NPC responds to player)
            // AND only on "rechat" events (not on events already converted to "narration")
            // AND only if The Narrator wasn't the last speaker (prevent consecutive narrations)
            if (!empty(\Synth\Bootstrap::config('RANDOM_NARATION')) && \Synth\Bootstrap::config("RANDOM_NARATION") && $gameRequest[0] === "rechat" && sizeof($rechatHistory) >= 1) {
                // Check if the last event was a narration event (if so, skip to prevent consecutive narrations)
                $wasLastNarration = (\Synth\Core\DbManager\Dao\ContextEventDao::current($db)->latestTypeAmong(['rechat', 'narration']) === 'narration');

                // Check cooldown - ensure at least N non-narration events occurred since last narration
                $cooldownRounds = \Synth\Bootstrap::has('RANDOM_NARRATION_COOLDOWN') ? intval(\Synth\Bootstrap::config("RANDOM_NARRATION_COOLDOWN")) : 2;
                $eventCount = \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->countSinceNarration() ?? 999;

                // Skip if cooldown hasn't passed
                if ($eventCount < $cooldownRounds) {
                    \Logger::info("[RANDOM_NARRATION] Skipped - Cooldown active (events since last: {$eventCount}, required: {$cooldownRounds})");
                } else if ($wasLastNarration) {
                    \Logger::info("[RANDOM_NARRATION] Skipped - Last event was narration, preventing consecutive narrations");
                } else {
                    $randomChance = rand(1, 100);
                    $narrationChance = \Synth\Bootstrap::has('RANDOM_NARATION_CHANCE') ? intval(\Synth\Bootstrap::config("RANDOM_NARATION_CHANCE")) : 15;

                    if ($randomChance <= $narrationChance) {
                        \Logger::info("[RANDOM_NARRATION] Triggered (chance: $randomChance <= $narrationChance)");

                    // Switch to The Narrator profile temporarily
                    $narrator = new \Synth\Core\DbManager\Settings\Narrator();
                    $narratorData = $narrator->getNarratorData();

                    if ($narratorData && isset($narratorData["profile_id"])) {
                        // Store current profile data
                        $originalSYNTHName = \Synth\Bootstrap::config("SYNTH_NAME");

                        // Load Narrator profile - set connector and profile first, character data last
                        $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
                        $currentProfileData = $profile->getById($narratorData["profile_id"]);

                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster(); // LLMRandomizer persists connector state through NPC metadata
                        $connectorSlot = \LLMRandomizer::getConnectorSlot($currentProfileData, $narratorData, $npcMaster);
                        $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                        $currentConnectorData = $connector->getById($connectorId);

                        $connector->setOldGlobals($currentConnectorData);
                        $profile->setOldGlobals($currentProfileData);

                        // Load narrator character data into GLOBALS
                        $narrator->loadCharacterIntoGlobals();

                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);

                        // Load random narration prompt from database with fallback
                        $narrationPrompt = null;
                        try {
                            $promptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('random_narration_prompt');
                            if ($promptData) {
                                // Use custom_prompt if set, otherwise use default_prompt
                                $narrationPrompt = (!empty($promptData['custom_prompt'])) ? $promptData['custom_prompt'] : $promptData['default_prompt'];
                                \Logger::info("[RANDOM_NARRATION] Loaded prompt from database (custom: " . (!empty($promptData['custom_prompt']) ? 'yes' : 'no') . ")");
                            }
                        } catch (\Exception $e) {
                            \Logger::warn("[RANDOM_NARRATION] Failed to load prompt from database, using hardcoded fallback: " . $e->getMessage());
                        }

                        // Hardcoded fallback if database query failed or returned no results
                        if (!$narrationPrompt) {
                            $narrationPrompt = 'Describe the current scene visually using ONLY details from the provided context. Focus on the characters present - their appearance, expressions, body language, and what they\'re wearing. Include environmental details like lighting and atmosphere. Keep it grounded and concise (2-3 sentences). Do not invent new information, advance the plot, or include dialogue.';
                            \Logger::info("[RANDOM_NARRATION] Using hardcoded fallback prompt");
                        }

                        // Mark this as a narration event (not a regular rechat)
                        $gameRequest[0] = "narration";

                        // Send event type header IMMEDIATELY before any output
                        // This must be done early so C++ plugin knows this is narration
                        header("X-Event-Type: narration");
                        \Logger::info("[RANDOM_NARRATION] Sent X-Event-Type: narration header");

                        // Store narration prompt for later injection (after PromptManager\TurnPrompts builds the prompt table)
                        \Synth\Bootstrap::set('RANDOM_NARRATION_PROMPT', $narrationPrompt);

                        \Logger::info("[RANDOM_NARRATION] Executing as The Narrator with narration request");

                        // Process will continue with Narrator profile loaded
                        // After response, it will send to game as normal narrator dialogue
                    } else {
                        \Logger::warn("[RANDOM_NARRATION] Skipped - Narrator profile not found");
                    }
                    } else {
                        \Logger::trace("[RANDOM_NARRATION] Not triggered (chance: $randomChance > $narrationChance)");
                    }
                }
            }

            $visibleChatStateSql = synthBuildChatDeliveryStateSql('delivery_state');
        $sqlfilter=" and (type in ('prechat','inputtext','logaction','infoaction','death','itemfound','itemtransfer','backgroundchat') or (type='chat' and {$visibleChatStateSql} and data like '(Context%') )";  // Use prechat
            // chat entries starting by "(Context%" are standard fallout dialogue

            if (!filter_var(\Synth\Bootstrap::config("RECHAT_ALLOW_ACTIONS") ?? false, FILTER_VALIDATE_BOOLEAN)) {
                \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);       // Enabling this can be funny => CHAOS MODE
            }
            \Logger::phaseEnd("rechat_pre_management", [
                "type" => $gameRequest[0] ?? "",
                "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                "resolved_target" => \Synth\Bootstrap::config("RECHAT_RESOLVED_TARGET")["selected"] ?? "",
            ], "info");

        } else
            $sqlfilter=" and type<>'prechat' "; // Will dismiss prechat entries by default. prechat are LLM responses still not displayed in-game

        return $sqlfilter;
    }

    /**
     * Injects sealed opening-turn group orders (both this companion's accepted order and what the other companions
     * accepted) into PROMPT_HEAD for subsequent Rechat turns of the same conversation.
     *
     * @param array<string, mixed>|null $speakerIdentity
     */
    public static function injectSealedGroupOrders(string $chainKey, ?array $speakerIdentity): string
    {
        if ($chainKey === '' || $speakerIdentity === null) {
            return '';
        }
        $sealed = \Synth\Managers\ActionsManager\CompanionOrders::sealedGroupOrders($chainKey);
        if ($sealed['accepted'] === [] && $sealed['refusals'] === []) {
            return '';
        }
        $actorKey = \synth_wait_actor_key($speakerIdentity);
        if ($actorKey === null) {
            return '';
        }
        $declined = !empty($sealed['refusals'][$actorKey]);
        $note = \Synth\Managers\ActionsManager\CompanionOrders::rechatOrderInstructions($sealed['accepted'], $actorKey, $declined);
        if ($note !== '') {
            self::appendVolatileRechatNote($note);
        }

        return $note;
    }

    /**
     * Appends a per-turn Rechat directive to the volatile prompt buffer rather than mutating PROMPT_HEAD,
     * keeping messages[0] invariant for LLM prompt-prefix caching (CHIM 4 parity).
     */
    private static function appendVolatileRechatNote(string $note): void
    {
        $note = trim($note);
        if ($note === '') {
            return;
        }
        $existing = trim(strval(\Synth\Bootstrap::config('SYNTH_RECHAT_VOLATILE_NOTES') ?? ''));
        \Synth\Bootstrap::set(
            'SYNTH_RECHAT_VOLATILE_NOTES',
            $existing === '' ? $note : ($existing . "\n" . $note)
        );
    }
}

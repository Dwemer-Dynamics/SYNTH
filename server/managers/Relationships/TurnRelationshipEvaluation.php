<?php

namespace Synth\Managers\Relationships;

use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\DialogueManager\TurnState;

// The relationship evaluation after a legacy dialogue turn's model call, formerly Legacy/postrequest.php. Native
// (protocol v2) turns skip it: their evidence is accepted at protocol completion. With a dedicated connector
// (RELLLM_CONNECTOR) it queues the speaker's reply, the turn's events, the player's input, a director instruction and
// the listener for the background worker (Legacy/worker.php), so no relationship model call blocks the turn; without
// one it applies the #REL: commands in the completed reply. When the speaker talked to another NPC, the evaluation
// covers that pair. Moved unchanged (R07c); it creates no plain globals.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRelationshipEvaluation
{
    // $currentNpcData: the speaker's NPC row the pipeline loaded.
    public static function run(TurnContext $turn, $currentNpcData): void
    {
        $gameRequest = $turn->gameRequest;

        require_once \Synth\Bootstrap::enginePath() . "managers/Relationships/Native/relationship_runtime.php";

        // Native evidence is accepted only by final protocol completion. Its dedicated lanes run in the service manager.
        if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) return;

        // Master toggle - if disabled, skip everything
        if (!synthRelationshipSettingEnabled()) {
            return;
        }

        // Ensure Logger is available
        require_once \Synth\Bootstrap::enginePath() . "lib/legacy_logger.php";

        // Entry-level logging - track when this runs and for which NPC
        $_relEntryNpcName = \Synth\Bootstrap::config("SYNTH_NAME") ?? 'NULL';
        \Logger::debug("[REL-ENTRY] postrequest.php loaded for SYNTH_NAME='{$_relEntryNpcName}'");

        // Get NPC name - check multiple sources
        // Priority: SYNTH profile data > currentNpcData > SYNTH_NAME fallback
        $npcName = null;
        $npcNameSource = 'none';

        if (isset(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA')["npc_name"])) {
            $npcName = \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA")["npc_name"];
            $npcNameSource = 'SYNTH_CORE_CURRENT_NPC_DATA';
        } elseif (isset($currentNpcData["npc_name"])) {
            $npcName = $currentNpcData["npc_name"];
            $npcNameSource = 'currentNpcData';
        } elseif (!empty(\Synth\Bootstrap::config('SYNTH_NAME'))) {
            $npcName = \Synth\Bootstrap::config("SYNTH_NAME");
            $npcNameSource = 'SYNTH_NAME';
        }

        \Logger::debug("[REL-DEBUG] NPC name resolution: '{$npcName}' from {$npcNameSource}");

        if (!$npcName) {
            return; // No NPC context
        }

        // Skip The Narrator - relationships don't apply to the narrator
        if ($npcName === "The Narrator") {
            return;
        }

        // Determine who the NPC was talking to (listener)
        // PRIORITY ORDER:
        // 1. SCRIPTLINE_LISTENER_ATOMIC - set during response processing (most reliable)
        // 2. Speech table query - fallback for edge cases
        $listenerName = null;
        $listenerSource = 'none';

        if (!empty(\Synth\Bootstrap::config('SCRIPTLINE_LISTENER_ATOMIC'))) {
            $listenerName = \Synth\Bootstrap::config("SCRIPTLINE_LISTENER_ATOMIC");
            $listenerSource = 'SCRIPTLINE_LISTENER_ATOMIC';
        } elseif (!empty(\Synth\Bootstrap::config('SCRIPTLINE_LISTENER'))) {
            // SCRIPTLINE_LISTENER may have multiple listeners comma-separated, take first
            $listeners = explode(',', \Synth\Bootstrap::config("SCRIPTLINE_LISTENER"));
            $listenerName = trim($listeners[0]);
            $listenerSource = 'SCRIPTLINE_LISTENER';
        } else {
            // Fallback to speech table (may have race condition issues)
            $listenerName = self::conversationListener($npcName);
            $listenerSource = 'speech_table';
        }

        $isNpcToNpcConversation = self::isValidNpcTarget($listenerName);

        // Debug: Always log listener detection
        \Logger::debug("[REL-DEBUG] Speaker: {$npcName}, Listener: " . ($listenerName ?? 'NULL') . " (from {$listenerSource}), IsNpcToNpc: " . ($isNpcToNpcConversation ? 'YES' : 'NO'));

        if ($isNpcToNpcConversation) {
            \Logger::info("[REL] NPC-to-NPC conversation detected: {$npcName} -> {$listenerName}");
        }

        \Logger::info("[REL] Processing relationship evaluation for NPC: {$npcName}");

        // Get NPC ID
        $npcId = null;
        if (!empty(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA')["id"])) {
            $npcId = intval(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA")["id"]);
        } elseif (isset($currentNpcData["id"]) && intval($currentNpcData["id"]) > 0) {
            $npcId = intval($currentNpcData["id"]);
        } elseif (!empty(\Synth\Bootstrap::config('SYNTH_ID'))) {
            $npcId = intval(\Synth\Bootstrap::config("SYNTH_ID"));
        } else {
            // Look up by name
            $npcRow = (new \Synth\Core\DbManager\Dao\RelationshipLegacyDao(\Synth\Bootstrap::db()))->npcIdByName($npcName);
            if ($npcRow) {
                $npcId = intval($npcRow['id']);
            }
        }

        // When Sentiments owns NPC -> player evaluation for this NPC, yield player-only legacy updates; NPC -> NPC stays active.
        if (!$isNpcToNpcConversation && $npcId) {
            require_once \Synth\Bootstrap::enginePath() . "managers/Relationships/Native/synth_relationship_policy.php";
            if (synth_relationship_should_yield_player_evaluation(\Synth\Bootstrap::db(), $npcId, true)) {
                return;
            }
        }

        // Check if RelationshipLLM is configured
        $useRelLLM = synthRelationshipUsesDedicatedConnector();

        if ($useRelLLM && $npcId) {
            // MODE 1: ASYNC - Queue evaluation for processing by background worker
            // This prevents LLM calls from blocking the current response
            require_once __DIR__.'/Legacy/async_queue.php';

            // Build context from current conversation
            $context = [];

            // Get recent dialogue
            if (!empty(TurnState::current()->talkedSoFar)) {
                $context['dialogue'] = TurnState::current()->talkedSoFar;
            }

            // Get recent events from buffer
            if (!empty(\Synth\Bootstrap::config('BUFFER'))) {
                $context['events'] = [];
                foreach (\Synth\Bootstrap::config("BUFFER") as $item) {
                    if (isset($item['content'])) {
                        $context['events'][] = $item['content'];
                    }
                }
            }

            // Player's last input - only if this was a player-initiated request
            // inputtext = player spoke, other request types = NPC-initiated (Board Chat, etc.)
            $playerInputTypes = ["inputtext", "inputtext_s"];
            if (isset($gameRequest[0]) && in_array($gameRequest[0], $playerInputTypes) && !empty($gameRequest[3])) {
                $playerAction = $gameRequest[3];
                // Remove "PlayerName:" prefix if present (e.g., "Bannon:Hello" -> "Hello")
                $playerAction = preg_replace('/^[A-Za-z]+:\s*/', '', $playerAction);
                // Also remove "(Talking to everyone)" or similar tags
                $playerAction = preg_replace('/\s*\(Talking to [^)]+\)\s*$/i', '', $playerAction);
                $context['player_action'] = trim($playerAction);
            }
            // If request type is NOT player input (e.g., rechat, radiant, etc.), player_action stays empty
            // This prevents NPC-to-NPC exchanges from triggering Player relationship evals

            // Rolemaster instruction context - helps explain WHY the NPC behaved a certain way
            // Example: If Director instructed "be rude to everyone", the relationship model should know
            // this was directed behavior, not the NPC's natural disposition
            if (isset($gameRequest[0]) && $gameRequest[0] === "instruction" && !empty($gameRequest[3])) {
                $context['director_instruction'] = $gameRequest[3];
                \Logger::debug("[REL-DEBUG] Captured director instruction: " . substr($gameRequest[3], 0, 100));
            }

            // Nearby NPCs (loaded AI agents) - for filtering relationship context
            if (!empty(\Synth\Bootstrap::config('CACHE_PEOPLE'))) {
                $context['nearby_npcs'] = TurnRelationshipContext::peopleList(\Synth\Bootstrap::config("CACHE_PEOPLE"));
            }

            // Add listener name to context for explicit SPEAKER/LISTENER identification
            $context['listener_name'] = $isNpcToNpcConversation ? $listenerName : 'Player';

            // Get the NPC's response
            $npcResponse = !empty(TurnState::current()->talkedSoFar) ? implode(" ", TurnState::current()->talkedSoFar) : "";

            // Clean up: If NPC response starts with player's text (echo bug), remove it
            // This happens when the main LLM accidentally echoes the player's input
            if (!empty($context['player_action']) && !empty($npcResponse)) {
                $playerText = $context['player_action'];
                // Remove "Name:" prefix from player text if present
                $playerText = preg_replace('/^[A-Za-z]+:\s*/', '', $playerText);
                // If NPC response starts with player's words, strip them
                if (stripos($npcResponse, substr($playerText, 0, 50)) === 0) {
                    // Find where player text ends and NPC response begins
                    $playerLen = strlen($playerText);
                    if (strlen($npcResponse) > $playerLen) {
                        $npcResponse = trim(substr($npcResponse, $playerLen));
                        \Logger::debug("[REL-DEBUG] Stripped echoed player text from NPC response");
                    }
                }
            }

            // Get listener NPC ID if this is NPC-to-NPC conversation
            $listenerNpcId = null;
            if ($isNpcToNpcConversation) {
                $listenerNpcId = self::npcIdByName($listenerName);
                if (!$listenerNpcId) {
                    \Logger::warn("[REL] NPC-to-NPC: Could not find NPC ID for listener '{$listenerName}'");
                }
            }

            // Debug: Log what we're processing
            $requestType = $gameRequest[0] ?? 'unknown';
            $hasPlayerAction = !empty($context['player_action']);
            \Logger::info("[REL] Queueing {$npcName}: request_type={$requestType}, has_player_action=" . ($hasPlayerAction ? 'YES' : 'NO') . ", is_npc2npc=" . ($isNpcToNpcConversation ? 'YES' : 'NO'));

            // ASYNC: Queue evaluation for background worker processing
            // This ensures relationship LLM calls NEVER block the main chat flow
            // The worker.php daemon processes these in the background
            _relQueueEvaluation([
                'npc_id' => $npcId,
                'npc_name' => $npcName,
                'npc_response' => $npcResponse,
                'context' => $context,
                'is_npc2npc' => $isNpcToNpcConversation,
                'listener_npc_id' => $listenerNpcId,
                'listener_name' => $listenerName,
                'has_player_action' => $hasPlayerAction
            ]);
        }

        if (!$useRelLLM && !empty(TurnState::current()->talkedSoFar)) {
            synthRelationshipProcessInlineCompletedResponse(
                TurnState::current()->talkedSoFar,
                (string)$npcName
            );
        }
    }

    /**
     * Get the listener from the most recent speech entry for this NPC
     * Returns the listener name, or null if not found/not applicable
     */
    private static function conversationListener($speakerName)
    {
        $row = (new \Synth\Core\DbManager\Dao\RelationshipLegacyDao(\Synth\Bootstrap::db()))->lastSpeechOf($speakerName);
        return $row ? $row['listener'] : null;
    }

    /**
     * Check if a name is the Player (compare against PLAYER_NAME)
     */
    private static function isPlayer($name)
    {
        if (empty($name)) return false;
        $playerName = \Synth\Bootstrap::config("PLAYER_NAME") ?? "Player";
        // Case-insensitive comparison
        return strcasecmp($name, $playerName) === 0 || strcasecmp($name, "Player") === 0;
    }

    /**
     * Check if a name is a valid NPC for relationship tracking
     * Returns false for Narrator, Player, empty, or system entities
     */
    private static function isValidNpcTarget($name)
    {
        if (empty($name)) return false;
        if ($name === "The Narrator") return false;
        if (self::isPlayer($name)) return false;
        return true;
    }

    /**
     * Get NPC ID by name
     */
    private static function npcIdByName($npcName)
    {
        $npcRow = (new \Synth\Core\DbManager\Dao\RelationshipLegacyDao(\Synth\Bootstrap::db()))->npcIdByName($npcName);
        return $npcRow ? intval($npcRow['id']) : null;
    }
}

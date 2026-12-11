<?php

namespace Synth\Managers\CharacterManager;

use Synth\Managers\DialogueManager\TurnContext;

// Before the prompt is built: marks direct Narrator dialogue (DIRECT_NARRATOR_DIALOGUE) and re-loads the Narrator's
// runtime profile, connector and character for a Narrator-scoped turn that loaded an NPC profile. Moved unchanged from
// main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnNarratorScope
{
    public static function resync(TurnContext $turn): void
    {
        $gameRequest = &$turn->gameRequest;

        \Synth\Bootstrap::set('DIRECT_NARRATOR_DIALOGUE', (
            $gameRequest[0] === "narrator_inputtext"
            || (
                synth_protocol_response_is_narrator()
                && in_array($gameRequest[0], ["cheatmode", "instruction"], true)
            )
        ));

        // Narrator-scoped requests must execute with the narrator runtime profile even
        // when the inbound request still carries a valid NPC profile hash. If that hash
        // wins earlier profile loading, narrator-only actions get filtered out of the
        // runtime function list before response processing.
        $ownedResponseRole=synth_protocol_owned_response_role();
        if ($ownedResponseRole!==null && $ownedResponseRole!=='narrator') \Synth\Bootstrap::set('DIRECT_NARRATOR_DIALOGUE', false);
        $isNarratorScopedRequest = in_array($gameRequest[0], [
            "narrator_inputtext",
            "narration",
            "narrator_welcome",
            "narrator_quest_comment",
        ], true) || (
            synth_protocol_response_is_narrator()
            && in_array($gameRequest[0], ["cheatmode", "instruction"], true)
        );

        if ($ownedResponseRole!==null) $isNarratorScopedRequest=$ownedResponseRole==='narrator';
        if ($isNarratorScopedRequest && !synth_protocol_response_is_narrator()) {
            
        $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            $narratorData = $narrator->getNarratorData();

            if ($narratorData && isset($narratorData["profile_id"])) {
                $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
                $currentProfileData = $profile->getById($narratorData["profile_id"]);

                if ($currentProfileData) {
                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                    $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
                    $connectorSlot = \LLMRandomizer::getConnectorSlot($currentProfileData, $narratorData, $npcMaster);
                    $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                    $currentConnectorData = $connector->getById($connectorId);

                    if ($currentConnectorData) {
                        $connector->setOldGlobals($currentConnectorData);
                        $profile->setOldGlobals($currentProfileData);
                        $narrator->loadCharacterIntoGlobals();

                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
                        \Synth\Bootstrap::set('CURRENT_CONNECTOR', $currentConnectorData['driver'] ?? (\Synth\Bootstrap::config("CURRENT_CONNECTOR") ?? ""));
            \Synth\Bootstrap::forget('SYNTH_CORE_CURRENT_NPC_DATA');
                        \Synth\Bootstrap::set('IS_NPC', false);
                        \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);

                        error_log("[CORE SYSTEM] Re-synced narrator runtime profile before prompt build");
                    } else {
                        error_log("[CORE SYSTEM] Failed to re-sync narrator runtime profile: connector not found");
                    }
                } else {
                    error_log("[CORE SYSTEM] Failed to re-sync narrator runtime profile: profile not found");
                }
            } else {
                error_log("[CORE SYSTEM] Failed to re-sync narrator runtime profile: narrator data missing");
            }
        }
    }
}

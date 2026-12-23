<?php

namespace Synth\Managers\ActionsManager;

// Offers a trainer NPC's training as an action ("Train<Skill>") when the Training action is enabled. Moved unchanged
// from main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnTrainingAction
{
    // $currentNpcData is the speaker's NPC row as the prompt includes left it.
    public static function offer($currentNpcData): void
    {
        // Inject training function for trainer NPCs (only if Training is enabled)
        if (in_array('Training', \Synth\Bootstrap::config("ENABLED_FUNCTIONS")) && isset($currentNpcData) && $currentNpcData && !synth_protocol_response_is_narrator()) {
            $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
            $extended = $npcMaster->getExtendedData($currentNpcData);
            if (isset($extended['class']['teaches']) && !empty($extended['class']['teaches'])) {
                $skill = $extended['class']['teaches'];
                $maxLevel = isset($extended['class']['max_training_level']) ? intval($extended['class']['max_training_level']) : 0;

                // Convert level to tier name
                $tier = 'Novice';
                if ($maxLevel >= 100) {
                    $tier = 'Master';
                } elseif ($maxLevel >= 75) {
                    $tier = 'Expert';
                } elseif ($maxLevel >= 50) {
                    $tier = 'Adept';
                } elseif ($maxLevel >= 25) {
                    $tier = 'Apprentice';
                }

                $functionName = "Train" . ucfirst($skill);
                \Synth\Bootstrap::append('FUNCTIONS', [
                    "name" => $functionName,
                    "description" => (function_exists('synthGetPromptCharacterName') ? synthGetPromptCharacterName() : \Synth\Bootstrap::config("SYNTH_NAME")) . " offers {$tier} {$skill} training.",
                    "parameters" => [
                        "type" => "object",
                        "properties" => [
                            "target" => [
                                "type" => "string",
                                "description" => "Keep it blank",
                            ],
                        ],
                        "required" => [""],
                    ],
                ]);
                \Synth\Bootstrap::append('ENABLED_FUNCTIONS', $functionName);
                \Synth\Bootstrap::setAt('F_NAMES', $functionName, $functionName);
            }
        }
    }
}

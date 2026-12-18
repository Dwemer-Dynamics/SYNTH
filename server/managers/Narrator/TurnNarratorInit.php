<?php

namespace Synth\Managers\Narrator;

// Readies the Narrator for an admitted legacy turn, formerly processor/narrator_init.php: gives it the default Narrator
// profile (or profile 1) when it has none and the TheNarrator voice when it has no voice. Returns the Narrator, or null
// when it could not be created. Moved unchanged (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnNarratorInit
{
    public static function init(): ?\Synth\Core\DbManager\Settings\Narrator
    {
        $narrator = null;
        try {

            $narrator = new \Synth\Core\DbManager\Settings\Narrator();

            // Ensure narrator has a profile_id set (default to profile 1 if not set)
            $profileId = $narrator->getProfileId();
            if ($profileId === null) {
                $profileMgr = new \Synth\Core\DbManager\Characters\CoreProfile();
                $defProfile = $profileMgr->getDefaultNarrator();
                // A concurrent explicit selection wins over this initial default.
                \Synth\Managers\ConfigManager\ConfigManager::forSession(\Synth\Bootstrap::db())
                    ->setDefault('narrator', 'profile_id', (string) ($defProfile['id'] ?? 1));
            }

            // Ensure voiceid is set
            if (!$narrator->get('voiceid')) {
                $narrator->set('voiceid', 'TheNarrator');
            }
        } catch (\Exception $e) {
            // Narrator initialization failed, will use defaults
            \Logger::warn("Narrator initialization failed: " . $e->getMessage());
        }

        return $narrator;
    }
}

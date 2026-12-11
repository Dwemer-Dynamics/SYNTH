<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\DialogueManager\TurnContext;

// A player's general gift offer opens the inventory exchange menu and ends the turn with no model call
// (Native/synth_gift_menu.php). Moved unchanged from main_synth_pipeline.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnGiftMenuHandoff
{
    public static function run(TurnContext $turn): void
    {
        if (!$turn->autoChat && synth_gift_menu_try_handoff($turn->db, \Synth\Bootstrap::requestEvent()['json'] ?? [])) exit;
    }
}

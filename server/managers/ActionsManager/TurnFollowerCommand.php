<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\DialogueManager\TurnContext;

// Classifies the player's line once against the negotiated action catalog (jev and two-step actions), then ends the
// turn when a clear wait command completes as an action-only response (Native/synth_wait_actions.php). Moved unchanged
// from main_synth_pipeline.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnFollowerCommand
{
    public static function run(TurnContext $turn): void
    {
        // Classify once after claimed input/history logging and the negotiated action
        // catalog are ready, while the immutable capture can still pass its freshness
        // checks. A clear follower command completes an action-only response before
        // history, quest, memory or dialogue work; the verified result drives speech.
        require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/synth_jev_actions.php';
        synth_jev_prepare_actions($turn->db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $turn->transcript);
        TwoStepActions::prepare(\Synth\Bootstrap::requestEvent()['json'] ?? [], $turn->transcript);
        // COMBAT_DECIDE_FIRST: in a fight, one decision call may pick Attack, Surrender, Consume or Equip Item from the
        // player's line and queue it ahead of the reply lines; the reply is told, and no other route picks a second action.
        if (CombatDecideFirst::prepare($turn->db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $turn->transcript)) return;
        // A group companion order ("You two, take a seat", GROUP_ORDER_COMMANDS) rides the ordinary reply instead of the
        // wait handoffs; a mixed "follow me" releases its wait-held members in that same reply. With GROUP_ORDER_WILLINGNESS
        // one bounded decision call first keeps only the members who accept; nobody left still skips the single path.
        require_once __DIR__.'/CompanionOrders.php';
        $wireEvent = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (CompanionOrders::prepareGroup($turn->db, $wireEvent, $turn->transcript)) {
            if (CompanionOrders::withholdsListenerOrders($wireEvent)) {
                TurnActionScope::withholdOrderActions();
            }
            return;
        }
        // A group wait order ("Both of you, wait here", WAIT_GROUP_COMMANDS) runs first; otherwise the single path is unchanged.
        if (synth_wait_try_group_handoff($turn->db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $turn->transcript)) exit;
        if (synth_wait_try_jev_handoff($turn->db, \Synth\Bootstrap::requestEvent()['json'] ?? [], $turn->transcript)) exit;
    }
}

<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\DialogueManager\TurnResponse;

// An exact combat identification question gets a direct NPC reply and ends the turn with no model, action or rechat
// call (Native/synth_combat_target.php). Moved unchanged from main_synth_pipeline.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnCombatIdentification
{
    public static function reply(TurnContext $turn): void
    {
        // Exact identification questions run after ordinary owned input/history logging.
        // Normal NPC emission retains speech policy, history, TTS and cancellation; no model/action/rechat path follows.
        $combatIdentification=synth_combat_identification_reply($turn->db,\Synth\Bootstrap::requestEvent()['json'] ?? [],$turn->transcript);
        if ($combatIdentification!==null) {
            synth_protocol_assert_request_active();
            // TtsStudio/Native/player_tts.php reads the turn's $gameRequest from the including scope.
            $gameRequest = $turn->gameRequest;
            require dirname(__DIR__).'/TtsStudio/Native/player_tts.php';
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $combatIdentification['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
            returnLines([$combatIdentification['text']],true,false);
            synth_protocol_assert_request_active();
            synth_protocol_ensure_response_started();
            synth_protocol_write_response_line('status',['code'=>'combat_identification_complete'],synth_protocol_next_line_suffix('status'));
            TurnResponse::finishDirectReply();
        }
    }
}

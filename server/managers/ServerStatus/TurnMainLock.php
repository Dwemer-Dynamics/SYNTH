<?php

namespace Synth\Managers\ServerStatus;

use Synth\Managers\DialogueManager\TurnContext;

// The MAIN lock of an admitted legacy turn: every request type except the fast commands waits for the logical MAIN
// semaphore (released when the response is emitted) and reports a backend failure when the wait fails. Player info and new game
// requests then wait a second for their data. Moved unchanged from main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnMainLock
{
    public static function acquire(TurnContext $turn): void
    {
        $gameRequest = &$turn->gameRequest;

        $fast_commands = ["updateprofile","updateprofile_narrator","diary","diary_narrator","diary_player","setconf","request","_speech","captured_dialogue",
            "infoaction","status_msg","delete_event","itemfound","chat","goodnight","waitstart","waitstop",
            "updateprofiles_batch_async","core_profile_assign","switchrace","combatbark",
            "region"];

        \Synth\Bootstrap::set('all_fast_commands', $fast_commands);

        $semaphore_timeout = \Synth\Bootstrap::config("SEMAPHORES_TIMEOUT") ?? 300;


        // Use logical id "MAIN" so other code can still find \Synth\Bootstrap::config("SEMAPHORES")["MAIN"]
        if (!in_array($gameRequest[0],$fast_commands)) {
            if (!SemaphoreWait("MAIN", $semaphore_timeout, 1003, null)) {
                \Logger::warn("[main] main semaphore wait failed for {$gameRequest[0]}");
                throw new \RuntimeException("MAIN lock unavailable.");
            }
            \Logger::info("Audit:Lock acquired by {$gameRequest[0]}");
        }

        if (($gameRequest[0]=="playerinfo")||(($gameRequest[0]=="newgame"))) {
            sleep(1);   // Give time to populate data
        }
    }
}

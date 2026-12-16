<?php

namespace Synth\Managers\ReadingManager;

use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\DialogueManager\TurnResponse;

// Companion reading aloud for a legacy dialogue turn: a "read me <title>", "keep reading" or "stop reading" line to the
// addressed NPC (CompanionReading). A passage ends the turn with no model call. Moved unchanged from
// main_synth_pipeline.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnCompanionReading
{
    public static function reply(TurnContext $turn): void
    {
        // A passage is that NPC's ordinary speech (history, subtitles, voice) with no model call; it counts as read once
        // emitted. "Stop reading" ends the reading and the turn goes on as usual, like every other line.
        $companionReading=null;
        if (!$turn->autoChat && !empty(\Synth\Bootstrap::claimedRequest())) {
            $db=$turn->db;
            $readingEvent=\Synth\Bootstrap::requestEvent()['json'] ?? [];
            $companionReading=CompanionReading::reply($db,$readingEvent,
                static fn()=>synth_protocol_current_context($db,$readingEvent),$turn->transcript,strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        }
        if ($companionReading!==null) {
            synth_protocol_assert_request_active();
            // TtsStudio/Native/player_tts.php reads the turn's $gameRequest from the including scope.
            $gameRequest = $turn->gameRequest;
            require dirname(__DIR__).'/TtsStudio/Native/player_tts.php';
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $companionReading['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
            returnLines($companionReading['lines'],true,false);
            synth_protocol_assert_request_active();
            ($companionReading['commit'])();
            synth_protocol_ensure_response_started();
            synth_protocol_write_response_line('status',['code'=>'companion_reading_passage'],synth_protocol_next_line_suffix('status'));
            TurnResponse::finishDirectReply();
        }
    }
}

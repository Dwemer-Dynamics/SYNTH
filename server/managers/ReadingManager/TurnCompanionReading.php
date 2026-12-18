<?php

namespace Synth\Managers\ReadingManager;

use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\DialogueManager\TurnResponse;

// Companion reading aloud for a legacy dialogue turn: a "read me <title>", "keep reading" or "stop reading" line to the
// addressed NPC, or the flat client's automatic reading_continue trigger (CompanionReading). A passage ends the turn with
// no model call. Moved unchanged from main_synth_pipeline.php (R07d).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnCompanionReading
{
    // Set for the turn by remark(): the model answers this continuation with the reader's remark instead of a passage.
    private const REMARK = 'SYNTH_READING_REMARK';

    // Runs after the prompt table is built and before the model request: with READING_COMMENTS on, a continuation due a
    // remark becomes that request's cue, and reply() then lets the model answer instead of reading the next passage.
    public static function remark(TurnContext $turn): void
    {
        \Synth\Bootstrap::forget(self::REMARK);
        if ($turn->autoChat || empty(\Synth\Bootstrap::claimedRequest())) {
            return;
        }
        $db = $turn->db;
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        $reader = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        $every = CompanionReading::commentEvery();
        $remark = $every < 1 ? null : CompanionReading::remark($db, $event,
            static fn () => synth_protocol_current_context($db, $event), $turn->transcript, $reader, $every);
        $PROMPTS = &\Synth\Bootstrap::ref('PROMPTS');
        $type = $turn->gameRequest[0] ?? '';
        if (CompanionReading::isContinueTrigger($event) && isset($PROMPTS[$type]['player_request'])) {
            // The automatic trigger has no player line: its history row says what happened, not a generic observation.
            $PROMPTS[$type]['player_request'] = ['The Narrator: '.$reader.($remark === null ? ' keeps reading aloud.' : ' pauses the reading.')];
        }
        if ($remark === null) {
            return;
        }
        $PROMPTS[$type]['cue'] = [$remark['cue'].' '.(\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? '')];
        ($remark['commit'])();
        \Synth\Bootstrap::set(self::REMARK, true);
    }

    public static function reply(TurnContext $turn): void
    {
        // A passage is that NPC's ordinary speech (history, subtitles, voice) with no model call; it counts as read once
        // emitted. "Stop reading" ends the reading and the turn goes on as usual, like every other line.
        $companionReading=null;
        $readingEvent=\Synth\Bootstrap::requestEvent()['json'] ?? [];
        $remark=!empty(\Synth\Bootstrap::config(self::REMARK));
        if (!$remark && !$turn->autoChat && !empty(\Synth\Bootstrap::claimedRequest())) {
            $db=$turn->db;
            $companionReading=CompanionReading::reply($db,$readingEvent,
                static fn()=>synth_protocol_current_context($db,$readingEvent),$turn->transcript,strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        }
        if ($companionReading!==null) {
            synth_protocol_assert_request_active();
            // Only a real player line keeps its transcript: the automatic trigger has none, and player_tts.php would voice
            // the trigger's Narrator history text as player speech. player_tts.php reads $gameRequest from this scope.
            if (in_array($readingEvent['type'] ?? '', ['input_text', 'input_audio'], true)) {
                $gameRequest = $turn->gameRequest;
                require dirname(__DIR__).'/TtsStudio/Native/player_tts.php';
            }
            \Synth\Bootstrap::set('SCRIPTLINE_LISTENER', $companionReading['listener']['display_name'] ?? \Synth\Bootstrap::config('PLAYER_NAME'));
            returnLines($companionReading['lines'],true,false);
            synth_protocol_assert_request_active();
            ($companionReading['commit'])();
            synth_protocol_ensure_response_started();
            // Detail "continue": the flat client may ask for the next passage once this one was delivered.
            synth_protocol_write_response_line('status',['code'=>'companion_reading_passage']+($companionReading['continue'] ? ['detail'=>'continue'] : []),
                synth_protocol_next_line_suffix('status'));
            TurnResponse::finishDirectReply();
        } elseif (!$remark && CompanionReading::isContinueTrigger($readingEvent)) {
            // An automatic continuation never falls through to the model: with nothing left to read it just ends.
            synth_protocol_ensure_response_started();
            synth_protocol_write_response_line('status',['code'=>'companion_reading_stopped'],synth_protocol_next_line_suffix('status'));
            TurnResponse::finishDirectReply();
        }
    }
}

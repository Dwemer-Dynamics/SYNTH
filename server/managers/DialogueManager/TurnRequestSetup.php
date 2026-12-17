<?php

namespace Synth\Managers\DialogueManager;

use Synth\Bootstrap;

// The legacy dialogue request's setup, formerly at the top of main_synth_pipeline.php: the SYNTH runtime defaults the
// configuration may still override, then the per-turn values and the TurnState the model call reads.
// No strict_types: the values are the same loosely typed runtime values as before.
final class TurnRequestSetup
{
    // Before the runtime session loads conf.php and the general settings, so a stored value still wins over these.
    public static function defaults(): void
    {
        Bootstrap::forget('SYNTH_SPECTATOR_NPC');
        Bootstrap::set('AVOID_TTS_CACHE', true);
        Bootstrap::set('SYNTH_NO_EXAMPLES', true); // Keep prompt examples disabled for the SYNTH runtime.
        Bootstrap::set('MEMORY_THRESHOLD_MODIFIER', 0);    // POST MEMORY
        Bootstrap::set('fallout_start_date', '2287-10-23 00:00:00'); // Fallout 4 start period used for in-game date conversion.
        Bootstrap::set('SYNTH_GAME_ID', "fo4");
        Bootstrap::set('SYNTH_WORLD_NAME', "Commonwealth");
        Bootstrap::set('WORLDKNOWLEDGE_HINT', "");
        Bootstrap::set('WORLDKNOWLEDGE_INJECTED_TOPICS', []);
        Bootstrap::forget('_JSON_BUFFER');
        Bootstrap::set('SEMAPHORES_TIMEOUT', 300);
        Bootstrap::set('TTS_INJECT_NONVERBAL_VOCALIZATION', true); // Spice the TTS with non-verbal vocalization when expressing strong emotion.
        Bootstrap::set('use_emotions_expression', true);
    }

    // After the request event is decoded: actions default to off (the CLI entry turns them on), a new run id, an
    // empty script line queue and audio filters, and a new TurnState.
    public static function begin(): TurnState
    {
        Bootstrap::coalescePath('FUNCTIONS_ARE_ENABLED', [], false);
        Bootstrap::set('runid', uniqid("run_", false));
        Bootstrap::set('SCRIPTLINE_EXPRESSION', "");
        Bootstrap::set('SCRIPTLINE_LISTENER', "");
        Bootstrap::set('SCRIPTLINE_ANIMATION', "");
        Bootstrap::set('TTS_FFMPEG_FILTERS', []);

        return TurnState::begin();
    }
}

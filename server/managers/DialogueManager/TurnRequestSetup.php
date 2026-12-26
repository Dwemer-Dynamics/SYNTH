<?php

namespace Synth\Managers\DialogueManager;

use Synth\Bootstrap;

// The legacy dialogue request's setup, formerly at the top of main_synth_pipeline.php: the SYNTH runtime defaults the
// configuration may still override, then the per-turn values and the TurnState the model call reads.
// No strict_types: the values are the same loosely typed runtime values as before.
final class TurnRequestSetup
{
    /** Fallout 4 / SYNTH game ticks per in-game day (matching auto_greeting.php). */
    public const GAMETS_PER_DAY = 10000000;

    /** Maximum words for a return greeting line. */
    public const RETURN_GREETING_MAX_WORDS = 30;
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
        if (function_exists('synth_protocol_reset_context_cache')) {
            synth_protocol_reset_context_cache();
        }
        \Synth\Managers\MemoryManager\MemoryRecall::clearPrefetch();
        Bootstrap::coalescePath('FUNCTIONS_ARE_ENABLED', [], false);
        Bootstrap::set('runid', uniqid("run_", false));
        Bootstrap::set('SCRIPTLINE_EXPRESSION', "");
        Bootstrap::set('SCRIPTLINE_LISTENER', "");
        Bootstrap::set('SCRIPTLINE_ANIMATION', "");
        Bootstrap::set('TTS_FFMPEG_FILTERS', []);
        Bootstrap::forget('SYNTH_RETURN_GREETING_TURN');
        Bootstrap::forget('SYNTH_RETURN_GREETING_FULL_PROMPT');
        Bootstrap::forget('SYNTH_RECHAT_VOLATILE_NOTES');
        Bootstrap::forget('SYNTH_PIPELINE_CLAIMED_OWNER');

        $wireEvent = Bootstrap::requestEvent()['json'] ?? null;
        if (is_array($wireEvent) && ($wireEvent['type'] ?? null) === 'trigger'
            && ($wireEvent['payload']['kind'] ?? null) === 'auto_greeting') {
            self::prepareReturnGreeting($wireEvent);
        }

        return TurnState::begin();
    }

    /**
     * Builds the full-prompt turn instruction for a Return Greeting: states how many game days passed since the
     * last direct exchange (or a long while when unknown) and says they met again at $place without assuming who
     * travelled to whom.
     *
     * @return array{instruction: string, situation: string, days_apart: int, place: ?string, full_prompt: bool}
     */
    public static function returnGreetingTurn(int $gamets, int $anchorGamets, ?string $place = null, ?string $playerName = null): array
    {
        $player = trim($playerName ?? strval(Bootstrap::config('PLAYER_NAME') ?? ''));
        if ($player === '') {
            $player = 'Player';
        }
        $days = $anchorGamets > 0 ? intdiv(max(0, $gamets - $anchorGamets), self::GAMETS_PER_DAY) : 0;
        if ($anchorGamets <= 0) {
            $apart = "You have not talked with {$player} in a long while.";
        } elseif ($days === 1) {
            $apart = "The last time you talked with {$player} was about 1 day ago.";
        } else {
            $apart = "The last time you talked with {$player} was about {$days} days ago.";
        }
        $cleanPlace = $place !== null && trim($place) !== '' ? trim($place) : null;
        $where = $cleanPlace === null ? '' : " at {$cleanPlace}";

        return [
            'instruction' => "You and {$player} have just met again{$where}. {$apart} On your own initiative, greet "
                . "{$player} in one brief sentence, at most " . self::RETURN_GREETING_MAX_WORDS . ' words, the way you would after that '
                . 'time apart: from what you remember of them, how things stood between you, and where you are now. '
                . 'Write only the words you say aloud: no actions, gestures or stage directions, and no asterisks. '
                . 'Do not address anyone else, do not repeat what you already said, and do not invent facts.',
            'situation' => '',
            'days_apart' => $days,
            'place' => $cleanPlace,
            'full_prompt' => true,
        ];
    }

    /**
     * Prepares and caches the full-prompt return greeting context for an `auto_greeting` trigger event.
     *
     * @param array<string, mixed> $wireEvent
     * @return array{instruction: string, situation: string, days_apart: int, place: ?string, full_prompt: bool}|null
     */
    public static function prepareReturnGreeting(array $wireEvent, ?int $anchorGamets = null, ?string $place = null): ?array
    {
        if (($wireEvent['type'] ?? null) !== 'trigger' || ($wireEvent['payload']['kind'] ?? null) !== 'auto_greeting') {
            return null;
        }
        $payload = is_array($wireEvent['payload'] ?? null) ? $wireEvent['payload'] : [];
        $gamets = is_int($payload['game_time_ticks'] ?? null) ? $payload['game_time_ticks'] : 0;
        $anchor = $anchorGamets ?? (is_int($payload['last_interaction_gamets'] ?? null) ? $payload['last_interaction_gamets'] : 0);
        $meetingPlace = $place ?? (is_string($payload['meeting_place'] ?? null) ? $payload['meeting_place'] : null);
        $turn = self::returnGreetingTurn($gamets, $anchor, $meetingPlace);
        Bootstrap::set('SYNTH_RETURN_GREETING_TURN', $turn);
        Bootstrap::set('SYNTH_RETURN_GREETING_FULL_PROMPT', true);

        return $turn;
    }
}

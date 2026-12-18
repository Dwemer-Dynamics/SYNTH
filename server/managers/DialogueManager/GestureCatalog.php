<?php

/**
 * Gesture idles on the first spoken line of a direct NPC reply (speech.gesture.v1, flat only).
 *
 * The cue comes from the mood the line already carries, so a gesture costs no model call. Off unless the global
 * DIALOGUE_GESTURES is on; the init grants the capability only then, and VR never lists it.
 *
 * Every idle below is a Fallout4.esm IDLE record read from the game master: no parent idle, no conditions, the human
 * behaviour graph (RaiderRootBehavior), played standing. The one exception is laugh (ActionCustomLaughingStandingA),
 * which has no conditions of its own but sits under the standing laugh branch. In-game playback is unproven.
 */
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

final class GestureCatalog
{
    public const CAPABILITY = 'speech.gesture.v1';
    public const SETTING = 'DIALOGUE_GESTURES';
    public const PLUGIN = 'Fallout4.esm';
    // Request-local: the first NPC line of this response was already considered.
    private const DECIDED = 'SYNTH_GESTURE_FIRST_LINE_DECIDED';

    // Cue => Fallout4.esm IDLE local FormID (editor ID in the comment).
    private const CUES = [
        'positive_response' => '0x038C7B', // HeadShakeYes
        'negative_response' => '0x038C7A', // HeadShakeNo
        'shrug' => '0x038C7C',             // Shrug
        'laugh' => '0x118013',             // ActionCustomLaughingStandingA
        'hand_on_chin' => '0x1E81AC',      // IdleThinking
        'point_far' => '0x1793E3',         // PointForward
        'salute' => '0x1793E7',            // Salute
        'applause' => '0x141F3C',          // IdleClapping
    ];

    // Mood => cue. Moods without a fitting confirmed idle (neutral, scared, shy, surprised, drunk ...) get none.
    private const MOODS = [
        'happy' => 'positive_response', 'kindly' => 'positive_response', 'lovely' => 'positive_response',
        'friendly' => 'positive_response',
        'angry' => 'negative_response', 'irritated' => 'negative_response', 'sad' => 'negative_response',
        'defeated' => 'negative_response',
        'sarcastic' => 'shrug', 'smug' => 'shrug', 'sassy' => 'shrug',
        'amused' => 'laugh', 'playful' => 'laugh', 'teasing' => 'laugh',
        'curious' => 'hand_on_chin', 'thinking' => 'hand_on_chin', 'thoughtful' => 'hand_on_chin',
        'assertive' => 'point_far',
        'respectful' => 'salute',
        'impressed' => 'applause',
    ];

    /** The flat v2 lane that listed the capability; VR and v1 never may. */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && ($event['runtime_variant'] ?? '') === 'flat'
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    public static function enabled(): bool
    {
        return filter_var(\Synth\Bootstrap::config(self::SETTING) ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** The init grant: a supported init while DIALOGUE_GESTURES is on. */
    public static function isOffered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::supported($event) && self::enabled();
    }

    /** The wire gesture for a mood, or null when the mood has no confirmed idle. */
    public static function forMood(string $mood): ?array
    {
        $cue = self::MOODS[strtolower(trim($mood))] ?? null;
        return $cue === null ? null : ['cue' => $cue, 'plugin' => self::PLUGIN, 'form_id' => self::CUES[$cue]];
    }

    /**
     * The gesture for one buffered legacy `say` line, or null. Only the first NPC line of a direct reply to the
     * player's text or voice qualifies, and only when the reply carries no action; that first line decides even
     * when its mood has no cue. Rechat, narrator, director, bored and companion lines never get one.
     */
    public static function forLine(array $event, array $line, bool $replyHasAction): ?array
    {
        if (($line['speech_role'] ?? '') !== 'npc' || \Synth\Bootstrap::config(self::DECIDED)) return null;
        \Synth\Bootstrap::set(self::DECIDED, true);
        if ($replyHasAction || !self::supported($event) || !self::enabled()
            || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            || ($event['payload']['control']['mode'] ?? '') === 'DIRECTOR'
            || (\Synth\Bootstrap::gameRequest()[0] ?? '') === 'rechat'
            || \Synth\Managers\ContextManager\Spectator::npcTurn()) return null;
        $mood = strval($line['metadata']['mood'] ?? '');
        // A model reply usually names its mood after its message, so a line cut from the stream carries the
        // 'default' placeholder; the reply's own mood wins once it has arrived.
        $reply = \Synth\Bootstrap::config('LAST_LLM_RESPONSE');
        if (in_array(strtolower(trim($mood)), ['', 'default'], true) && is_array($reply)) $mood = strval($reply['mood'] ?? '');
        return self::forMood($mood);
    }

    /**
     * True when the model's reply names a real action (not Talk or None). A streamed line can leave before the
     * model has named its action, so a partial reply without one counts as having an action.
     */
    public static function replyHasAction(bool $streamed = false): bool
    {
        $reply = \Synth\Bootstrap::config('LAST_LLM_RESPONSE');
        if ($streamed && is_array($reply) && !array_key_exists('action', $reply)) return true;
        $action = strtolower(trim(strval(is_array($reply) ? ($reply['action'] ?? '') : '')));
        return !in_array($action, ['', 'talk', 'none'], true);
    }
}

<?php

/**
 * One gesture idle per direct NPC reply, on its first line whose mood is known (speech.gesture.v1, flat only).
 *
 * The cue comes from the mood the line already carries, so a gesture costs no model call. Off unless the global
 * DIALOGUE_GESTURES is on; the init grants the capability only then, and VR never lists it. The Animations page can
 * switch a single gesture off (GestureVariantChoice); every gesture is on as shipped.
 *
 * Every idle below is a Fallout4.esm IDLE record read from the game master: no parent idle, no conditions, the human
 * behaviour graph (RaiderRootBehavior), played standing. The one exception is laugh (ActionCustomLaughingStandingA),
 * which has no conditions of its own but sits under the standing laugh branch. In-game playback is unproven.
 */
declare(strict_types=1);

namespace Synth\Managers\DialogueManager;

use Synth\Core\DbManager\Editor\EditError;
use Synth\Core\Entities\System\GestureVariantChoice;

final class GestureCatalog
{
    public const CAPABILITY = 'speech.gesture.v1';
    public const SETTING = 'DIALOGUE_GESTURES';
    public const PLUGIN = 'Fallout4.esm';
    // Request-local: this response already decided its gesture (sent one, or ruled it out).
    private const DECIDED = 'SYNTH_GESTURE_FIRST_LINE_DECIDED';

    // Cue => Fallout4.esm IDLE local FormID (editor ID in the comment).
    private const CUES = [
        'positive_response' => '0x038C7B', // HeadShakeYes
        'negative_response' => '0x038C7A', // HeadShakeNo
        'shrug' => '0x038C7C',             // Shrug
        'laugh' => '0x118013',             // ActionCustomLaughingStandingA
        'hand_on_chin' => '0x1E81AC',      // IdleThinking
        'point_far' => '0x1793E3',         // PointForward
        'point_left' => '0x1793E4',        // PointLeft
        'point_right' => '0x1793E5',       // PointRight
        'point_back' => '0x1793E6',        // PointBack
        'greet' => '0x1BA665',             // IdleDeaconGreet
        'salute' => '0x1793E7',            // Salute
        'toast' => '0x10BA3A',            // IdleCheeringStanding
        'applause' => '0x141F3C',          // IdleClapping
    ];

    // Cue => the IDLE record's editor ID, shown on the web Animations page.
    private const EDITOR_IDS = [
        'positive_response' => 'HeadShakeYes', 'negative_response' => 'HeadShakeNo', 'shrug' => 'Shrug',
        'laugh' => 'ActionCustomLaughingStandingA', 'hand_on_chin' => 'IdleThinking', 'point_far' => 'PointForward',
        'point_left' => 'PointLeft', 'point_right' => 'PointRight', 'point_back' => 'PointBack', 'greet' => 'IdleDeaconGreet',
        'salute' => 'Salute', 'toast' => 'IdleCheeringStanding', 'applause' => 'IdleClapping',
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
        // Additional reply moods share the reviewed standing idles.
        'sardonic' => 'shrug', 'mocking' => 'shrug', 'smirking' => 'shrug',
        'firm' => 'point_far', 'grateful' => 'positive_response', 'gratitude' => 'positive_response',
        'amusement' => 'laugh', 'disappointed' => 'negative_response', 'offended' => 'negative_response',
    ];

    /**
     * Every reviewed cue for the web Animations page: its idle record, the moods that pick it and its switch. chosen says
     * the switch is the owner's own, away from stock.
     * @return list<array{cue:string,plugin:string,form_id:string,editor_id:string,moods:list<string>,enabled:bool,chosen:bool}>
     */
    public static function rows(): array
    {
        $choices = GestureVariantChoice::all(\Synth\Bootstrap::db());
        $rows = [];
        foreach (self::CUES as $cue => $formId) {
            $rows[] = ['cue' => $cue, 'plugin' => self::PLUGIN, 'form_id' => $formId, 'editor_id' => self::EDITOR_IDS[$cue],
                'moods' => array_keys(self::MOODS, $cue, true), 'enabled' => $choices[$cue] ?? true, 'chosen' => isset($choices[$cue])];
        }
        return $rows;
    }

    /**
     * Switches one gesture on or off for every NPC.
     * @return array{key:string,enabled:bool,chosen:bool}
     */
    public static function setEnabled(string $cue, bool $enabled): array
    {
        if (!isset(self::CUES[$cue])) throw EditError::notFound('No gesture has this name.');
        return ['key' => $cue, 'enabled' => $enabled,
            'chosen' => GestureVariantChoice::choose(\Synth\Bootstrap::db(), $cue, $enabled, true)];
    }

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

    /**
     * The wire gesture for a mood, or null when the mood has no confirmed idle or its gesture is switched off.
     * @param array<string, bool> $choices the owner's switches (GestureVariantChoice::all)
     */
    public static function forMood(string $mood, array $choices = []): ?array
    {
        return self::wire(self::MOODS[strtolower(trim($mood))] ?? null, $choices);
    }

    /** The wire gesture for a cue; null for no cue, or one that is switched off. */
    private static function wire(?string $cue, array $choices): ?array
    {
        return $cue === null || !($choices[$cue] ?? true) ? null
            : ['cue' => $cue, 'plugin' => self::PLUGIN, 'form_id' => self::CUES[$cue]];
    }

    /**
     * The gesture for one legacy `say` line, or null. One gesture per direct reply to the player's text or voice, never
     * one with an action. Rechat, narrator, director, bored and companion lines never get one.
     *
     * A buffered reply is whole, so its first NPC line decides. A streamed line can leave before the model names its mood
     * and action (the structured-output schema and JSON_DIALOGUE_FORMAT_REORDER both put them after the message), so the
     * decision waits for the first NPC line sent once both are known. The last sentence stays buffered until the stream
     * ends, so every reply has such a line; with the mood named first it is the first line.
     */
    public static function forLine(array $event, array $line, bool $streamed, bool $batchHasCommand): ?array
    {
        if (($line['speech_role'] ?? '') !== 'npc' || \Synth\Bootstrap::config(self::DECIDED)) return null;
        if (!self::supported($event) || !self::enabled()
            || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            || ($event['payload']['control']['mode'] ?? '') === 'DIRECTOR'
            || (\Synth\Bootstrap::gameRequest()[0] ?? '') === 'rechat'
            || \Synth\Managers\ContextManager\Spectator::npcTurn()) {
            \Synth\Bootstrap::set(self::DECIDED, true);
            return null;
        }
        $reply = \Synth\Bootstrap::config('LAST_LLM_RESPONSE');
        $reply = is_array($reply) ? $reply : [];
        // A line cut before the mood arrived carries the 'default' placeholder; the reply's own mood wins once named.
        $mood = trim(strval($line['metadata']['mood'] ?? ''));
        if (in_array(strtolower($mood), ['', 'default'], true)) $mood = trim(strval($reply['mood'] ?? ''));
        if ($streamed && ($mood === '' || !array_key_exists('action', $reply))) return null;
        \Synth\Bootstrap::set(self::DECIDED, true);
        $action = strtolower(trim(strval($reply['action'] ?? '')));
        if ($batchHasCommand || !in_array($action, ['', 'talk', 'none'], true)) return null;
        // An unreadable switch means no gesture: one that is off must never play, and the line itself still goes out.
        try {
            $choices = GestureVariantChoice::all(\Synth\Bootstrap::db());
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'gestures', 'switches unreadable: ' . get_class($error));
            return null;
        }
        // Require a reciprocal toast on this actual line. A refusal or a switched-off cue keeps the line's ordinary mood.
        $spoken = $line['subtitle'] ?? $line['text'] ?? '';
        if (TurnState::current()->toastRequested && is_string($spoken)
            && in_array(\Synth\Bootstrap::gameRequest()[0] ?? '', ['inputtext', 'inputtext_s'], true)
            && preg_match('/^(?:cheers|a toast)[.!]*$/iD', trim($spoken)) === 1
            && ($toast = self::wire('toast', $choices)) !== null) {
            return $toast;
        }
        // Only a complete, unambiguous speaker-relative direction or greeting overrides the mood.
        // A question, refusal or longer line keeps the usual mood selection.
        if (is_string($spoken)) {
            $phrase = strtolower(rtrim(trim($spoken), '.!'));
            $cue = match ($phrase) {
                'to my left', 'on my left' => 'point_left',
                'to my right', 'on my right' => 'point_right',
                'behind me', 'right behind me' => 'point_back',
                'hello', 'hello there', 'hi', 'hey there' => 'greet',
                default => null,
            };
            if (($gesture = self::wire($cue, $choices)) !== null) return $gesture;
        }
        return self::forMood($mood, $choices);
    }
}

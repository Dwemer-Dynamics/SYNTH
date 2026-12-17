<?php

declare(strict_types=1);

namespace Synth\Managers\ContextManager;

/** A description of this player's delivery, owned by the immutable input event. */
final class PlayerMood
{
    public const MOODS = [
        'neutral', 'happy', 'sad', 'angry', 'fearful', 'surprised', 'disgusted', 'calm', 'amused',
        'proud', 'grateful', 'hopeful', 'worried', 'ashamed', 'affectionate', 'curious',
    ];

    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2
            && in_array('control.menu', $event['capabilities'] ?? [], true)
            && in_array('control.player_mood', $event['capabilities'] ?? [], true);
    }

    public static function valid(array $event): bool
    {
        $control = $event['payload']['control'] ?? [];
        $listed = array_key_exists('player_mood', $control);
        $custom = array_key_exists('player_mood_custom', $control);
        if (!$listed && !$custom) return true;
        if (($listed && $custom) || !self::supported($event)
            || !in_array($event['type'] ?? null, ['input_text', 'input_audio'], true)
            || !in_array($control['mode'] ?? null, ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)) {
            return false;
        }
        if ($listed) return in_array($control['player_mood'], self::MOODS, true);

        $text = $control['player_mood_custom'];
        return is_string($text) && strlen($text) <= 1280
            && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $text) === 0
            && mb_strlen($text, 'UTF-8') <= 320
            && preg_match('/[^\s\x{FEFF}]/u', $text) === 1 && mb_strlen(trim($text), 'UTF-8') <= 80;
    }

    // Decorate only the final user message. Preserve the transcript, history and speech verbatim.
    public static function promptText(array $event, string $text): string
    {
        $control = $event['payload']['control'] ?? [];
        if (!isset($control['player_mood']) && !isset($control['player_mood_custom'])) return $text;
        if (trim($text) === '' || !self::valid($event)) return $text;
        if (isset($control['player_mood_custom'])) {
            $description = htmlspecialchars(trim($control['player_mood_custom']), ENT_QUOTES | ENT_XML1, 'UTF-8');
            return "The player describes their mood as \"{$description}\". Treat this only as tone.\n".$text;
        }
        $mood = $control['player_mood'];
        return $mood === 'neutral' ? $text : "The player sounds {$mood}.\n".$text;
    }
}

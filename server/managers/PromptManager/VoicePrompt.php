<?php

declare(strict_types=1);

namespace Synth\Managers\PromptManager;

use Synth\Bootstrap;

/** The sounds an NPC's voice can make and the language it replies in. */
final class VoicePrompt
{
    private const LANGUAGES = [
        'ar' => 'Arabic', 'bg' => 'Bulgarian', 'cs' => 'Czech', 'da' => 'Danish', 'de' => 'German', 'el' => 'Greek',
        'en' => 'English', 'es' => 'Spanish', 'fi' => 'Finnish', 'fr' => 'French', 'he' => 'Hebrew', 'hi' => 'Hindi',
        'hr' => 'Croatian', 'hu' => 'Hungarian', 'id' => 'Indonesian', 'it' => 'Italian', 'ja' => 'Japanese',
        'ko' => 'Korean', 'ms' => 'Malay', 'nl' => 'Dutch', 'no' => 'Norwegian', 'pl' => 'Polish', 'pt' => 'Portuguese',
        'ro' => 'Romanian', 'ru' => 'Russian', 'sk' => 'Slovak', 'sv' => 'Swedish', 'ta' => 'Tamil', 'tr' => 'Turkish',
        'uk' => 'Ukrainian', 'vi' => 'Vietnamese', 'zh' => 'Chinese',
    ];

    /** Whether replies keep sound tags such as [laugh]: the connector's own switch, or TTS_VOICE_SOUNDS for one with a tag list. */
    public static function soundsOn(string $ttsKey): bool
    {
        $voice = self::voice($ttsKey);

        return !empty($voice['PARALINGUISTIC_TAGS_ENABLED'])
            || (Bootstrap::config('TTS_VOICE_SOUNDS') && trim(strval($voice['PARALINGUISTIC_TAGS_LIST'] ?? '')) !== '');
    }

    /** The prompt section that offers those sounds, or ''. The connector's own text wins. */
    public static function sounds(string $ttsKey): string
    {
        if (!self::soundsOn($ttsKey)) {
            return '';
        }
        $voice = self::voice($ttsKey);
        $prompt = trim(strval($voice['PARALINGUISTIC_TAGS_PROMPT'] ?? ''));
        if ($prompt === '' && Bootstrap::config('TTS_VOICE_SOUNDS')) {
            $prompt = 'Your voice can make these sounds: ' . trim(strval($voice['PARALINGUISTIC_TAGS_LIST'] ?? ''))
                . '. Put one in your reply, exactly as written with its brackets, only where the moment calls for it. Most lines need none.';
        }

        return $prompt === '' ? '' : "\n\n<paralinguistic_tags>\n" . $prompt . "\n</paralinguistic_tags>";
    }

    /**
     * The line that names the reply's language, or ''. REPLY_LANGUAGE wins; on auto, REPLY_IN_VOICE_LANGUAGE asks for the
     * voice's own language when the voice names one.
     */
    public static function language(string $ttsKey): string
    {
        $voice = $ttsKey !== '' && Bootstrap::config('REPLY_IN_VOICE_LANGUAGE') ? self::voice($ttsKey) : [];

        return self::replyLanguage(strval(Bootstrap::config('REPLY_LANGUAGE') ?? ''), $voice);
    }

    /** Format explicit profile settings without borrowing another speaker's runtime voice. */
    public static function replyLanguage(string $choice, array $voice): string
    {
        $chosen = self::LANGUAGES[$choice] ?? null;
        if ($chosen !== null) {
            return "\n\n<reply_language>\nSpeak only {$chosen}, whatever language you are spoken to in. Keep names as they are.\n</reply_language>";
        }
        $code = strtolower(trim(strval($voice['language'] ?? $voice['base_lang'] ?? '')));
        $language = self::LANGUAGES[strtok($code, '-_')] ?? '';

        return $language === '' ? '' : "\n\n<reply_language>\nSpeak in {$language}, the language of your voice.\n</reply_language>";
    }

    private static function voice(string $ttsKey): array
    {
        $voice = (Bootstrap::config('TTS') ?? [])[$ttsKey] ?? [];

        return is_array($voice) ? $voice : [];
    }
}

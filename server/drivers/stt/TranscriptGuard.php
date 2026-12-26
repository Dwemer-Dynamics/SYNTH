<?php

/**
 * Two optional checks on a finished transcript. Both only drop it, which the callers report as speech that was not
 * recognized; neither changes words.
 *
 * - SPEECH_FILLER_FILTER: some speech services answer a short, near-silent recording with a stock phrase. The phrase is
 *   dropped when the recording holds less than FILLER_MAX_VOICED_SECONDS of voiced audio.
 * - SPEECH_ECHO_GUARD: with speakers, the microphone can hear an NPC. A transcript that repeats an NPC line of this
 *   session from the last ECHO_WINDOW_SECONDS is dropped.
 */
declare(strict_types=1);

namespace Synth\Drivers\Stt;

use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\DialogueUtteranceDao;

final class TranscriptGuard
{
    public const ECHO_WINDOW_SECONDS = 30;
    public const ECHO_MAX_LINES = 12;
    // Shorter transcripts never count as an echo, so "Yes." is always kept.
    public const ECHO_MIN_WORDS = 3;
    // A transcript found inside a longer line needs this many words, so a common phrase is not taken for an echo.
    public const ECHO_MIN_CONTAINED_WORDS = 5;
    // similar_text() percentage at which a whole transcript matches a line.
    public const ECHO_SIMILARITY = 80.0;
    public const FILLER_MAX_VOICED_SECONDS = 1.0;

    // A frame is voiced when its RMS is at least this (about -40 dBFS of 16-bit full scale).
    private const VOICED_FRAME_RMS = 328.0;
    private const FRAMES_PER_SECOND = 50;

    // Whole transcripts a player would not say on their own. Real short replies such as "Thank you" are not here.
    private const FILLERS = [
        'thanks for watching', 'thank you for watching', 'thanks for watching and see you next time',
        'please subscribe', 'subscribe', 'like and subscribe', 'you', 'uh', 'um', 'hmm', 'mm', 'the end',
        'subtitles by the amara org community', 'transcribed by', 'music', 'applause', 'silence', 'laughter',
    ];

    /** Whether the enabled checks drop this transcript. $wavPath is null for a recording that is not WAV. */
    public static function drops(string $text, ?string $wavPath, string $sessionId): bool
    {
        if (self::settingEnabled('SPEECH_FILLER_FILTER')) {
            $voiced = $wavPath === null ? null : self::voicedSeconds((string) file_get_contents($wavPath));
            if (self::isFiller($text, $voiced)) {
                return true;
            }
        }
        if (!self::settingEnabled('SPEECH_ECHO_GUARD') || $sessionId === '') {
            return false;
        }
        $lines = DialogueUtteranceDao::current()->recentTexts($sessionId, self::ECHO_WINDOW_SECONDS, self::ECHO_MAX_LINES) ?? [];

        return self::echoesLine($text, array_map(strval(...), array_column($lines, 'text')));
    }

    /** Reads a boolean guard setting, falling back to its conf_schema.json default when unset so saved false still wins. */
    private static function settingEnabled(string $key): bool
    {
        if (Bootstrap::has($key)) {
            $configured = Bootstrap::config($key);
            if ($configured !== null) {
                return filter_var($configured, FILTER_VALIDATE_BOOLEAN);
            }
        }
        if (!function_exists('synthGetSchemaDefinition')) {
            $settingsFile = dirname(__DIR__, 2) . '/lib/settings.php';
            if (is_file($settingsFile)) {
                require_once $settingsFile;
            }
        }
        $definition = function_exists('synthGetSchemaDefinition') ? synthGetSchemaDefinition($key) : [];
        return filter_var($definition['default'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Seconds of voiced audio in a mono 16-bit PCM WAV, in 20 ms frames; null for any other layout. */
    public static function voicedSeconds(string $wav): ?float
    {
        $format = strpos($wav, 'fmt ');
        $data = strpos($wav, 'data');
        if (!str_starts_with($wav, 'RIFF') || $format === false || $data === false || strlen($wav) < $format + 24) {
            return null;
        }
        $header = unpack('vcodec/vchannels/Vrate/Vbytes/valign/vbits', $wav, $format + 8);
        if ($header === false || $header['codec'] !== 1 || $header['channels'] !== 1 || $header['bits'] !== 16) {
            return null;
        }
        $samples = intdiv($header['rate'], self::FRAMES_PER_SECOND);
        if ($samples < 1) {
            return null;
        }
        $voiced = 0;
        for ($start = $data + 8; $start + $samples * 2 <= strlen($wav); $start += $samples * 2) {
            $sum = 0.0;
            foreach (unpack('s' . $samples, $wav, $start) ?: [] as $sample) {
                $sum += $sample * $sample;
            }
            $voiced += sqrt($sum / $samples) >= self::VOICED_FRAME_RMS ? 1 : 0;
        }

        return $voiced / self::FRAMES_PER_SECOND;
    }

    /** Whether the transcript has no words, or is only a stock phrase from a recording known to hold little voice. */
    public static function isFiller(string $text, ?float $voicedSeconds): bool
    {
        $normalized = self::normalize($text);

        return $normalized === ''
            || ($voicedSeconds !== null && $voicedSeconds < self::FILLER_MAX_VOICED_SECONDS && in_array($normalized, self::FILLERS, true));
    }

    /**
     * Whether the transcript repeats one of the lines: whole words inside a line, or a similar text of similar length.
     *
     * @param list<string> $lines
     */
    public static function echoesLine(string $text, array $lines): bool
    {
        $transcript = self::normalize($text);
        $words = $transcript === '' ? 0 : count(explode(' ', $transcript));
        if ($words < self::ECHO_MIN_WORDS) {
            return false;
        }
        foreach (array_filter(array_map(self::normalize(...), $lines)) as $line) {
            if ($words >= self::ECHO_MIN_CONTAINED_WORDS && str_contains(' ' . $line . ' ', ' ' . $transcript . ' ')) {
                return true;
            }
            $ratio = strlen($transcript) / strlen($line);
            similar_text($transcript, $line, $percent);
            if ($ratio >= 0.6 && $ratio <= 1.6 && $percent >= self::ECHO_SIMILARITY) {
                return true;
            }
        }

        return false;
    }

    // Lower case, without punctuation or repeated spaces.
    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\s\']+/u', ' ', mb_strtolower($text, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', str_replace("'", '', $text)));
    }
}

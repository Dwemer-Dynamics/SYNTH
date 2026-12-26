<?php

/**
 * Resolves automatic NPC voice fallback selection for a TTS connector.
 *
 * A proposed race or game-voice candidate is selected only when the connector
 * actually speaks it (for local audio.cpp connectors, a valid 16-bit PCM WAV
 * sample is present locally). Otherwise an explicit per-gender default on the
 * connector (default_male_voice_id or default_female_voice_id) is requested,
 * or '' so the provider uses its own built-in default. Seeded fallback_male
 * and fallback_female values are never read.
 */
declare(strict_types=1);

namespace Synth\Drivers\Tts;

final class NpcVoiceFallback
{
    /**
     * Returns "male" or "female" when $gender is one of those, or null when missing or unknown.
     *
     * @return 'male'|'female'|null
     */
    public static function knownGender(mixed $gender): ?string
    {
        $genderText = is_string($gender) ? strtolower(trim($gender)) : '';

        return match (true) {
            $genderText === 'f' || ($genderText !== '' && str_contains($genderText, 'female')) => 'female',
            $genderText === 'm' || ($genderText !== '' && str_contains($genderText, 'male')) => 'male',
            default => null,
        };
    }

    /**
     * Returns the candidate when the connector really speaks it, or null so the caller keeps its own default.
     *
     * @param callable(string): bool $speaksGameVoice
     */
    public static function select(callable $speaksGameVoice, ?string $candidate): ?string
    {
        if ($candidate === null) {
            return null;
        }
        $candidate = trim($candidate);

        return $candidate !== '' && $speaksGameVoice($candidate) ? $candidate : null;
    }

    /**
     * Returns the voice to request, and the race voice actually used (or null).
     *
     * An explicit voice_id, including '', is kept when no race candidate is
     * proposed. A proposed race voice is used only when the connector speaks
     * it. Otherwise a default_gender of "male" or "female" selects that
     * connector's explicit default ID (default_male_voice_id / default_female_voice_id),
     * or '' when it has none. fallback_male and fallback_female are never read.
     *
     * @param callable(string): bool $speaksGameVoice
     * @param callable(?string): string $genderDefaultVoiceId
     * @param array{voice_id?: mixed, fallback_voice_id?: mixed, default_gender?: mixed} $proposal
     * @return array{0: string, 1: string|null}
     */
    public static function requestedVoice(
        callable $speaksGameVoice,
        callable $genderDefaultVoiceId,
        array $proposal
    ): array {
        $explicit = is_string($proposal['voice_id'] ?? null) ? trim($proposal['voice_id']) : '';
        if ($explicit !== '') {
            return [$explicit, null];
        }
        $fallbackId = $proposal['fallback_voice_id'] ?? null;
        if (is_string($fallbackId) && trim($fallbackId) !== '') {
            $selected = self::select($speaksGameVoice, $fallbackId);
            if ($selected !== null) {
                return [$selected, $selected];
            }

            return [self::configuredDefault($genderDefaultVoiceId, $proposal), null];
        }

        if (array_key_exists('default_gender', $proposal)) {
            return [self::configuredDefault($genderDefaultVoiceId, $proposal), null];
        }

        return [$explicit, null];
    }

    /**
     * Returns the connector's explicit default for the proposal's gender, or '' when there is none.
     *
     * @param callable(?string): string $genderDefaultVoiceId
     * @param array{default_gender?: mixed} $proposal
     */
    private static function configuredDefault(callable $genderDefaultVoiceId, array $proposal): string
    {
        $gender = $proposal['default_gender'] ?? null;

        return $genderDefaultVoiceId(is_string($gender) ? $gender : null);
    }
}

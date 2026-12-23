<?php

declare(strict_types=1);

namespace Synth\Managers\Conversation;

use Synth\Managers\ConfigManager\ConfigManager;

/**
 * Settings > Conversations spoken line timing for the client (dialogue.speech_timing.v1), sent with the init
 * acknowledgement as speech_timing. The client owns playback, so the server only hands over the values.
 */
final class SpeechTiming
{
    public const CAPABILITY = 'dialogue.speech_timing.v1';

    // Wire key => [setting, lowest, highest, value when the setting cannot be read].
    private const NUMBERS = [
        'variation_percent' => ['CONVERSATIONS_TIMING_VARIATION', 0, 50, 0],
        'overlap_chance' => ['CONVERSATIONS_OVERLAP_CHANCE', 0, 100, 100],
        'overlap_ms' => ['CONVERSATIONS_OVERLAP_MS', 0, 400, 400],
        'voices' => ['CONVERSATIONS_VOICES', 1, 2, 2],
    ];

    /** The grant for an init that asked for it, or null. Values are read once per init. */
    public static function grant(array $event): ?array
    {
        if (($event['type'] ?? '') !== 'init' || ($event['protocol_version'] ?? 1) !== 2
            || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            || !in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)) return null;
        try {
            $values = ConfigManager::shared()->effectiveMany(['CONVERSATIONS_LINE_GAP', 'CONVERSATIONS_CANCEL_COMBAT',
                ...array_column(self::NUMBERS, 0)]);
        } catch (\Throwable) {
            $values = [];
        }
        $gap = $values['CONVERSATIONS_LINE_GAP'] ?? null;
        $grant = ['gap_ms' => (is_int($gap) || is_float($gap)) && $gap >= 0 && $gap <= 3 ? (int) round($gap * 1000) : 0];
        foreach (self::NUMBERS as $key => [$setting, $lowest, $highest, $fallback]) {
            $value = $values[$setting] ?? null;
            $grant[$key] = is_int($value) && $value >= $lowest && $value <= $highest ? $value : $fallback;
        }
        // "game" sends nothing, so SYNTH.ini, the MCM and SYNTH_custom.ini keep deciding.
        $combat = $values['CONVERSATIONS_CANCEL_COMBAT'] ?? 'game';
        if ($combat === 'on' || $combat === 'off') $grant['cancel_on_combat'] = $combat === 'on';
        return $grant;
    }
}

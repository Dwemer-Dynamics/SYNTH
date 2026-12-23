<?php

declare(strict_types=1);

namespace Synth\Managers\Conversation;

use Synth\Managers\ConfigManager\ConfigManager;

/**
 * Settings > Conversations open mic rows for the client (audio.open_mic_settings.v1), sent with the init
 * acknowledgement as open_mic. The client owns the microphone; a field left out keeps the game's own setting.
 */
final class OpenMicSettings
{
    public const CAPABILITY = 'audio.open_mic_settings.v1';

    // The shortest pause that can end a line without cutting ordinary speech, as in CHIM 4.
    private const SHORTEST_END_DELAY = 300;

    /** The grant for an init that asked for it, or null. Values are read once per init. */
    public static function grant(array $event): ?array
    {
        if (($event['type'] ?? '') !== 'init' || ($event['protocol_version'] ?? 1) !== 2
            || !in_array($event['runtime_variant'] ?? '', ['flat', 'vr'], true)
            || !in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)) return null;
        try {
            $values = ConfigManager::shared()->effectiveMany(['SPEECH_OPEN_MIC', 'SPEECH_OPEN_MIC_NPC_POLICY',
                'SPEECH_OPEN_MIC_COMBAT_PAUSE', 'SPEECH_OPEN_MIC_END_DELAY', 'SPEECH_OPEN_MIC_MIN_SPEECH',
                'SPEECH_OPEN_MIC_SENSITIVITY', 'SPEECH_OPEN_MIC_PER_MINUTE']);
        } catch (\Throwable) {
            $values = [];
        }
        // Zero for a value that is missing or out of range, which every number here treats as "not set".
        $number = static fn(string $key, int $most): int =>
            is_int($values[$key] ?? null) && $values[$key] > 0 && $values[$key] <= $most ? $values[$key] : 0;
        $grant = [
            'ignore_while_npc_speaks' => ($values['SPEECH_OPEN_MIC_NPC_POLICY'] ?? '') === 'ignore',
            'pause_in_combat' => ($values['SPEECH_OPEN_MIC_COMBAT_PAUSE'] ?? false) === true,
            'min_speech_ms' => $number('SPEECH_OPEN_MIC_MIN_SPEECH', 2000),
            'per_minute' => $number('SPEECH_OPEN_MIC_PER_MINUTE', 60),
        ];
        $enabled = $values['SPEECH_OPEN_MIC'] ?? 'game';
        if ($enabled === 'on' || $enabled === 'off') $grant['enabled'] = $enabled === 'on';
        if ($delay = $number('SPEECH_OPEN_MIC_END_DELAY', 3000)) $grant['end_delay_ms'] = max(self::SHORTEST_END_DELAY, $delay);
        if ($level = $number('SPEECH_OPEN_MIC_SENSITIVITY', 10000)) $grant['sensitivity'] = max(100, $level);
        return $grant;
    }
}

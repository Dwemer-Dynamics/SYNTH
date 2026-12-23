<?php

// Global settings whose feature the Fallout 4 VR client cannot run. The Settings page greys them out while VR is connected.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\RuntimeSession;

final class RuntimeLaneSettings
{
    // Background NPC vision and NPC view pictures stay flat-only per SYNTH VR compositor policy.
    // Hypnosis, perception scan, drunk stumble and quest reactions are unlocked on VR 1.2.72 (A107-VR2).
    public const VR_UNAVAILABLE = [
        'VISION_BACKGROUND_NPCS', 'VISION_NPC_REFRESH_HOURS',
        'NPC_VIEW_PICTURE_MODE', 'NPC_VIEW_PICTURE_COOLDOWN_MINUTES', 'NPC_VIEW_PICTURES_PER_HOUR',
    ];

    /** @return array{runtime_lane: ?string, vr_unavailable: list<string>} The connected lane; null when unknown. */
    public static function describe(?object $db): array
    {
        try {
            $lane = RuntimeSession::connectedLane($db);
        } catch (\Throwable) {
            $lane = null;
        }

        return ['runtime_lane' => in_array($lane, ['flat', 'vr'], true) ? $lane : null, 'vr_unavailable' => self::VR_UNAVAILABLE];
    }
}

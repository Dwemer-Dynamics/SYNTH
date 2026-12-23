<?php

// Global settings whose feature the Fallout 4 VR client cannot run. The Settings page greys them out while VR is connected.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

use Synth\Core\Entities\System\RuntimeSession;

final class RuntimeLaneSettings
{
    // Each one is refused for runtime_variant=vr at ingress or by its manager (hypnosis, drunk stumble, perception,
    // background NPC vision) or by the event schema (quest reactions). Update the list when a VR lane opens one of them.
    public const VR_UNAVAILABLE = [
        'NPC_HYPNOSIS_ENABLED', 'NPC_PERCEPTION_ENABLED',
        'NPC_DRUNK_STUMBLE', 'RPG_COMMENTS_QUEST_CHANCE', 'VISION_BACKGROUND_NPCS', 'VISION_NPC_REFRESH_HOURS',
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

<?php

declare(strict_types=1);

namespace Synth\Tests\ConfigManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ConfigManager\RuntimeLaneSettings;

final class RuntimeLaneSettingsTest extends TestCase
{
    public function testVrUnlockedFeaturesAreAvailable(): void
    {
        $unavailable = RuntimeLaneSettings::VR_UNAVAILABLE;

        foreach ([
            'NPC_DRUNK_ENABLED',
            'NPC_DRUNK_DRINKS',
            'NPC_DRUNK_WINDOW_HOURS',
            'NPC_DRUNK_DURATION_HOURS',
            'NPC_DRUNK_VOICE',
            'ACTION_USE_PIPVISION',
            'NPC_DRUNK_STUMBLE',
            'NPC_HYPNOSIS_ENABLED',
            'NPC_PERCEPTION_ENABLED',
            'RPG_COMMENTS_QUEST_CHANCE',
        ] as $key) {
            self::assertNotContains($key, $unavailable, "$key must be available on VR (A107-VR1 + A107-VR2)");
        }
    }

    public function testVrStillMarksFlatOnlyBackgroundVisionSettingsUnavailable(): void
    {
        $unavailable = RuntimeLaneSettings::VR_UNAVAILABLE;

        foreach ([
            'VISION_BACKGROUND_NPCS',
            'VISION_NPC_REFRESH_HOURS',
            'NPC_VIEW_PICTURE_MODE',
            'NPC_VIEW_PICTURE_COOLDOWN_MINUTES',
            'NPC_VIEW_PICTURES_PER_HOUR',
        ] as $key) {
            self::assertContains($key, $unavailable, "$key must remain unavailable on VR per SYNTH VR compositor policy");
        }
    }
}

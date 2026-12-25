<?php

declare(strict_types=1);

namespace Synth\Tests\ConfigManager;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Synth\Managers\CharacterManager\CharacterCreator;
use Synth\Managers\ConfigManager\NativeSettingsCatalog;

final class NativeSettingsCatalogTest extends TestCase
{
    public function testParseAcceptsAllDeclaredOperations(): void
    {
        foreach (NativeSettingsCatalog::OPERATIONS as $op) {
            $parsed = NativeSettingsCatalog::parse(json_encode(['op' => $op], JSON_THROW_ON_ERROR));
            self::assertSame($op, $parsed['op']);
        }
    }

    public function testParseRejectsUnknownOperationOrMalformedBody(): void
    {
        $this->expectException(InvalidArgumentException::class);
        NativeSettingsCatalog::parse('{"op":"unknown.op"}');
    }

    public function testIsWriteDistinguishesReadAndMutationOps(): void
    {
        self::assertFalse(NativeSettingsCatalog::isWrite('globals.catalog'));
        self::assertFalse(NativeSettingsCatalog::isWrite('profile.detail'));
        self::assertFalse(NativeSettingsCatalog::isWrite('profile.presets'));
        self::assertFalse(NativeSettingsCatalog::isWrite('profile.copy.preview'));
        self::assertFalse(NativeSettingsCatalog::isWrite('npc.detail'));
        self::assertFalse(NativeSettingsCatalog::isWrite('factions.sync'));

        self::assertTrue(NativeSettingsCatalog::isWrite('globals.save'));
        self::assertTrue(NativeSettingsCatalog::isWrite('profile.save'));
        self::assertTrue(NativeSettingsCatalog::isWrite('profile.preset.save'));
        self::assertTrue(NativeSettingsCatalog::isWrite('profile.preset.overwrite'));
        self::assertTrue(NativeSettingsCatalog::isWrite('profile.preset.apply'));
        self::assertTrue(NativeSettingsCatalog::isWrite('profile.copy'));
        self::assertTrue(NativeSettingsCatalog::isWrite('npc.save_extended'));
        self::assertTrue(NativeSettingsCatalog::isWrite('npc.move'));
    }

    public function testGroupAndCardMappingCoversAllSettingAreas(): void
    {
        self::assertSame('connectors', NativeSettingsCatalog::groupOf('CORE_CONNECTOR_LARGE'));
        self::assertSame('connectors', NativeSettingsCatalog::groupOf('GLOBAL_STT_CONNECTOR_ID'));
        self::assertSame('background_life', NativeSettingsCatalog::groupOf('BGL_ENABLED'));
        self::assertSame('vision', NativeSettingsCatalog::groupOf('VISION_BACKGROUND_PLACES'));
        self::assertSame('speech_audio', NativeSettingsCatalog::groupOf('SPEECH_OPEN_MIC'));
        self::assertSame('narrator', NativeSettingsCatalog::groupOf('NARRATOR_INLINE_NARRATION_MODE'));
        self::assertSame('chat', NativeSettingsCatalog::groupOf('RECHAT_MODE'));
        self::assertSame('context', NativeSettingsCatalog::groupOf('NPC_DRUNK_ENABLED'));
        self::assertSame('gameplay', NativeSettingsCatalog::groupOf('QUEST_AUTHORED_NOTICES'));

        self::assertSame('Global Connectors', NativeSettingsCatalog::cardOf('CORE_CONNECTOR_LARGE', 'connectors'));
        self::assertSame('Drunk NPCs', NativeSettingsCatalog::cardOf('NPC_DRUNK_ENABLED', 'context'));
        self::assertSame('PipVision', NativeSettingsCatalog::cardOf('VISION_BACKGROUND_PLACES', 'vision'));
    }

    public function testVoiceFiltersAndAllTenHistoryCategoriesAreDeclared(): void
    {
        $filterValues = array_column(NativeSettingsCatalog::VOICE_FILTERS, 'value');
        self::assertContains('', $filterValues);
        self::assertContains('power_armor', $filterValues);
        self::assertContains('robot', $filterValues);
        self::assertContains('radio', $filterValues);
        self::assertContains('ghoul', $filterValues);

        $distinctKinds = array_values(array_unique(array_values(NativeSettingsCatalog::HISTORY_KINDS)));
        foreach ([
            'dialogue',
            'ambient_dialogue',
            'menu_dialogue',
            'location',
            'npc.action',
            'player.action',
            'book.read',
            'time.skip',
            'editor.event',
        ] as $expected) {
            self::assertContains($expected, $distinctKinds);
        }
    }

    public function testCharacterCreatorCatalogLocationsItemDescriptionAndPlacementRecipe(): void
    {
        $catalog = CharacterCreator::catalog();
        self::assertArrayHasKey('locations', $catalog);
        self::assertArrayHasKey('sanctuary_hills', $catalog['locations']);
        self::assertArrayHasKey('diamond_city', $catalog['locations']);
        self::assertSame('Diamond City Market', $catalog['locations']['diamond_city']);

        $firstFace = (string) array_key_first($catalog['faces']);
        $firstItem = (string) array_key_first($catalog['items']);
        $desc = CharacterCreator::itemDescription($firstItem, $catalog);
        self::assertArrayHasKey('description', $desc);
        self::assertStringContainsString($firstItem, $desc['description']);

        $recipe = CharacterCreator::recipe([
            'face' => $firstFace,
            'disposition' => 'friendly',
            'protection' => 'protected',
            'outfit' => null,
            'location' => 'diamond_city',
            'destination' => 'goodneighbor',
            'background' => true,
            'items' => [],
        ], $catalog);
        self::assertSame('diamond_city', $recipe['location']);
        self::assertSame('goodneighbor', $recipe['destination']);
        self::assertTrue($recipe['background']);

        // Backward compatibility: omitting placement fields defaults cleanly.
        $minimal = CharacterCreator::recipe([
            'face' => $firstFace,
            'disposition' => 'neutral',
            'protection' => 'normal',
            'outfit' => null,
            'items' => [],
        ], $catalog);
        self::assertNull($minimal['location']);
        self::assertNull($minimal['destination']);
        self::assertFalse($minimal['background']);
    }
}

<?php

declare(strict_types=1);

namespace Synth\Tests\Fallout4;

use PHPUnit\Framework\TestCase;
use Synth\Core\TurnRequest;
use Synth\Managers\ContextManager\ContextManager;
use Synth\Managers\ContextManager\WorldEventComment;
use Synth\Managers\LibraryManager\ItemInstanceDescriptions;
use Synth\Managers\PromptManager\TurnPrompts;
use Synth\Managers\SaveState\SaveState;
use Synth\Managers\WorldManager\WeatherNormalizer;
use Synth\Managers\WorldManager\WorldManager;

require_once dirname(__DIR__, 2) . '/managers/PromptManager/Native/synth_equipment_prompt.php';
require_once dirname(__DIR__, 2) . '/managers/ServerStatus/Native/activity_status.php';
require_once dirname(__DIR__, 2) . '/managers/ContextManager/Native/data_world_state.php';

/**
 * SYNTH FO8 server-only Fallout 4 quick-win bundle verification (pure unit tests, zero DB required).
 */
final class FalloutQuickWinsTest extends TestCase
{
    // -------------------------------------------------------------------------
    // 1. Wasteland Weather Normalizer + Far Harbor Radioactive Fog Cue
    // -------------------------------------------------------------------------

    public function testWeatherNormalizerMapsVanillaAndDlcEditorIdsWithoutLeakingRawIds(): void
    {
        $cases = [
            'CommonwealthClear' => 'Clear skies',
            'CommonwealthMistyRainy' => 'Misty and rainy',
            'CommonwealthRain' => 'Rainy',
            'CommonwealthOvercast' => 'Overcast',
            'CommonwealthFoggy' => 'Foggy',
            'CommonwealthDusty' => 'Dusty haze',
            'CommonwealthPolluted' => 'Polluted, hazy skies',
            'CommonwealthGSOvercast' => 'Toxic, irradiated Glowing Sea haze',
            'CommonwealthGSRadstorm' => 'Radioactive storm (radstorm)',
            'DLC03_RadFogWeather' => 'Radioactive Island Fog',
            'dlc03_radmistweatherFast' => 'Radioactive Island mist',
            'DLC03_ClearWeatherFast' => 'Clear coastal skies',
            'DLC03_Foggy' => 'Thick coastal fog',
            'DLC04NukaWorldClear' => 'Clear, dry desert skies',
            'DLC04NukaWorldClearDusty' => 'Clear, dusty desert skies',
            'DLC04NukaWorldDust' => 'Dry, dusty winds',
            'DLC04NukaWorldRain' => 'Desert rain',
            'DLC04NukaWorldEndGameDark' => 'Dark, ominous desert skies',
            'DLC04_NukaWorldClear' => 'Clear, dry desert skies',
            'VRWorkshopShared_CommonwealthGSRadstormNoHazard' => 'Stormy, eerie green skies',
        ];

        foreach ($cases as $raw => $expected) {
            $normalized = WeatherNormalizer::normalize($raw);
            self::assertSame($expected, $normalized, "Failed normalizing {$raw}");
            self::assertStringNotContainsString($raw, $normalized, "Raw EditorID leaked for {$raw}");
        }

        // Already human-readable strings remain intact.
        self::assertSame('Rain', WeatherNormalizer::normalize('Rain'));
        self::assertSame('Fog', WeatherNormalizer::normalize(' Fog '));
        self::assertSame('', WeatherNormalizer::normalize('unknown'));
    }

    public function testWeatherNormalizerHeuristicFallbackHandlesUnknownModEditorIds(): void
    {
        $acidRain = WeatherNormalizer::normalize('DLC03_CustomAcidRainWeather');
        self::assertSame('Custom acid rain', $acidRain);
        self::assertStringNotContainsString('DLC03_', $acidRain);
        self::assertStringNotContainsString('Weather', $acidRain);

        $heavySnow = WeatherNormalizer::normalize('CommonwealthHeavySnowWeather');
        self::assertSame('Heavy snow', $heavySnow);

        $modDust = WeatherNormalizer::normalize('TrueStorms_HeavyAshStorm');
        self::assertSame('Heavy ash storm', $modDust);

        $nukaStorm = WeatherNormalizer::normalize('DLC04_NukaWorldScorchingWindWeather');
        self::assertSame('Scorching wind', $nukaStorm);

        $fastStorm = WeatherNormalizer::normalize('DLC03_CustomStormWeatherFast');
        self::assertSame('Custom storm', $fastStorm);
        self::assertStringNotContainsString('Weather', $fastStorm);
        self::assertStringNotContainsString('Fast', $fastStorm);
    }

    public function testContextManagerSituationNormalizesWorldWeather(): void
    {
        $manager = new ContextManager($this->createStub(SaveState::class));
        $request = new TurnRequest(
            event: ['protocol_version' => 2, 'type' => 'input_text'],
            context: [
                'player' => ['display_name' => 'Nate', 'form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-fo8'],
                'target' => ['display_name' => 'Piper', 'form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-fo8'],
                'payload' => [
                    'world' => [
                        'location' => 'Acadia',
                        'time' => '14:30',
                        'weather' => 'DLC03_RadFogWeather',
                    ],
                    'audience' => [],
                ],
            ],
        );

        $situation = $manager->situation($request);
        self::assertSame('Radioactive Island Fog', $situation['world']['weather'] ?? null);
    }

    public function testFarHarborRadFogGetsDistinctHazardCueAndGlowingSeaAndRadstormDedup(): void
    {
        // Far Harbor radioactive Fog: distinct from radstorm (radstorm=false per radstorm_weather.hpp).
        $farHarbor = WorldManager::fromPayload([
            'worldspace' => 'Far Harbor',
            'location' => 'Acadia',
            'weather' => 'DLC03_RadFogWeather',
            'radstorm' => false,
        ]);
        $fhBlock = $farHarbor->promptBlock();
        self::assertStringContainsString('<weather>Radioactive Island Fog</weather>', $fhBlock);
        self::assertStringNotContainsString('DLC03_RadFogWeather', $fhBlock);
        self::assertStringNotContainsString('<radstorm>', $fhBlock);
        self::assertStringContainsString('<weather_hazard>', $fhBlock);
        self::assertStringContainsString('radioactive Fog', $fhBlock);
        self::assertTrue(WeatherNormalizer::isFarHarborRadFog('DLC03_RadFogWeather'));
        self::assertTrue(WeatherNormalizer::isFarHarborRadFog('RadFog'));

        // Glowing Sea overcast emits toxic Glowing Sea hazard cue even when radstorm flag is false.
        $glowingSea = WorldManager::fromPayload([
            'worldspace' => 'Commonwealth',
            'location' => 'Crater of Atom',
            'weather' => 'CommonwealthGSOvercast',
            'radstorm' => false,
        ]);
        $gsBlock = $glowingSea->promptBlock();
        self::assertStringContainsString('<weather>Toxic, irradiated Glowing Sea haze</weather>', $gsBlock);
        self::assertStringContainsString('<weather_hazard>', $gsBlock);
        self::assertStringContainsString('Glowing Sea', $gsBlock);

        // Glowing Sea radstorm WITHOUT world.radstorm (e.g. VR): emits <weather_hazard>.
        $vrRadstorm = WorldManager::fromPayload([
            'worldspace' => 'Commonwealth',
            'weather' => 'CommonwealthGSRadstorm',
            'radstorm' => false,
        ]);
        self::assertStringContainsString('<weather_hazard>', $vrRadstorm->promptBlock());

        // Active world.radstorm=true: preserves <radstorm> without duplicating <weather_hazard>.
        $flatRadstorm = WorldManager::fromPayload([
            'worldspace' => 'Commonwealth',
            'weather' => 'CommonwealthGSRadstorm',
            'radstorm' => true,
        ]);
        $flatBlock = $flatRadstorm->promptBlock();
        self::assertStringContainsString('<radstorm>A radstorm is under way.</radstorm>', $flatBlock);
        self::assertStringNotContainsString('<weather_hazard>', $flatBlock);

        // Radiation-free workshop radstorm produces no hazard cue.
        $workshop = WorldManager::fromPayload([
            'worldspace' => 'Commonwealth',
            'weather' => 'VRWorkshopShared_CommonwealthGSRadstormNoHazard',
            'radstorm' => false,
        ]);
        self::assertStringNotContainsString('<weather_hazard>', $workshop->promptBlock());

        // Indoors suppresses outdoor weather hazard cues.
        $indoors = WorldManager::fromPayload([
            'worldspace' => 'Far Harbor',
            'weather' => 'DLC03_RadFogWeather',
            'interior' => true,
        ]);
        self::assertStringNotContainsString('<weather_hazard>', $indoors->promptBlock());
    }

    // -------------------------------------------------------------------------
    // 2. Reactive Companion Comments on Player Chem / Aid / RadAway Consumption
    // -------------------------------------------------------------------------

    public function testNotableFalloutConsumablesTriggerWhileMundaneFoodAndWaterDoNot(): void
    {
        $notable = [
            'Jet' => 'chem',
            'Psycho' => 'chem',
            'Psycho-Jet' => 'chem',
            'Psycho Jet' => 'chem',
            'Buffout' => 'chem',
            'Med-X' => 'chem',
            'Mentats' => 'chem',
            'Grape Mentats' => 'chem',
            'Overdrive' => 'chem',
            'Ultra Jet' => 'chem',
            'Fury' => 'chem',
            'Calmex' => 'chem',
            'Day Tripper' => 'chem',
            'Daddy-O' => 'chem',
            'X-Cell' => 'chem',
            'RadAway' => 'rad_aid',
            'Rad-X' => 'rad_aid',
            'Addictol' => 'rad_aid',
            'Stimpak' => 'medical',
            'Whiskey' => 'alcohol',
            'Vodka' => 'alcohol',
            'Bourbon' => 'alcohol',
            'Moonshine' => 'alcohol',
            "Bobrov's Best Moonshine" => 'alcohol',
            "Bobrov's Best" => 'alcohol',
        ];

        foreach ($notable as $item => $expectedCategory) {
            self::assertSame($expectedCategory, WorldEventComment::consumableCategory($item), "Expected {$item} to match {$expectedCategory}");
            self::assertTrue(WorldEventComment::isNotableConsumable($item), "Expected {$item} to be notable");
        }

        $mundane = [
            'Purified Water',
            'Dirty Water',
            'Nuka-Cola',
            'Nuka-Cola Quantum',
            'Cram',
            'Salisbury Steak',
            'Mutfruit',
            'Tato',
            'Corn',
            'Noodle Cup',
            'Radstag Stew',
            'Radroach Meat',
            'Roasted Mirelurk Meat',
            'Sweet Roll',
            'BlamCo Mac and Cheese',
            'Beer',
            'Gwinnett Stout',
        ];

        foreach ($mundane as $item) {
            self::assertNull(WorldEventComment::consumableCategory($item), "Mundane item {$item} must not trigger");
            self::assertFalse(WorldEventComment::isNotableConsumable($item), "Mundane item {$item} must not be notable");
        }

        // Mixed batch extracts only noteworthy consumables and builds a grounded fact.
        $comment = WorldEventComment::evaluateConsumableComment([
            ['display_name' => 'Purified Water', 'count' => 2],
            ['display_name' => 'Psycho-Jet', 'count' => 1],
            ['display_name' => 'Cram', 'count' => 1],
            ['display_name' => 'RadAway', 'count' => 1],
        ], 'Nate');
        self::assertNotNull($comment);
        self::assertSame('player_consumed', $comment['kind']);
        self::assertSame(['Psycho-Jet', 'RadAway'], $comment['items']);
        self::assertSame('You have just watched Nate use Psycho-Jet and RadAway.', $comment['text']);

        // Category labels for live Protocol v2 player_consume history lines.
        self::assertSame('chem', WorldEventComment::consumableCategoryLabel('Psycho-Jet'));
        self::assertSame('anti-radiation aid', WorldEventComment::consumableCategoryLabel('RadAway'));
        self::assertSame('medical aid', WorldEventComment::consumableCategoryLabel('Stimpak'));
        self::assertSame('strong alcohol', WorldEventComment::consumableCategoryLabel('Whiskey'));
        self::assertNull(WorldEventComment::consumableCategoryLabel('Purified Water'));

        // Purely mundane batch produces null (no companion spam).
        self::assertNull(WorldEventComment::evaluateConsumableComment([
            ['display_name' => 'Purified Water', 'count' => 3],
            ['display_name' => 'Mutfruit', 'count' => 2],
        ], 'Nate'));

        // JSON payload extraction matches items list, scalar item, object item, and free-form text, ignoring mundane payloads.
        self::assertSame(['Jet'], WorldEventComment::notableConsumablesFromPayload('{"player":"Nora","items":[{"name":"Purified Water"},{"name":"Jet"}]}'));
        self::assertSame(['Jet'], WorldEventComment::notableConsumablesFromPayload('{"player":"Nora","item":"Jet"}'));
        self::assertSame([], WorldEventComment::notableConsumablesFromPayload('{"player":"Nora","items":[{"name":"Purified Water"},{"name":"Cram"}]}'));
        self::assertSame(['Psycho-Jet', 'RadAway'], WorldEventComment::notableConsumablesFromPayload('{"text":"Nora consumed Psycho-Jet and RadAway"}'));

        // TurnPrompts::playerConsumedPrompt enables high-interest chems/RadAway and suppresses mundane food/water.
        $chemPrompt = TurnPrompts::playerConsumedPrompt('{"player":"Nora","items":[{"name":"Jet"},{"name":"RadAway"}]}');
        self::assertArrayNotHasKey('dontuse', $chemPrompt['extra']);
        self::assertTrue($chemPrompt['extra']['full_dialogue_prompt'] ?? false);
        self::assertTrue($chemPrompt['extra']['disable_actions'] ?? false);
        self::assertSame(['You have just watched Nora use Jet and RadAway.'], $chemPrompt['player_request']);

        $scalarChemPrompt = TurnPrompts::playerConsumedPrompt('{"player":"Nora","item":"Jet"}');
        self::assertArrayNotHasKey('dontuse', $scalarChemPrompt['extra']);
        self::assertSame(['You have just watched Nora use Jet.'], $scalarChemPrompt['player_request']);

        $waterPrompt = TurnPrompts::playerConsumedPrompt('{"player":"Nora","items":[{"name":"Purified Water"},{"name":"Mutfruit"}]}');
        self::assertTrue($waterPrompt['extra']['dontuse'] ?? false);
    }

    public function testMalformedPlayerConsumedPayloadsDoNotThrowOrWarn(): void
    {
        $malformed = [
            '{"items":"not_array"}',
            '{"player":["arr"],"items":[{"name":["arr"]}]}',
            '{"player":["arr"],"item":["arr"],"text":["arr"]}',
            '{"items":[123,null,{"display_name":["nested"],"count":"bad"}]}',
            '{"item":"Purified Water"}',
        ];

        foreach ($malformed as $raw) {
            self::assertSame([], WorldEventComment::notableConsumablesFromPayload($raw), "Unexpected notable hit for {$raw}");
            $prompt = TurnPrompts::playerConsumedPrompt($raw);
            self::assertTrue($prompt['extra']['dontuse'] ?? false, "Malformed mundane payload must stay suppressed: {$raw}");
            self::assertIsString($prompt['player_request'][0] ?? null);
        }
    }

    // -------------------------------------------------------------------------
    // 3. Iconic Uniform & Faction Attire Awareness
    // -------------------------------------------------------------------------

    public function testIconicUniformRecognitionAndZeroBloatForOrdinaryOutfits(): void
    {
        $iconicCases = [
            'Vault 111 Jumpsuit' => 'Vault 111 jumpsuit',
            'Silver Shroud Costume' => 'Silver Shroud',
            "Mechanist's Armor" => 'Mechanist',
            'BOS Officer Uniform' => 'Brotherhood of Steel',
            "Maxson's Battlecoat" => 'Brotherhood of Steel Elder',
            "Minutemen General's Uniform" => "Minutemen General's",
            'Railroad Armored Coat Mk IV' => 'Railroad armored coat',
            'Courser Uniform' => 'Institute Courser',
            'Institute Lab Coat' => 'Institute lab coat',
            'Institute Jumper' => 'Institute jumpsuit',
            "Grognak's Costume" => 'Grognak',
            'Atom Cats Jacket and Jeans' => 'Atom Cats',
            "Robes of Atom's Devoted" => 'Children of Atom',
            'Overboss Power Armor' => 'Nuka-World Raider Overboss',
            'Disciples Spiked Metal Armor' => 'Nuka-World raider gang',
        ];

        foreach ($iconicCases as $itemName => $expectedFragment) {
            $prompt = $this->renderEquipmentPrompt([
                $this->wornItem('0x0001EE7C', $itemName),
            ]);
            self::assertStringContainsString('Attire:', $prompt, "Missing attire cue for {$itemName}");
            $decoded = html_entity_decode($prompt, ENT_QUOTES | ENT_XML1, 'UTF-8');
            self::assertStringContainsString($expectedFragment, $decoded, "Unexpected attire cue for {$itemName}");
            // Must remain strictly valid XML for synth_equipment_observer_message.
            $observer = $this->observerMessage($prompt);
            self::assertStringNotContainsString('unavailable="true"', $observer['content'], "Invalid XML for {$itemName}");
        }

        // Matching pieces (e.g. Silver Shroud Costume + Hat) deduplicate cleanly to a single cue.
        $shroudCues = ItemInstanceDescriptions::iconicAttireCues([
            $this->wornItem('0x000E1A25', 'Silver Shroud Costume'),
            $this->wornItem('0x0014E58E', 'Silver Shroud Hat'),
        ]);
        self::assertCount(1, $shroudCues);

        // Ordinary wasteland gear and ambiguous accessories emit zero attire cue (no prompt bloat / false positives).
        $ordinaryPrompt = $this->renderEquipmentPrompt([
            $this->wornItem('0x000787D8', 'Leather Chest Piece'),
            $this->wornItem('0x000AF0E4', 'Road Leathers'),
            $this->wornItem('0x0011E2C8', 'Flannel Shirt and Jeans'),
            $this->wornItem('0x0011E2C9', "General's Hat"),
            $this->wornItem('0x0011E2CA', 'Operators Goggles'),
        ]);
        self::assertStringNotContainsString('Attire:', $ordinaryPrompt);
    }

    // -------------------------------------------------------------------------
    // 4. Noteworthy Non-Legendary Weapon Mod Tags
    // -------------------------------------------------------------------------

    public function testNoteworthyWeaponModTagsFromModFormIdsAndDisplayNamesWithoutBloat(): void
    {
        // Renamed weapon with no mod words in display_name still detects tactical OMODs via Fallout4.esm concrete OMOD FormIDs.
        $renamedWeapon = $this->weaponItem('0x000DF42E', 'Wasteland Whisper', [
            '0x001483F8', // mod_CombatRifle_Muzzle_Suppressor
            '0x00148420', // mod_CombatRifle_Scope_ScopeLong_Recon
            '0x001483F4', // mod_CombatRifle_Muzzle_BayonetLarge
        ]);
        self::assertSame(['suppressed', 'recon scope', 'bayonet'], ItemInstanceDescriptions::weaponModTags($renamedWeapon));

        // MIRV Fat Man & Plasma Flamer via Fallout4.esm concrete OMOD FormIDs.
        $mirv = $this->weaponItem('0x000BD56F', 'Big Boy', ['0x001AC24C']);
        self::assertSame(['MIRV cluster launcher'], ItemInstanceDescriptions::weaponModTags($mirv));
        $plasmaFlamer = $this->weaponItem('0x00100AE9', 'Green Burn', ['0x0005E6D2']);
        self::assertSame(['plasma flamer barrel'], ItemInstanceDescriptions::weaponModTags($plasmaFlamer));

        // Display-name fallback covers Flat & VR (cryo/plasma/flamer barrels, automatic receiver, extended/drum mags).
        self::assertSame(['suppressed', 'sniper scope'], ItemInstanceDescriptions::weaponModTags($this->weaponItem('0x0004F46A', 'Suppressed Sniper Hunting Rifle')));
        self::assertSame(['bayonet', 'automatic receiver', 'drum magazine'], ItemInstanceDescriptions::weaponModTags($this->weaponItem('0x000DF42E', 'Bayoneted Automatic Drum Combat Rifle')));
        self::assertSame(['cryo barrel'], ItemInstanceDescriptions::weaponModTags($this->weaponItem('0x00171B2B', 'Crystallizing Barrel Cryolator')));
        self::assertSame(['plasma flamer barrel'], ItemInstanceDescriptions::weaponModTags($this->weaponItem('0x00100AE9', 'Overcharged Plasma Thrower')));
        self::assertSame(['extended magazine'], ItemInstanceDescriptions::weaponModTags($this->weaponItem('0x00004822', 'Extended Magazine 10mm Pistol')));

        // Capped cleanly at 3 tags even when 5 attachments are present.
        $overloaded = $this->weaponItem('0x000DF42E', 'Suppressed Automatic Drum Combat Rifle', [
            '0x001483F8', // suppressor (deduped with name)
            '0x00148420', // recon scope
            '0x001483F4', // bayonet
            '0x001483D5', // drum mag (deduped with name)
        ]);
        self::assertCount(3, ItemInstanceDescriptions::weaponModTags($overloaded));

        // Plain weapons and semi-automatic weapons emit zero mod cues (no bloat).
        foreach (['10mm Pistol', 'Combat Rifle', 'Semi-Automatic Combat Rifle', 'Pipe Rifle', 'Baseball Bat', 'Flamer'] as $plainName) {
            $plainPrompt = $this->renderEquipmentPrompt([$this->weaponItem('0x00004822', $plainName)]);
            self::assertStringNotContainsString('[suppressed', $plainPrompt, "Plain weapon {$plainName} must not emit mod cues");
            self::assertStringNotContainsString($plainName . ' [', $plainPrompt, "Plain weapon {$plainName} must not emit mod cues");
        }

        // Rendered compact equipment includes concise weapon mod cues and stays valid XML for synth_equipment_observer_message.
        $moddedPrompt = $this->renderEquipmentPrompt([$renamedWeapon]);
        self::assertStringContainsString('Wasteland Whisper [suppressed, recon scope, bayonet]', $moddedPrompt);
        $observer = $this->observerMessage($moddedPrompt);
        self::assertStringNotContainsString('unavailable="true"', $observer['content']);
    }

    // -------------------------------------------------------------------------
    // 5. Dead FNV Karma Cleanup
    // -------------------------------------------------------------------------

    public function testDeadFnvKarmaBlockIsRemovedFromWorldStateConditionLines(): void
    {
        foreach ([500, 0, -500] as $karmaValue) {
            $lines = \synthBuildCurrentConditionLinesFromMetadata([
                'health' => 90,
                'health_max' => 100,
                'action_points' => 60,
                'action_points_max' => 100,
                'karma' => $karmaValue,
            ]);
            self::assertContains('- Health: Near full health', $lines);
            self::assertContains('- Action Points: Partly spent', $lines);
            foreach ($lines as $line) {
                self::assertStringNotContainsString('Karma', $line);
            }
        }

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/managers/ContextManager/Native/data_world_state.php');
        self::assertStringNotContainsString("['karma']", $source);
        self::assertStringNotContainsString('- Karma:', $source);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function wornItem(string $formId, string $name): array
    {
        return [
            'form_id' => $formId,
            'origin_plugin' => 'Fallout4.esm',
            'display_name' => $name,
            'form_type' => 29,
            'equipped' => true,
        ];
    }

    /**
     * @param list<string>|null $modFormIds
     * @return array<string, mixed>
     */
    private function weaponItem(string $formId, string $name, ?array $modFormIds = null): array
    {
        $item = [
            'form_id' => $formId,
            'origin_plugin' => 'Fallout4.esm',
            'display_name' => $name,
            'form_type' => 43,
            'equipped' => true,
        ];
        if ($modFormIds !== null) {
            $item['mod_form_ids'] = $modFormIds;
        }

        return $item;
    }

    /** @param list<array<string, mixed>> $inventory */
    private function renderEquipmentPrompt(array $inventory): string
    {
        $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-fo8', 'display_name' => 'Nate'];
        $target = ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-fo8', 'display_name' => 'Piper'];
        $states = [
            [
                'actor' => $player,
                'inventory' => $inventory,
                'inventory_observation' => 'complete',
                'weapon_drawn' => true,
            ],
            [
                'actor' => $target,
                'inventory' => [],
                'inventory_observation' => 'complete',
                'weapon_drawn' => false,
            ],
        ];

        return \synth_protocol_equipment_prompt($states, $player, $target);
    }

    /** @return array<string, mixed> */
    private function observerMessage(string $equipmentPrompt): array
    {
        return \synth_equipment_observer_message(
            ['protocol_version' => 2, 'type' => 'input_text'],
            $equipmentPrompt
        );
    }
}

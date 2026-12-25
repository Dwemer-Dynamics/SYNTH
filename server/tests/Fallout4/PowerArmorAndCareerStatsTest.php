<?php

declare(strict_types=1);

namespace Synth\Tests\Fallout4;

use DomainException;
use PHPUnit\Framework\TestCase;
use Synth\Core\TurnRequest;
use Synth\Managers\ContextManager\ContextManager;
use Synth\Managers\ContextManager\PlayerCareerStats;
use Synth\Managers\ContextManager\PowerArmorDetail;
use Synth\Managers\SaveState\SaveState;
use Synth\Managers\WorldKnowledgeManager\Fallout\StoredStats;

require_once dirname(__DIR__, 2) . '/managers/WorldKnowledgeManager/Fallout/fallout_stats.php';

/**
 * SYNTH P3-FO12: Power Armor Telemetry Depth (context.power_armor_detail.v1),
 * Real Fallout 4 Career Misc Stats (context.player_stats.v1), and cleaned FO4 fallout_stats.php.
 */
final class PowerArmorAndCareerStatsTest extends TestCase
{
    private function samplePowerArmor(array $overrides = []): array
    {
        return array_merge([
            'observation' => 'complete',
            'suit_model' => 'T-60',
            'paint' => 'Brotherhood of Steel',
            'fusion_core_percent' => 14,
            'fusion_cores_carried' => 3,
            'equipped_pieces' => 5,
            'broken_pieces' => ['left_leg'],
            'damaged_pieces' => ['torso'],
        ], $overrides);
    }

    private function samplePlayerStats(array $overrides = []): array
    {
        return array_merge([
            'observation' => 'complete',
            'counters' => [
                'locations_discovered' => 142,
                'quests_completed' => 28,
                'days_passed' => 47,
                'people_killed' => 214,
                'creatures_killed' => 189,
                'synths_killed' => 34,
                'robots_killed' => 41,
                'legendary_enemies_killed' => 19,
                'locks_picked' => 45,
                'computers_hacked' => 12,
                'speech_successes' => 31,
                'pockets_picked' => 4,
                'murders' => 0,
                'items_stolen' => 7,
                'workshops_unlocked' => 6,
                'objects_built' => 118,
                'weapon_mods_crafted' => 22,
                'chems_taken' => 32,
                'stimpaks_taken' => 54,
                'radaway_taken' => 17,
                'magazines_found' => 9,
                'bobbleheads_collected' => 4,
                'caps_found' => 12450,
            ],
        ], $overrides);
    }

    public function testPowerArmorIsOfferedAndAllowedOnV2FlatAndVr(): void
    {
        self::assertTrue(PowerArmorDetail::isOffered([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'capabilities' => [PowerArmorDetail::CAPABILITY],
        ]));
        self::assertTrue(PowerArmorDetail::isOffered([
            'protocol_version' => 2,
            'runtime_variant' => 'vr',
            'capabilities' => ['context.actor_identity', PowerArmorDetail::CAPABILITY],
        ]));
        self::assertFalse(PowerArmorDetail::isOffered([
            'protocol_version' => 1,
            'runtime_variant' => 'flat',
            'capabilities' => [PowerArmorDetail::CAPABILITY],
        ]));
        self::assertFalse(PowerArmorDetail::isOffered([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'capabilities' => ['context.actor_identity'],
        ]));

        self::assertTrue(PowerArmorDetail::isAllowedOn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'capabilities' => [PowerArmorDetail::CAPABILITY],
            'payload' => ['power_armor_detail' => $this->samplePowerArmor()],
        ]));
        self::assertFalse(PowerArmorDetail::isAllowedOn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'capabilities' => ['context.actor_identity'],
            'payload' => ['power_armor_detail' => $this->samplePowerArmor()],
        ]));
    }

    public function testPowerArmorValidateAcceptsValidAndRejectsInvalid(): void
    {
        $valid = $this->samplePowerArmor();
        self::assertSame($valid, PowerArmorDetail::validate($valid));

        $minimal = [
            'observation' => 'partial',
            'equipped_pieces' => 0,
            'broken_pieces' => [],
            'damaged_pieces' => [],
        ];
        self::assertSame($minimal, PowerArmorDetail::validate($minimal));

        $cases = [
            'not array' => 'bad',
            'unknown key' => $this->samplePowerArmor(['jetpack' => true]),
            'missing observation' => array_diff_key($this->samplePowerArmor(), ['observation' => true]),
            'bad observation' => $this->samplePowerArmor(['observation' => 'unavailable']),
            'percent over 100' => $this->samplePowerArmor(['fusion_core_percent' => 101]),
            'percent negative' => $this->samplePowerArmor(['fusion_core_percent' => -1]),
            'cores over 9999' => $this->samplePowerArmor(['fusion_cores_carried' => 10000]),
            'equipped over 6' => $this->samplePowerArmor(['equipped_pieces' => 7, 'broken_pieces' => []]),
            'equipped + broken over 6' => $this->samplePowerArmor(['equipped_pieces' => 6, 'broken_pieces' => ['left_leg']]),
            'damaged exceeds equipped' => $this->samplePowerArmor(['equipped_pieces' => 0, 'broken_pieces' => [], 'damaged_pieces' => ['torso']]),
            'duplicate broken slot' => $this->samplePowerArmor(['equipped_pieces' => 4, 'broken_pieces' => ['left_leg', 'left_leg']]),
            'duplicate damaged slot' => $this->samplePowerArmor(['damaged_pieces' => ['torso', 'torso']]),
            'overlap broken and damaged' => $this->samplePowerArmor(['broken_pieces' => ['torso'], 'damaged_pieces' => ['torso']]),
            'invalid slot name' => $this->samplePowerArmor(['broken_pieces' => ['boots']]),
            'suit model too long' => $this->samplePowerArmor(['suit_model' => str_repeat('X', 65)]),
            'empty paint' => $this->samplePowerArmor(['paint' => '']),
        ];

        foreach ($cases as $label => $bad) {
            try {
                PowerArmorDetail::validate($bad);
                self::fail("Expected DomainException for power_armor_detail case: {$label}");
            } catch (DomainException $e) {
                self::assertSame('invalid_power_armor_detail', $e->getMessage(), "Wrong exception for {$label}");
            }
        }
    }

    public function testPowerArmorPromptSectionIsGroundedAndSilentWhenOutOfPowerArmor(): void
    {
        // Full suit with paint, broken piece, damaged piece, low power, spare cores
        $prompt = PowerArmorDetail::promptSection(
            ['power_armor_detail' => $this->samplePowerArmor()],
            'Nate'
        );
        self::assertStringContainsString('<power_armor_status>', $prompt);
        self::assertStringContainsString('</power_armor_status>', $prompt);
        self::assertStringContainsString(
            'Nate is wearing T-60 Power Armor (Brotherhood of Steel paint): 5/6 armor plates intact, broken left leg, heavily damaged torso; Fusion Core at 14% (low power, 2 spare cores carried).',
            $prompt
        );

        // Bare frame
        $bare = PowerArmorDetail::promptSection([
            'power_armor_detail' => [
                'observation' => 'complete',
                'suit_model' => 'Power Armor Frame',
                'fusion_core_percent' => 88,
                'fusion_cores_carried' => 1,
                'equipped_pieces' => 0,
                'broken_pieces' => [],
                'damaged_pieces' => [],
            ],
        ], 'Nora');
        self::assertStringContainsString('Nora is wearing a bare Power Armor Frame: 0/6 armor plates mounted; Fusion Core at 88% (no spare cores carried).', $bare);

        // Absent payload -> zero bloat
        self::assertSame('', PowerArmorDetail::promptSection([], 'Nate'));
        self::assertSame('', PowerArmorDetail::promptSection(null, 'Nate'));

        // Explicit in_power_armor=false in player actor_states suppresses output
        $outOfSuit = PowerArmorDetail::promptSection([
            'player' => [
                'form_id' => '0x00000014',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => 'save-001',
                'display_name' => 'Nate',
            ],
            'actor_states' => [[
                'actor' => [
                    'form_id' => '0x00000014',
                    'origin_plugin' => 'Fallout4.esm',
                    'playthrough_id' => 'save-001',
                ],
                'in_power_armor' => false,
            ]],
            'power_armor_detail' => $this->samplePowerArmor(),
        ], 'Nate');
        self::assertSame('', $outOfSuit);
    }

    public function testPlayerCareerStatsValidateAndPromptProjection(): void
    {
        $valid = $this->samplePlayerStats();
        self::assertSame($valid, PlayerCareerStats::validate($valid));

        $partialEmpty = ['observation' => 'partial', 'counters' => []];
        self::assertSame($partialEmpty, PlayerCareerStats::validate($partialEmpty));

        $cases = [
            'not array' => 'bad',
            'unknown top key' => $this->samplePlayerStats(['extra' => true]),
            'missing counters' => ['observation' => 'complete'],
            'complete empty counters' => ['observation' => 'complete', 'counters' => []],
            'unknown FNV counter' => ['observation' => 'partial', 'counters' => ['caravan_games_won' => 5]],
            'negative counter' => ['observation' => 'partial', 'counters' => ['locks_picked' => -1]],
            'counter over max' => ['observation' => 'partial', 'counters' => ['caps_found' => 100000001]],
            'non-int counter' => ['observation' => 'partial', 'counters' => ['locks_picked' => '12']],
        ];

        foreach ($cases as $label => $bad) {
            try {
                PlayerCareerStats::validate($bad);
                self::fail("Expected DomainException for player_stats case: {$label}");
            } catch (DomainException $e) {
                self::assertSame('invalid_player_stats', $e->getMessage(), "Wrong exception for {$label}");
            }
        }

        // Prompt projection: concise <= 8 highlights, never dumps zero counters
        $prompt = PlayerCareerStats::promptSection(['player_stats' => $valid], 'Nate');
        self::assertStringContainsString('<player_career_stats>', $prompt);
        self::assertStringContainsString('</player_career_stats>', $prompt);
        self::assertStringContainsString('142 locations discovered', $prompt);
        self::assertStringContainsString('28 quests completed', $prompt);
        self::assertStringContainsString('6 settlements unlocked', $prompt);
        self::assertStringContainsString('19 legendary enemies felled', $prompt);
        self::assertStringContainsString('45 locks picked', $prompt);
        self::assertStringContainsString('12 computers hacked', $prompt);
        self::assertStringNotContainsString('0 murder', $prompt);

        // All-zero counters produce zero bloat
        self::assertSame('', PlayerCareerStats::promptSection([
            'player_stats' => [
                'observation' => 'complete',
                'counters' => ['locations_discovered' => 0, 'quests_completed' => 0, 'murders' => 0],
            ],
        ], 'Nate'));
    }

    public function testContextManagerSituationProjectsPowerArmorAndCareerStats(): void
    {
        $manager = new ContextManager($this->createStub(SaveState::class));
        $player = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-001',
            'display_name' => 'Nate',
        ];
        $req = new TurnRequest(
            event: ['type' => 'input_text', 'payload' => []],
            context: [
                'player' => $player,
                'target' => [
                    'form_id' => '0x00002F1F',
                    'origin_plugin' => 'Fallout4.esm',
                    'playthrough_id' => 'save-001',
                    'display_name' => 'Piper',
                ],
                'payload' => [
                    'audience' => [],
                    'power_armor_detail' => $this->samplePowerArmor(),
                    'player_stats' => $this->samplePlayerStats(),
                ],
            ]
        );
        $situation = $manager->situation($req);
        self::assertArrayHasKey('power_armor_status', $situation);
        self::assertStringContainsString('<power_armor_status>', $situation['power_armor_status']);
        self::assertArrayHasKey('player_career_stats', $situation);
        self::assertStringContainsString('<player_career_stats>', $situation['player_career_stats']);
    }

    public function testFalloutStatsCatalogHasOnlyRealFo4StatsAndZeroFnvRemnants(): void
    {
        $categories = synthFalloutStatCategories();
        $names = synthFalloutStatNames();

        self::assertSame(['General', 'Quest', 'Combat', 'Crafting', 'Crime'], array_keys($categories));
        self::assertSame(count($names), count(array_unique($names)), 'Duplicate stat names found');

        $expectedFo4 = [
            'Locations Discovered',
            'Days Passed',
            'Hours Slept',
            'Hours Waiting',
            'Quests Completed',
            'Main Quests Completed',
            'Side Quests Completed',
            'Minutemen Quests Completed',
            'Brotherhood of Steel Quests Completed',
            'Railroad Quests Completed',
            'Institute Quests Completed',
            'People Killed',
            'Animals Killed',
            'Creatures Killed',
            'Robots Killed',
            'Synths Killed',
            'Turrets Killed',
            'Legendary Enemies Killed',
            'Critical Strikes',
            'Sneak Attacks',
            'Backstabs',
            'Weapon Mods Crafted',
            'Armor Mods Crafted',
            'Plants Harvested',
            'Chems Crafted',
            'Food Cooked',
            'Workshops Unlocked',
            'Items Scrapped',
            'Objects Built',
            'Supply Lines Created',
            'Locks Picked',
            'Computers Hacked',
            'Pockets Picked',
            'Items Stolen',
            'Assaults',
            'Murders',
            'Trespasses',
            'Speech Successes',
            'Persuasions',
            'Intimidations',
            'Caps Found',
            'Most Caps Carried',
            'Junk Collected',
            'Chests Looted',
            'Magazines Found',
            'Bobbleheads Collected',
            'Stimpaks Taken',
            'RadAway Taken',
            'Chems Taken',
            'Fusion Cores Used',
            'Mysterious Stranger Visits',
        ];
        foreach ($expectedFo4 as $stat) {
            self::assertContains($stat, $names, "Missing expected FO4 stat: {$stat}");
        }

        $deadFnv = [
            'Caravan Games Won',
            'Caravan Games Lost',
            'Roulette Games Played',
            'Blackjack Games Played',
            'Slots Games Played',
            'Doctor Bags Used',
            'Paralyzing Punches',
            'Miss Fortunate Occurrences',
            'Pants Exploded',
        ];
        foreach ($deadFnv as $fnvStat) {
            self::assertNotContains($fnvStat, $names, "Dead FNV stat still present: {$fnvStat}");
        }

        // StoredStats::grouped works cleanly with the updated FO4 catalog
        $grouped = StoredStats::grouped([
            'Locations Discovered' => '42',
            'Synths Killed' => '7',
            'Workshops Unlocked' => '0',
        ]);
        self::assertIsArray($grouped);
        self::assertSame(42, $grouped['General']['Locations Discovered']);
        self::assertSame(7, $grouped['Combat']['Synths Killed']);
        self::assertSame(0, $grouped['Crafting']['Workshops Unlocked']);
        self::assertNull($grouped['Crime']['Murders']);
    }

    public function testProtocolV2Fo12FixturesMatchServerValidators(): void
    {
        $fixturesRoot = dirname(__DIR__, 3) . '/protocol/v2/fixtures';

        foreach (['context-power-armor-detail.json', 'context-power-armor-detail-vr.json'] as $file) {
            $doc = json_decode((string) file_get_contents("{$fixturesRoot}/valid/{$file}"), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue(PowerArmorDetail::isAllowedOn($doc), "Expected valid fixture {$file} to be allowed");
            self::assertSame($doc['payload']['power_armor_detail'], PowerArmorDetail::validate($doc['payload']['power_armor_detail']));
        }

        foreach ([
            'context-power-armor-detail-no-capability.json',
            'context-power-armor-detail-unknown-key.json',
            'context-power-armor-detail-invalid-percent.json',
            'context-power-armor-detail-duplicate-slot.json',
            'context-power-armor-detail-overlap-broken-damaged.json',
            'context-power-armor-detail-pieces-out-of-range.json',
        ] as $file) {
            $doc = json_decode((string) file_get_contents("{$fixturesRoot}/invalid/{$file}"), true, 512, JSON_THROW_ON_ERROR);
            $rejected = false;
            try {
                PowerArmorDetail::validate($doc['payload']['power_armor_detail'] ?? null);
                if (!PowerArmorDetail::isAllowedOn($doc)) $rejected = true;
            } catch (DomainException) {
                $rejected = true;
            }
            self::assertTrue($rejected, "Expected invalid fixture {$file} to be rejected");
        }

        foreach (['context-player-stats.json', 'context-player-stats-vr.json'] as $file) {
            $doc = json_decode((string) file_get_contents("{$fixturesRoot}/valid/{$file}"), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue(PlayerCareerStats::isAllowedOn($doc), "Expected valid fixture {$file} to be allowed");
            self::assertSame($doc['payload']['player_stats'], PlayerCareerStats::validate($doc['payload']['player_stats']));
        }

        foreach ([
            'context-player-stats-no-capability.json',
            'context-player-stats-unknown-key.json',
            'context-player-stats-unknown-counter.json',
            'context-player-stats-negative-counter.json',
        ] as $file) {
            $doc = json_decode((string) file_get_contents("{$fixturesRoot}/invalid/{$file}"), true, 512, JSON_THROW_ON_ERROR);
            $rejected = false;
            try {
                PlayerCareerStats::validate($doc['payload']['player_stats'] ?? null);
                if (!PlayerCareerStats::isAllowedOn($doc)) $rejected = true;
            } catch (DomainException) {
                $rejected = true;
            }
            self::assertTrue($rejected, "Expected invalid fixture {$file} to be rejected");
        }
    }
}

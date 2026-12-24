<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Synth\Core\DbManager\Dao\ConfigSettingDao;
use Synth\Managers\BglManager\BglEncounterAdmission;
use Synth\Managers\BglManager\BglEncounterBroker;
use Synth\Managers\BglManager\BglEncounterResolution;
use Synth\Managers\ConfigManager\ConfigManager;

final class BglEncounterAdmissionTest extends TestCase
{
    private const PLAYTHROUGH = 'pt-commonwealth-01';
    private const SESSION = 'sess-flat-01';
    private const GAMETS = 25_000_000;

    /** @return array<string, mixed> */
    private static function actor(array $overrides = []): array
    {
        return array_replace([
            'npc_form_id' => '0x0002F25E',
            'playthrough_id' => self::PLAYTHROUGH,
            'name' => 'Piper',
            'bgl_enabled' => true,
            'auto_actions' => true,
            'metadata' => [
                BglEncounterAdmission::KEY_PARTICIPATE => true,
                BglEncounterAdmission::KEY_INITIATE => true,
                BglEncounterAdmission::KEY_LETHAL => false,
                BglEncounterAdmission::KEY_LOOT => false,
            ],
            'dead' => false,
            'essential' => false,
            'protected' => false,
            'stats_known' => true,
            'encounter_state' => null,
            'in_party' => false,
            'schedule_phase' => null,
            'schedule_pending' => null,
            'inventory_gamets' => self::GAMETS - 100_000,
            'equipment_gamets' => self::GAMETS - 100_000,
            'stats_gamets' => self::GAMETS - 100_000,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private static function target(array $overrides = []): array
    {
        return self::actor(array_replace([
            'npc_form_id' => '0x0002F25F',
            'name' => 'Nick Valentine',
            'auto_actions' => false,
            'metadata' => [
                BglEncounterAdmission::KEY_PARTICIPATE => true,
            ],
        ], $overrides));
    }

    /** @return array<string, mixed> */
    private static function baseCase(string $step, ?array $actor = null, ?array $target = null, array $overrides = []): array
    {
        return array_replace([
            'step' => $step,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => self::GAMETS,
            'observed_gamets' => self::GAMETS - 50_000,
            'player_name' => 'Sole Survivor',
            'actor' => $actor ?? self::actor(),
            'target' => $target,
        ], $overrides);
    }

    public function testPreferencesDefaultOffAndRejectNonBooleanTrue(): void
    {
        $off = [
            'participate' => false,
            'initiate' => false,
            'lethal' => false,
            'loot' => false,
        ];
        self::assertSame($off, BglEncounterAdmission::preferences(null));
        self::assertSame($off, BglEncounterAdmission::preferences([]));
        self::assertSame($off, BglEncounterAdmission::preferences([
            BglEncounterAdmission::KEY_PARTICIPATE => 'true',
            BglEncounterAdmission::KEY_INITIATE => 1,
            BglEncounterAdmission::KEY_LETHAL => '1',
            BglEncounterAdmission::KEY_LOOT => null,
        ]));

        $allOn = BglEncounterAdmission::preferences([
            BglEncounterAdmission::KEY_PARTICIPATE => true,
            BglEncounterAdmission::KEY_INITIATE => true,
            BglEncounterAdmission::KEY_LETHAL => true,
            BglEncounterAdmission::KEY_LOOT => true,
        ]);
        self::assertSame(['participate' => true, 'initiate' => true, 'lethal' => true, 'loot' => true], $allOn);
    }

    public function testConfigManagerEnforcesNpcOnlyConsentAndNeverInherits(): void
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('fetchOne')->willReturn('true');
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $config = new ConfigManager(ConfigSettingDao::using($em));

        foreach (BglEncounterAdmission::PREFERENCE_KEYS as $key) {
            $def = $config->definition($key);
            self::assertNotNull($def, "Missing conf_schema definition for {$key}");
            self::assertFalse($def['default']);
            self::assertTrue($def['npc_only']);

            // Profile and global values must never be inherited.
            $explained = $config->explain($key, [$key => true], null);
            self::assertFalse($explained['value']);
            self::assertSame('default', $explained['source']);
            self::assertSame(['profile'], $explained['ignored']);

            // Explicit NPC true wins; clearing (null) returns false.
            $npcOn = $config->explain($key, [$key => false], [$key => true]);
            self::assertTrue($npcOn['value']);
            self::assertSame('npc', $npcOn['source']);

            $npcCleared = $config->explain($key, [$key => true], [$key => null]);
            self::assertFalse($npcCleared['value']);

            // Global setEditable and profile normaliseOverride refuse npc_only keys.
            try {
                $config->setEditable($key, true);
                self::fail("Expected setEditable to refuse npc_only key {$key}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            try {
                $config->normaliseOverride($key, true);
                self::fail("Expected normaliseOverride to refuse npc_only key {$key}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInitiationConsentGatesAndFalloutClockWindow(): void
    {
        $admission = new BglEncounterAdmission();

        // Happy path: both participate, initiator has auto_actions + initiate.
        $ok = $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(), self::target()));
        self::assertTrue($ok['admitted']);
        self::assertSame(BglEncounterAdmission::ADMITTED, $ok['reason']);
        self::assertFalse($ok['queued']);
        self::assertFalse($ok['executed']);

        // Missing auto_actions on initiator refuses initiation.
        $noDrive = $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(['auto_actions' => false]), self::target()));
        self::assertFalse($noDrive['admitted']);
        self::assertSame(BglEncounterAdmission::AUTO_ACTIONS_OFF, $noDrive['reason']);

        // Missing participate on target refuses initiation with subject='target'.
        $targetOff = $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(), self::target(['metadata' => []])));
        self::assertFalse($targetOff['admitted']);
        self::assertSame(BglEncounterAdmission::PARTICIPATE_OFF, $targetOff['reason']);
        self::assertSame('target', $targetOff['subject']);

        // Exact 6 Fallout 4 game hours (2,500,000 gamets) is admitted; 2,500,001 is stale.
        $atLimit = $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(), self::target(), [
            'observed_gamets' => self::GAMETS - BglEncounterAdmission::NEARBY_WINDOW_GAMETS,
        ]));
        self::assertTrue($atLimit['admitted']);

        $pastLimit = $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(), self::target(), [
            'observed_gamets' => self::GAMETS - BglEncounterAdmission::NEARBY_WINDOW_GAMETS - 1,
        ]));
        self::assertFalse($pastLimit['admitted']);
        self::assertSame(BglEncounterAdmission::STALE_NEARBY, $pastLimit['reason']);

        // Same actor, player, narrator, busy, party, dead, and runtime 0xFF forms are all refused.
        self::assertSame(BglEncounterAdmission::SAME_ACTOR, $admission->admit(self::baseCase(BglEncounterAdmission::INITIATE, self::actor(), self::actor()))['reason']);
        self::assertSame(BglEncounterAdmission::PLAYER, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['npc_form_id' => '0x00000014'])))['reason']);
        self::assertSame(BglEncounterAdmission::NARRATOR, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['npc_form_id' => null, 'name' => 'The Narrator'])))['reason']);
        self::assertSame(BglEncounterAdmission::INVALID_ACTOR, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['npc_form_id' => '0xFF001234'])))['reason']);
        self::assertSame(BglEncounterAdmission::BUSY, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['encounter_state' => 'resolving'])))['reason']);
        self::assertSame(BglEncounterAdmission::PARTY, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['in_party' => true])))['reason']);
        self::assertSame(BglEncounterAdmission::DEAD, $admission->admit(self::baseCase(BglEncounterAdmission::PARTICIPATE, self::actor(['dead' => true])))['reason']);
    }

    public function testLethalBelongsToVictimAndLootBelongsToWinner(): void
    {
        $admission = new BglEncounterAdmission();

        // Victim without BGL_ENCOUNTER_LETHAL is refused; with it (and non-essential/non-protected) is admitted.
        self::assertSame(BglEncounterAdmission::LETHAL_OFF, $admission->admit(self::baseCase(BglEncounterAdmission::LETHAL, self::actor()))['reason']);
        $victimOptedIn = self::actor(['metadata' => [
            BglEncounterAdmission::KEY_PARTICIPATE => true,
            BglEncounterAdmission::KEY_LETHAL => true,
        ]]);
        self::assertTrue($admission->admit(self::baseCase(BglEncounterAdmission::LETHAL, $victimOptedIn))['admitted']);
        self::assertSame(BglEncounterAdmission::ESSENTIAL, $admission->admit(self::baseCase(BglEncounterAdmission::LETHAL, array_replace($victimOptedIn, ['essential' => true])))['reason']);
        self::assertSame(BglEncounterAdmission::PROTECTED, $admission->admit(self::baseCase(BglEncounterAdmission::LETHAL, array_replace($victimOptedIn, ['protected' => true])))['reason']);

        // Winner without BGL_ENCOUNTER_LOOT is refused; with it is admitted.
        self::assertSame(BglEncounterAdmission::LOOT_OFF, $admission->admit(self::baseCase(BglEncounterAdmission::LOOT, self::actor()))['reason']);
        $winnerOptedIn = self::actor(['metadata' => [BglEncounterAdmission::KEY_LOOT => true]]);
        self::assertTrue($admission->admit(self::baseCase(BglEncounterAdmission::LOOT, $winnerOptedIn))['admitted']);
    }

    public function testObservedInitiationBindsLiveProximitySample(): void
    {
        $admission = new BglEncounterAdmission();
        $observation = [
            'state' => BglEncounterBroker::ACCEPTED,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'request_id' => '11111111-1111-4111-8111-111111111111',
            'gamets' => self::GAMETS,
            'actors' => [
                [
                    'plugin' => 'Fallout4.esm', 'refid' => '0002F25E', 'status' => BglEncounterBroker::STATUS_OBSERVED,
                    'rid' => '0x0002F25E', 'is_dead' => false, 'is_essential' => false, 'is_protected' => false,
                    'in_party' => false, 'anchor_distance' => 0.0, 'inventory' => ['items' => [], 'truncated' => false, 'caps' => 50], 'equipment' => [],
                ],
                [
                    'plugin' => 'Fallout4.esm', 'refid' => '0002F25F', 'status' => BglEncounterBroker::STATUS_OBSERVED,
                    'rid' => '0x0002F25F', 'is_dead' => false, 'is_essential' => false, 'is_protected' => false,
                    'in_party' => false, 'anchor_distance' => 380.5, 'inventory' => ['items' => [], 'truncated' => false, 'caps' => 25], 'equipment' => [],
                ],
            ],
        ];
        $case = self::baseCase(BglEncounterAdmission::INITIATE, self::actor(['stats_known' => false]), self::target(['stats_known' => false]));
        self::assertTrue($admission->admitObservedInitiation($case, $observation)['admitted']);

        // Too far away (> 4096 units) is refused.
        $tooFar = $observation;
        $tooFar['actors'][1]['anchor_distance'] = 4096.5;
        $refused = $admission->admitObservedInitiation($case, $tooFar);
        self::assertFalse($refused['admitted']);
        self::assertSame(BglEncounterAdmission::PROXIMITY_UNKNOWN, $refused['reason']);
    }

    public function testResolutionDowngradesUnauthorizedDeathAndFiltersLoot(): void
    {
        self::assertStringContainsString('Fallout 4', BglEncounterResolution::combatSystemPrompt());
        self::assertStringContainsString('Wasteland', BglEncounterResolution::combatSystemPrompt());

        $roster = [
            [
                'npc_form_id' => '0x0002F25E', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'Piper',
                'allows_lethal' => false, 'stats' => ['is_essential' => false, 'is_protected' => false],
            ],
            [
                'npc_form_id' => '0x0002F25F', 'npc_plugin' => 'Fallout4.esm', 'npc_name' => 'Nick',
                'allows_lethal' => false, 'stats' => ['is_essential' => false, 'is_protected' => false],
            ],
        ];
        $proposal = [
            'result' => 'victory',
            'winning_side' => 'aggressor',
            'narrative' => 'Piper forced Nick down in the alley.',
            'participants' => [
                ['refid' => '0x0002F25E', 'side' => 'aggressor', 'outcome' => 'minor_wound'],
                ['refid' => '0x0002F25F', 'side' => 'defender', 'outcome' => 'dead'],
            ],
        ];

        // Victim lacks allows_lethal => automatically downgraded to incapacitated.
        $normalized = BglEncounterResolution::normalizeCombat($proposal, $roster, '0x0002F25E', '0x0002F25F');
        self::assertNotNull($normalized);
        self::assertSame('incapacitated', $normalized['participants']['0x0002F25F']['outcome']);

        // Victim allows lethal and is not essential/protected => dead kept.
        $roster[1]['allows_lethal'] = true;
        $lethal = BglEncounterResolution::normalizeCombat($proposal, $roster, '0x0002F25E', '0x0002F25F');
        self::assertNotNull($lethal);
        self::assertSame('dead', $lethal['participants']['0x0002F25F']['outcome']);

        // Eligible loot filters out Caps (0000000F), worn items, and quest items.
        $observedTarget = [
            'status' => BglEncounterBroker::STATUS_OBSERVED,
            'inventory' => [
                'caps' => 40,
                'truncated' => false,
                'items' => [
                    ['plugin' => 'Fallout4.esm', 'base_id' => '0000000F', 'name' => 'Bottlecap', 'count' => 40, 'equipped' => false, 'is_quest_item' => false],
                    ['plugin' => 'Fallout4.esm', 'base_id' => '00023736', 'name' => 'Stimpak', 'count' => 3, 'equipped' => false, 'is_quest_item' => false],
                    ['plugin' => 'Fallout4.esm', 'base_id' => '00048220', 'name' => 'Trench Coat', 'count' => 1, 'equipped' => true, 'is_quest_item' => false],
                    ['plugin' => 'Fallout4.esm', 'base_id' => '00055555', 'name' => 'Case File', 'count' => 1, 'equipped' => false, 'is_quest_item' => true],
                ],
            ],
            'equipment' => [
                ['plugin' => 'Fallout4.esm', 'base_id' => '00048220', 'count' => 1],
            ],
        ];
        $eligible = BglEncounterResolution::eligibleObservedLoot($observedTarget);
        self::assertNotNull($eligible);
        self::assertSame(['fallout4.esm:00023736'], array_keys($eligible));

        $loot = BglEncounterResolution::normalizeLoot([
            'id' => 'enc-1',
            'winning_side' => 'aggressor',
            'participants' => [
                ['npc_form_id' => '0x0002F25E', 'side' => 'aggressor', 'outcome' => 'minor_wound', 'allows_loot' => true],
                ['npc_form_id' => '0x0002F25F', 'side' => 'defender', 'outcome' => 'incapacitated', 'allows_loot' => false, 'observation' => $observedTarget],
            ],
        ], [
            'encounter_id' => 'enc-1',
            'transfers' => [
                ['source_refid' => '0x0002F25F', 'recipient_refid' => '0x0002F25E', 'itemid' => 'Fallout4.esm:00023736', 'count' => 2],
            ],
        ]);
        self::assertNotNull($loot);
        self::assertCount(1, $loot['requests']);
        self::assertSame(2, $loot['requests'][0]['count']);
        self::assertSame('00023736', $loot['requests'][0]['item_base_id']);
    }

    public function testNativeProfileEditorCatalogExcludesNpcOnlyEncounterConsentKeys(): void
    {
        if (!function_exists('synthPrettySettingLabel')) {
            require_once dirname(__DIR__, 2) . '/lib/web_settings_helpers.php';
        }
        $conn = $this->createStub(Connection::class);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        ConfigManager::inject(new ConfigManager(ConfigSettingDao::using($em)));
        try {
            $catalog = (new \ReflectionMethod(\Synth\Managers\ConfigManager\NativeProfileEditor::class, 'catalog'))->invoke(null);
            foreach (BglEncounterAdmission::PREFERENCE_KEYS as $key) {
                self::assertArrayNotHasKey($key, $catalog, "NativeProfileEditor::catalog() must exclude npc_only key {$key}.");
            }
            self::assertNotEmpty($catalog);
        } finally {
            ConfigManager::reset();
        }
    }
}

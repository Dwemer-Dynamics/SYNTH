<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Managers\ActionsManager\InteractRecipe;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\InteractManager\InteractCompositionEditor;
use Synth\Managers\InteractManager\InteractCompositions;
use Synth\Managers\InteractManager\InteractEffects;

final class WaveP9InteractEffectsTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            private bool $inTx = false;

            public function isTransactionIdle(): bool
            {
                return !$this->inTx;
            }

            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                $this->inTx = true;
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                } finally {
                    $this->inTx = false;
                }
            }
        };
        \Synth\Bootstrap::set('db', $db);
        \Synth\Core\DbManager\Database::reset();
        \Synth\Core\DbManager\Database::boot($db);
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        \Synth\Core\DbManager\Database::reset();
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testAll35Fallout4EffectsRegisteredAndSkyrimOnlyMagicOmitted(): void
    {
        $expected = [
            // Restorative / Survival
            'heal' => [1, 100, false],
            'restore_limbs' => [1, 100, false],
            'restore_ap' => [1, 100, false],
            'cure_rads' => [1, 100, false],
            'add_rads' => [1, 100, false],
            'neutralize_poison' => [0, 0, true],
            'extinguish' => [0, 0, true],
            // Damage / Elemental / Combat
            'injure' => [1, 100, false],
            'poison' => [1, 10, false],
            'burning' => [1, 10, false],
            'shock' => [1, 10, false],
            'frost' => [1, 10, false],
            'drain_ap' => [1, 10, false],
            'absorb_health' => [1, 10, false],
            'absorb_ap' => [1, 10, false],
            'stagger' => [0, 1, false],
            'knockdown' => [1, 1, true],
            'paralysis' => [1, 1, true],
            'release_paralysis' => [0, 0, true],
            'kill' => [0, 0, true],
            // Buffs / Debuffs
            'slow' => [1, 50, false],
            'haste' => [1, 50, false],
            'fortify_armor' => [1, 100, false],
            'weaken_armor' => [1, 100, false],
            'fortify_weapon' => [1, 50, false],
            'weaken_weapon' => [1, 50, false],
            // AI / Behavioral / Social
            'calm' => [1, 100, false],
            'fear' => [1, 100, false],
            'frenzy' => [1, 100, false],
            // Equipment / Physical
            'disarm' => [0, 1, true],
            'unequip' => [1, 100, true],
            'push' => [1, 10, false],
            'rotate' => [-180, 180, false],
            'move' => [1, 256, false],
            'observe' => [0, 0, true],
        ];

        self::assertSame(array_keys($expected), InteractEffects::names());
        self::assertCount(35, InteractEffects::all());

        foreach ($expected as $name => [$min, $max, $whole]) {
            self::assertSame('registered', InteractEffects::status($name));
            $def = InteractEffects::definition($name);
            self::assertNotNull($def, "Missing definition for {$name}");
            self::assertSame($name, $def['name']);
            self::assertSame($min, $def['min']);
            self::assertSame($max, $def['max']);
            self::assertSame($whole, $def['whole']);
            self::assertSame('living', $def['target']);
            self::assertTrue($def['alive']);
            self::assertTrue(InteractEffects::allowsTarget($name, 'living'));
            self::assertFalse(InteractEffects::allowsTarget($name, 'object'));
            self::assertFalse(InteractEffects::allowsTarget($name, 'bogus'));
            self::assertContains($def['category'], InteractEffects::CATEGORIES);
            self::assertContains($def['evidence'], InteractEffects::EVIDENCE_KINDS);
            self::assertNotSame('', trim(sprintf($def['about'], $min)));
        }

        $omittedSkyrimEffects = [
            'soul_trap',
            'reanimate',
            'banish',
            'turn_undead',
            'ethereal',
            'restore_magicka',
            'drain_magicka',
            'absorb_magicka',
            'cast_selected_magic',
            'magic',
            'dispel',
        ];
        foreach ($omittedSkyrimEffects as $skyrimOnly) {
            self::assertSame('unknown', InteractEffects::status($skyrimOnly));
            self::assertNull(InteractEffects::definition($skyrimOnly));
            self::assertFalse(InteractEffects::allowsTarget($skyrimOnly, 'living'));
        }
    }

    public function testBoundsValidationAndCanonicalNumberAcrossAllEffects(): void
    {
        self::assertSame(25, InteractEffects::canonicalNumber(25.0));
        self::assertSame(0, InteractEffects::canonicalNumber(-0.0));
        self::assertSame(-90, InteractEffects::canonicalNumber(-90.0));
        self::assertSame(12.5, InteractEffects::canonicalNumber(12.5));
        self::assertSame(1000000, InteractEffects::canonicalNumber(1000000.0));
        self::assertSame(1000001.0, InteractEffects::canonicalNumber(1000001.0));

        // Plausible change checks for rising and lowering actor value effects.
        self::assertTrue(InteractEffects::plausibleChange('heal', 40, 65, 25));
        self::assertTrue(InteractEffects::plausibleChange('heal', 40, 65.04, 25));
        self::assertFalse(InteractEffects::plausibleChange('heal', 40, 66, 25));
        self::assertFalse(InteractEffects::plausibleChange('heal', 40, 40, 25));
        self::assertTrue(InteractEffects::plausibleChange('cure_rads', 120, 70, 50));
        self::assertFalse(InteractEffects::plausibleChange('cure_rads', 120, 130, 50));
        self::assertTrue(InteractEffects::plausibleChange('injure', 80, 65, 15));
        self::assertFalse(InteractEffects::plausibleChange('injure', 80, 95, 15));

        foreach (InteractEffects::all() as $name => $def) {
            $min = $def['min'];
            $max = $def['max'];

            // Minimum and maximum bounds validate cleanly.
            $validMin = $this->validateSingleStep($name, $min);
            self::assertIsArray($validMin, "Expected min {$min} valid for {$name}");
            self::assertSame(InteractEffects::canonicalNumber($min), $validMin['steps'][0]['value']);

            $validMax = $this->validateSingleStep($name, $max);
            self::assertIsArray($validMax, "Expected max {$max} valid for {$name}");

            // Below minimum and above maximum are refused with value_range.
            self::assertSame('value_range', $this->validateSingleStep($name, $min - 1));
            self::assertSame('value_range', $this->validateSingleStep($name, $max + 1));
            self::assertSame('value_range', $this->validateSingleStep($name, NAN));
            self::assertSame('value_range', $this->validateSingleStep($name, INF));

            // Whole-number enforcement vs fractional support.
            if ($max > $min) {
                $midFloat = $min + 0.5;
                if ($def['whole']) {
                    self::assertSame('whole_required', $this->validateSingleStep($name, $midFloat));
                } else {
                    $validMid = $this->validateSingleStep($name, $midFloat);
                    self::assertIsArray($validMid, "Expected fractional {$midFloat} valid for {$name}");
                    self::assertSame($midFloat, $validMid['steps'][0]['value']);
                }
            }
        }

        // Negative rotation works cleanly.
        $rot = $this->validateSingleStep('rotate', -90.0);
        self::assertIsArray($rot);
        self::assertSame(-90, $rot['steps'][0]['value']);
        self::assertSame('value_range', $this->validateSingleStep('rotate', -181));
        self::assertSame('value_range', $this->validateSingleStep('rotate', 181));
    }

    public function testEditorAndRecipeAcceptExpandedFallout4EffectsAgainstLivePostgres(): void
    {
        $db = \Synth\Bootstrap::db();

        // Stock Fallout 4 compositions are admitted out of the box.
        $admitted = InteractCompositions::admitted($db);
        $ids = array_column($admitted, 'id');
        self::assertContains('synth:mend', $ids);
        self::assertContains('synth:splint', $ids);
        self::assertContains('synth:radaway', $ids);

        $choices = InteractRecipe::choices($db);
        self::assertStringContainsString('Mend (restores 25 Health, mends crippled limbs by 25)', $choices);
        self::assertStringContainsString('Splint (mends crippled limbs by 60)', $choices);
        self::assertStringContainsString('RadAway (removes 50 Rads)', $choices);

        // Editor GET list returns all stock compositions.
        $listPath = InteractCompositionEditor::readPath([]);
        self::assertNotNull($listPath);
        $listAnswer = InteractCompositionEditor::answer($listPath, null);
        self::assertSame(200, $listAnswer['status']);
        self::assertGreaterThanOrEqual(3, count($listAnswer['body']['compositions']));

        // Editor PUT on synth:mend using diverse ported Fallout 4 effects (cure_rads, restore_ap, fortify_armor, observe, rotate).
        $mendPath = InteractCompositionEditor::readPath(['synth:mend']);
        self::assertNotNull($mendPath);
        $putBody = json_encode([
            'expected_revision' => 0,
            'set' => [
                'label' => 'Field Triage',
                'steps' => [
                    [
                        'effect' => 'cure_rads',
                        'value' => 40.0,
                        'requires' => [],
                        'narration' => 'Radiation clears from their system.',
                        'failure_narration' => 'The rads linger.',
                    ],
                    [
                        'effect' => 'restore_ap',
                        'value' => 30,
                        'requires' => [],
                        'narration' => 'They catch their breath.',
                        'failure_narration' => 'They stay winded.',
                    ],
                    [
                        'effect' => 'fortify_armor',
                        'value' => 25,
                        'requires' => [],
                        'narration' => 'Their armor straps tighten.',
                        'failure_narration' => 'The straps slip loose.',
                    ],
                    [
                        'effect' => 'rotate',
                        'value' => -45.0,
                        'requires' => [],
                        'narration' => 'They turn slightly toward you.',
                        'failure_narration' => 'They hold their stance.',
                    ],
                    [
                        'effect' => 'observe',
                        'value' => 0,
                        'requires' => [0],
                        'narration' => 'You inspect the dressing.',
                        'failure_narration' => 'You cannot get a clear look.',
                    ],
                ],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);

        $changes = InteractCompositionEditor::readBody($putBody, $mendPath);
        $putAnswer = InteractCompositionEditor::answer($mendPath, $changes);
        self::assertSame(200, $putAnswer['status'], json_encode($putAnswer));
        self::assertTrue($putAnswer['body']['changed']);
        self::assertSame(1, $putAnswer['body']['composition']['revision']);
        self::assertSame(65537, $putAnswer['body']['composition']['effective_rev']);
        self::assertSame(40, $putAnswer['body']['composition']['effective']['steps'][0]['value']);
        self::assertSame(-45, $putAnswer['body']['composition']['effective']['steps'][3]['value']);
        self::assertSame(0, $putAnswer['body']['composition']['effective']['steps'][4]['value']);

        // InteractRecipe::wireArguments and choices reflect the saved expanded Fallout 4 effects.
        $wire = InteractRecipe::wireArguments($db, 'Field Triage');
        self::assertNotNull($wire);
        self::assertSame('synth:mend', $wire['recipe']);
        self::assertSame(65537, $wire['revision']);
        self::assertCount(5, $wire['steps']);
        self::assertSame('cure_rads', $wire['steps'][0]['effect']);
        self::assertSame('observe', $wire['steps'][4]['effect']);

        $updatedChoices = InteractRecipe::choices($db);
        self::assertStringContainsString('Field Triage (removes 40 Rads, restores 30 Action Points, boosts Damage Resistance by 25, turns the target by -45 degrees, observes the target)', $updatedChoices);

        // InteractRecipe::boundResultDetail narrates all 5 step outcomes cleanly.
        $detail = InteractRecipe::boundResultDetail(
            $db,
            ['payload' => ['result' => ['detail' => 'recipe:applied,applied,refused,applied,applied']]],
            ['actor_name' => 'Piper', 'arguments' => $wire]
        );
        self::assertSame(
            'Field Triage on Piper: Radiation clears from their system. They catch their breath. They turn slightly toward you. You inspect the dressing.',
            $detail
        );

        // Skyrim-only effect is refused by the editor with 409 unknown_effect.
        $skyrimBody = json_encode([
            'expected_revision' => 1,
            'set' => [
                'steps' => [[
                    'effect' => 'soul_trap',
                    'value' => 1,
                    'requires' => [],
                    'narration' => 'Invalid.',
                    'failure_narration' => 'Invalid.',
                ]],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);
        $skyrimAnswer = InteractCompositionEditor::answer($mendPath, InteractCompositionEditor::readBody($skyrimBody, $mendPath));
        self::assertSame(409, $skyrimAnswer['status']);
        self::assertSame('unknown_effect', $skyrimAnswer['body']['detail'] ?? null);

        // Whole-only effect (unequip) rejects fractional value with 409 whole_required.
        $fracBody = json_encode([
            'expected_revision' => 1,
            'set' => [
                'steps' => [[
                    'effect' => 'unequip',
                    'value' => 30.5,
                    'requires' => [],
                    'narration' => 'Gear comes off.',
                    'failure_narration' => 'Gear stays on.',
                ]],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);
        $fracAnswer = InteractCompositionEditor::answer($mendPath, InteractCompositionEditor::readBody($fracBody, $mendPath));
        self::assertSame(409, $fracAnswer['status']);
        self::assertSame('whole_required', $fracAnswer['body']['detail'] ?? null);

        // Out-of-bounds value for combat effect (burning max 10) is refused with 409 value_range.
        $rangeBody = json_encode([
            'expected_revision' => 1,
            'set' => [
                'steps' => [[
                    'effect' => 'burning',
                    'value' => 25,
                    'requires' => [],
                    'narration' => 'Flames catch.',
                    'failure_narration' => 'No spark.',
                ]],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);
        $rangeAnswer = InteractCompositionEditor::answer($mendPath, InteractCompositionEditor::readBody($rangeBody, $mendPath));
        self::assertSame(409, $rangeAnswer['status']);
        self::assertSame('value_range', $rangeAnswer['body']['detail'] ?? null);

        // Reset restores stock synth:mend and advances revision cleanly.
        $resetPath = InteractCompositionEditor::readPath(['synth:mend', 'reset']);
        self::assertNotNull($resetPath);
        $resetBody = json_encode(['expected_revision' => 1], JSON_THROW_ON_ERROR);
        $resetAnswer = InteractCompositionEditor::answer($resetPath, InteractCompositionEditor::readBody($resetBody, $resetPath));
        self::assertSame(200, $resetAnswer['status']);
        self::assertSame(2, $resetAnswer['body']['composition']['revision']);
        self::assertSame('Mend', $resetAnswer['body']['composition']['effective']['label']);
    }

    public function testStepFieldsDurationDirectionAxisRoundTripAndValidation(): void
    {
        $db = \Synth\Bootstrap::db();

        self::assertSame(
            ['effect', 'value', 'requires', 'narration', 'failure_narration', 'duration', 'direction', 'axis'],
            InteractCompositions::STEP_FIELDS
        );
        self::assertSame(['', 'toward', 'away', 'up', 'left', 'right', 'forward', 'back', 'down'], InteractEffects::DIRECTIONS);
        self::assertSame(['', 'x', 'y', 'z'], InteractEffects::AXES);

        // Verify timed / directional / axial metadata across all 35 Fallout 4 effects.
        $expectedTimed = [
            'poison', 'burning', 'shock', 'frost', 'drain_ap', 'absorb_health', 'absorb_ap', 'paralysis',
            'slow', 'haste', 'fortify_armor', 'weaken_armor', 'fortify_weapon', 'weaken_weapon',
            'calm', 'fear', 'frenzy',
        ];
        foreach (InteractEffects::all() as $name => $def) {
            self::assertSame(in_array($name, $expectedTimed, true), $def['timed'], "timed mismatch for {$name}");
            self::assertSame(in_array($name, ['push', 'move'], true), $def['directional'], "directional mismatch for {$name}");
            self::assertSame($name === 'rotate', $def['axial'], "axial mismatch for {$name}");

            if ($def['timed']) {
                $ok = $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => 15]);
                self::assertIsArray($ok, "Expected duration=15 valid for {$name}");
                self::assertSame(15, $ok['steps'][0]['duration']);
                self::assertSame('invalid_duration', $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => 61]));
                self::assertSame('invalid_duration', $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => -1]));
                self::assertSame('invalid_duration', $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => 1.5]));
            } else {
                self::assertSame('invalid_duration', $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => 10]));
                $zero = $this->validateSingleStepWithExtras($name, $def['min'], ['duration' => 0]);
                self::assertIsArray($zero);
                self::assertSame(0, $zero['steps'][0]['duration']);
            }

            if ($def['directional']) {
                foreach (InteractEffects::DIRECTIONS as $dir) {
                    $ok = $this->validateSingleStepWithExtras($name, $def['min'], ['direction' => $dir]);
                    self::assertIsArray($ok, "Expected direction '{$dir}' valid for {$name}");
                    self::assertSame($dir, $ok['steps'][0]['direction']);
                }
                self::assertSame('invalid_direction', $this->validateSingleStepWithExtras($name, $def['min'], ['direction' => 'north']));
                self::assertSame('invalid_direction', $this->validateSingleStepWithExtras($name, $def['min'], ['direction' => 123]));
            } else {
                self::assertSame('invalid_direction', $this->validateSingleStepWithExtras($name, $def['min'], ['direction' => 'left']));
            }

            if ($def['axial']) {
                foreach (InteractEffects::AXES as $axis) {
                    $ok = $this->validateSingleStepWithExtras($name, $def['min'], ['axis' => $axis]);
                    self::assertIsArray($ok, "Expected axis '{$axis}' valid for {$name}");
                    self::assertSame($axis, $ok['steps'][0]['axis']);
                }
                self::assertSame('invalid_axis', $this->validateSingleStepWithExtras($name, $def['min'], ['axis' => 'w']));
                self::assertSame('invalid_axis', $this->validateSingleStepWithExtras($name, $def['min'], ['axis' => 42]));
            } else {
                self::assertSame('invalid_axis', $this->validateSingleStepWithExtras($name, $def['min'], ['axis' => 'z']));
            }
        }

        // Round-trip duration, direction, and axis through InteractCompositionEditor & InteractRecipe::wireArguments().
        $splintPath = InteractCompositionEditor::readPath(['synth:splint']);
        self::assertNotNull($splintPath);
        $putBody = json_encode([
            'expected_revision' => 0,
            'set' => [
                'label' => 'Tactical Control',
                'steps' => [
                    [
                        'effect' => 'poison',
                        'value' => 4,
                        'requires' => [],
                        'duration' => 20,
                        'narration' => 'Venom courses through their veins.',
                        'failure_narration' => 'They shrug off the toxin.',
                    ],
                    [
                        'effect' => 'push',
                        'value' => 5,
                        'requires' => [],
                        'direction' => 'away',
                        'narration' => 'They stumble backward.',
                        'failure_narration' => 'They hold their ground.',
                    ],
                    [
                        'effect' => 'rotate',
                        'value' => 90,
                        'requires' => [1],
                        'axis' => 'z',
                        'narration' => 'They spin sideways.',
                        'failure_narration' => 'They stay facing you.',
                    ],
                    [
                        'effect' => 'move',
                        'value' => 48,
                        'requires' => [],
                        'direction' => 'left',
                        'narration' => 'They sidestep left.',
                        'failure_narration' => 'They stay put.',
                    ],
                    [
                        'effect' => 'heal',
                        'value' => 10,
                        'requires' => [],
                        'narration' => 'A bandage staunches the cut.',
                        'failure_narration' => 'The bandage slips.',
                    ],
                ],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);
        $putAnswer = InteractCompositionEditor::answer($splintPath, InteractCompositionEditor::readBody($putBody, $splintPath));
        self::assertSame(200, $putAnswer['status'], json_encode($putAnswer));

        $wire = InteractRecipe::wireArguments($db, 'Tactical Control');
        self::assertNotNull($wire);
        self::assertSame('synth:splint', $wire['recipe']);
        self::assertCount(5, $wire['steps']);
        self::assertSame(20, $wire['steps'][0]['duration'] ?? null);
        self::assertArrayNotHasKey('direction', $wire['steps'][0]);
        self::assertArrayNotHasKey('axis', $wire['steps'][0]);
        self::assertSame('away', $wire['steps'][1]['direction'] ?? null);
        self::assertArrayNotHasKey('duration', $wire['steps'][1]);
        self::assertSame('z', $wire['steps'][2]['axis'] ?? null);
        self::assertSame('left', $wire['steps'][3]['direction'] ?? null);
        self::assertArrayNotHasKey('duration', $wire['steps'][4]);
        self::assertArrayNotHasKey('direction', $wire['steps'][4]);
        self::assertArrayNotHasKey('axis', $wire['steps'][4]);

        // Editor refuses invalid duration / direction / axis with HTTP 409 and specific detail code.
        foreach ([
            ['heal', 10, ['duration' => 10], 'invalid_duration'],
            ['push', 3, ['direction' => 'north'], 'invalid_direction'],
            ['rotate', 45, ['axis' => 'w'], 'invalid_axis'],
        ] as [$eff, $val, $extra, $expectedCode]) {
            $badBody = json_encode([
                'expected_revision' => 1,
                'set' => [
                    'steps' => [array_merge([
                        'effect' => $eff,
                        'value' => $val,
                        'requires' => [],
                        'narration' => 'Attempted.',
                        'failure_narration' => 'Failed.',
                    ], $extra)],
                ],
                'clear' => [],
            ], JSON_THROW_ON_ERROR);
            $badAnswer = InteractCompositionEditor::answer($splintPath, InteractCompositionEditor::readBody($badBody, $splintPath));
            self::assertSame(409, $badAnswer['status']);
            self::assertSame($expectedCode, $badAnswer['body']['detail'] ?? null);
        }
    }

    public function testRuntimeContextDaoAllowsFallout4BookMiscKeymFormTypes(): void
    {
        self::assertSame(['29', '30', '35', '43', '44', '47', '48'], RuntimeContextDao::INTERACT_TRANSFER_FORM_TYPES);

        $db = \Synth\Bootstrap::db();
        $sessionId = 'sess-p10-fo4-types-' . bin2hex(random_bytes(4));
        $playthroughId = 'pt-p10-fo4-types-' . bin2hex(random_bytes(4));
        $requestId = 'req-p10-ctx-' . bin2hex(random_bytes(4));
        $turnId = 'turn-p10-ctx-' . bin2hex(random_bytes(4));
        $caps = [
            'control.menu', 'menu.profile_scene.v1',
            'action.inventory_observation', 'dialogue.turn_ownership',
            'action.transfer_inventory', 'action.give_item_to',
            'action.open_inventory', 'action.gift_menu_inventory',
            'action.check_inventory', 'action.player_item_inventory',
            'action.take_item_from_player',
        ];
        $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthroughId];
        $target = ['form_id' => '0x0001A4D7', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthroughId];
        $inventory = [
            ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 48, 'display_name' => 'Stimpak', 'count' => 2, 'equipped' => false],
            ['form_id' => '0x0001F66A', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 35, 'display_name' => 'Desk Fan', 'count' => 1, 'equipped' => false],
            ['form_id' => '0x0016969B', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 30, 'display_name' => 'Grognak the Barbarian', 'count' => 1, 'equipped' => false],
            ['form_id' => '0x0005E1F2', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 47, 'display_name' => 'Vault 111 Key', 'count' => 1, 'equipped' => false],
            ['form_id' => '0x00033333', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 31, 'display_name' => 'Container Dummy', 'count' => 1, 'equipped' => false],
        ];
        $contextPayload = [
            'playthrough_id' => $playthroughId,
            'snapshot_sequence' => 1,
            'player' => $player,
            'target' => $target,
            'actor_states' => [
                ['actor' => $player, 'inventory_observation' => 'complete', 'inventory' => $inventory],
                ['actor' => $target, 'teammate' => true, 'inventory_observation' => 'complete', 'inventory' => []],
            ],
        ];
        $canonicalEvent = [
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'context',
            'session_id' => $sessionId,
            'request_id' => $requestId,
            'generation' => 1,
            'turn_id' => $turnId,
            'payload' => $contextPayload,
        ];
        $eventSha = hash('sha256', json_encode($canonicalEvent, JSON_THROW_ON_ERROR));

        $em = \Synth\Core\DbManager\Database::getEntityManager();
        $conn = $em->getConnection();
        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Nate') RETURNING id",
            [$playthroughId]
        );
        $targetId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x0001A4D7', 'Fallout4.esm', 'Preston') RETURNING id",
            [$playthroughId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, game, runtime_variant, runtime_version, client_version, active_generation, playthrough_id, state, capabilities)
             VALUES (?, 'fo4', 'flat', '1.11.240.0', '1.0.0', 1, ?, 'active', ?::jsonb)",
            [$sessionId, $playthroughId, json_encode($caps, JSON_THROW_ON_ERROR)]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, 1, ?, ?, 'context', ?, 'complete')",
            [$sessionId, $requestId, $turnId, $eventSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, 1, ?, ?, 'context', ?, ?::jsonb)",
            [$sessionId, $requestId, $turnId, $eventSha, json_encode($canonicalEvent, JSON_THROW_ON_ERROR)]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, audience_identity_ids, context_payload, history_event_id)
             VALUES (?, 1, 1, ?, ?, ?, '[]'::jsonb, ?::jsonb, 1)",
            [$sessionId, $playthroughId, $playerId, $targetId, json_encode($contextPayload, JSON_THROW_ON_ERROR)]
        );

        $dao = RuntimeContextDao::using($em);
        $baseReq = [
            'session_id' => $sessionId,
            'generation' => 1,
            'playthrough_id' => $playthroughId,
            'context_request_id' => $requestId,
            'context_sequence' => 1,
            'form_id' => '0x0001A4D7',
            'origin_plugin' => 'Fallout4.esm',
            'plugin' => 'Fallout4.esm',
            'quantity' => 1,
            'recipient_teammate' => true,
        ];

        // FO4 BOOK (30), MISC (35), KEYM (47), and ALCH (48) are admitted for interact.compare.v1.
        foreach (['0x0016969B' => 1, '0x0001F66A' => 1, '0x0005E1F2' => 1, '0x00023736' => 2] as $itemFormId => $qty) {
            $ok = $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.compare.v1', 'item' => $itemFormId, 'quantity' => $qty]), exchange: true);
            self::assertTrue($ok, "Expected FO4 item {$itemFormId} admitted for interact.compare.v1");
        }

        // Non-transferable form_type 31 (CONT) is rejected.
        $denied = $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.compare.v1', 'item' => '0x00033333', 'quantity' => 1]), exchange: true);
        self::assertFalse($denied, 'Non-transferable form_type 31 (CONT) must be rejected');

        // Also verify interact.give.v1 admits BOOK (30), MISC (35), KEYM (47) when TakeItemFromPlayer is active.
        $conn->executeStatement(
            "UPDATE public.core_action SET is_activated = true, game_function = true, available_to_followers = true
             WHERE code_name = 'TakeItemFromPlayer'"
        );
        foreach (['0x0016969B', '0x0001F66A', '0x0005E1F2'] as $itemFormId) {
            $giveOk = $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.give.v1', 'item' => $itemFormId, 'quantity' => 1]), exchange: true);
            self::assertTrue($giveOk, "Expected FO4 item {$itemFormId} admitted for interact.give.v1");
        }
    }

    /**
     * @return array<string, mixed>|string
     */
    private function validateSingleStep(string $effect, int|float $value): array|string
    {
        return $this->validateSingleStepWithExtras($effect, $value, []);
    }

    /**
     * @param array<string, mixed> $extras
     * @return array<string, mixed>|string
     */
    private function validateSingleStepWithExtras(string $effect, int|float $value, array $extras): array|string
    {
        return InteractCompositions::validate([
            'id' => 'synth:test_effect',
            'rev' => 1,
            'label' => 'Test Effect',
            'target' => 'living',
            'failure_narration' => 'Nothing happens.',
            'steps' => [
                array_merge([
                    'effect' => $effect,
                    'value' => $value,
                    'requires' => [],
                    'alive' => true,
                    'narration' => 'The effect takes hold.',
                    'failure_narration' => 'The effect fails.',
                ], $extras),
            ],
        ]);
    }
}

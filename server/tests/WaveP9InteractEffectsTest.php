<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Managers\ActionsManager\InteractRecipe;
use Synth\Managers\ActionsManager\PlayerExchange;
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

    public function testThreeFallout4RestorativeRecipeEffectsRegisteredAndOthersRejected(): void
    {
        $expected = [
            'heal' => [1, 100, false],
            'restore_limbs' => [1, 100, false],
            'cure_rads' => [1, 100, false],
        ];

        self::assertSame(array_keys($expected), InteractEffects::names());
        self::assertCount(3, InteractEffects::names());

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
            self::assertTrue(InteractEffects::composable($name));
            self::assertTrue(InteractEffects::allowsTarget($name, 'living'));
            self::assertFalse(InteractEffects::allowsTarget($name, 'object'));
            self::assertFalse(InteractEffects::allowsTarget($name, 'bogus'));
            self::assertContains($def['evidence'], InteractEffects::EVIDENCE_KINDS);
            self::assertNotSame('', trim(sprintf($def['about'], $min)));
        }

        // Non-restorative effects stay out of recipes until InteractPlanner / InteractRuns is ported (C-14).
        $nonRecipeEffects = [
            'restore_ap', 'add_rads', 'neutralize_poison', 'extinguish',
            'injure', 'poison', 'burning', 'shock', 'frost', 'drain_ap',
            'absorb_health', 'absorb_ap', 'stagger', 'knockdown', 'paralysis',
            'release_paralysis', 'kill', 'slow', 'haste', 'fortify_armor',
            'weaken_armor', 'fortify_weapon', 'weaken_weapon', 'calm', 'fear',
            'frenzy', 'disarm', 'unequip', 'push', 'rotate', 'move', 'observe',
        ];
        foreach ($nonRecipeEffects as $disallowed) {
            self::assertSame('unknown', InteractEffects::status($disallowed));
            self::assertNull(InteractEffects::definition($disallowed));
            self::assertFalse(InteractEffects::allowsTarget($disallowed, 'living'));
        }
    }

    public function testBoundsValidationAndCanonicalNumberAcrossRecipeEffects(): void
    {
        self::assertSame(25, InteractEffects::canonicalNumber(25.0));
        self::assertSame(0, InteractEffects::canonicalNumber(-0.0));
        self::assertSame(12.5, InteractEffects::canonicalNumber(12.5));
        self::assertSame(1000000, InteractEffects::canonicalNumber(1000000.0));
        self::assertSame(1000001.0, InteractEffects::canonicalNumber(1000001.0));

        // Plausible change checks for rising (heal, restore_limbs) and lowering (cure_rads) actor values.
        self::assertTrue(InteractEffects::plausibleChange('heal', 40, 65, 25));
        self::assertTrue(InteractEffects::plausibleChange('heal', 40, 65.04, 25));
        self::assertFalse(InteractEffects::plausibleChange('heal', 40, 66, 25));
        self::assertFalse(InteractEffects::plausibleChange('heal', 40, 40, 25));
        self::assertTrue(InteractEffects::plausibleChange('restore_limbs', 0, 50, 50));
        self::assertTrue(InteractEffects::plausibleChange('cure_rads', 120, 70, 50));
        self::assertFalse(InteractEffects::plausibleChange('cure_rads', 120, 130, 50));
        self::assertFalse(InteractEffects::plausibleChange('cure_rads', 120, 69, 50));

        foreach (InteractEffects::names() as $name) {
            $def = InteractEffects::definition($name);
            self::assertNotNull($def);
            $min = $def['min'];
            $max = $def['max'];

            $validMin = $this->validateSingleStep($name, $min);
            self::assertIsArray($validMin, "Expected min {$min} valid for {$name}");
            self::assertSame(InteractEffects::canonicalNumber($min), $validMin['steps'][0]['value']);

            $validMax = $this->validateSingleStep($name, $max);
            self::assertIsArray($validMax, "Expected max {$max} valid for {$name}");

            $validMid = $this->validateSingleStep($name, 12.5);
            self::assertIsArray($validMid, "Expected fractional 12.5 valid for {$name}");
            self::assertSame(12.5, $validMid['steps'][0]['value']);

            self::assertSame('value_range', $this->validateSingleStep($name, $min - 1));
            self::assertSame('value_range', $this->validateSingleStep($name, $max + 1));
            self::assertSame('value_range', $this->validateSingleStep($name, NAN));
            self::assertSame('value_range', $this->validateSingleStep($name, INF));
        }

        // Only the zero duration of an untimed recipe is accepted. Direction and axis belong to planner steps.
        foreach ([['duration', 0], ['duration', 15], ['direction', 'away'], ['axis', 'z']] as [$field, $val]) {
            $res = InteractCompositions::validate([
                'id' => 'synth:test_extra',
                'rev' => 1,
                'label' => 'Test Extra',
                'target' => 'living',
                'failure_narration' => 'Nothing happens.',
                'steps' => [[
                    'effect' => 'heal',
                    'value' => 25,
                    'requires' => [],
                    'alive' => true,
                    'narration' => 'Healed.',
                    'failure_narration' => 'Not healed.',
                    $field => $val,
                ]],
            ]);
            if ($val === 0) {
                self::assertIsArray($res);
                self::assertArrayNotHasKey('duration', $res['steps'][0]);
            } else {
                self::assertSame($field === 'duration' ? 'invalid_duration' : 'unknown_key', $res);
            }
        }
    }

    public function testEditorAndRecipeAcceptThreeRestoreEffectsAgainstLivePostgres(): void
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

        // Editor GET list returns all three stock compositions.
        $listPath = InteractCompositionEditor::readPath([]);
        self::assertNotNull($listPath);
        $listAnswer = InteractCompositionEditor::answer($listPath, null);
        self::assertSame(200, $listAnswer['status']);
        self::assertCount(3, $listAnswer['body']['compositions']);

        // Editor PUT on synth:mend combining heal, restore_limbs, and cure_rads.
        $mendPath = InteractCompositionEditor::readPath(['synth:mend']);
        self::assertNotNull($mendPath);
        $putBody = json_encode([
            'expected_revision' => 0,
            'set' => [
                'label' => 'Field Triage',
                'steps' => [
                    [
                        'effect' => 'heal',
                        'value' => 35.0,
                        'requires' => [],
                        'narration' => 'The wound closes cleanly.',
                        'failure_narration' => 'The wound keeps bleeding.',
                    ],
                    [
                        'effect' => 'restore_limbs',
                        'value' => 30,
                        'requires' => [],
                        'narration' => 'The limb steadies.',
                        'failure_narration' => 'The limb stays crippled.',
                    ],
                    [
                        'effect' => 'cure_rads',
                        'value' => 40.0,
                        'requires' => [0],
                        'narration' => 'Radiation clears from their system.',
                        'failure_narration' => 'The rads linger.',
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
        self::assertSame(35, $putAnswer['body']['composition']['effective']['steps'][0]['value']);
        self::assertSame(40, $putAnswer['body']['composition']['effective']['steps'][2]['value']);

        // InteractRecipe::wireArguments emits strictly effect, value, and requires (no extra fields).
        $wire = InteractRecipe::wireArguments($db, 'Field Triage');
        self::assertNotNull($wire);
        self::assertSame('synth:mend', $wire['recipe']);
        self::assertSame(65537, $wire['revision']);
        self::assertCount(3, $wire['steps']);
        self::assertSame(['effect', 'value', 'requires'], array_keys($wire['steps'][0]));
        self::assertSame('cure_rads', $wire['steps'][2]['effect']);
        self::assertSame([0], $wire['steps'][2]['requires']);

        $updatedChoices = InteractRecipe::choices($db);
        self::assertStringContainsString('Field Triage (restores 35 Health, mends crippled limbs by 30, removes 40 Rads)', $updatedChoices);

        // InteractRecipe::boundResultDetail narrates step outcomes cleanly.
        $detail = InteractRecipe::boundResultDetail(
            $db,
            ['payload' => ['result' => ['detail' => 'recipe:applied,refused,applied']]],
            ['actor_name' => 'Piper', 'arguments' => $wire]
        );
        self::assertSame(
            'Field Triage on Piper: The wound closes cleanly. Radiation clears from their system.',
            $detail
        );

        // Non-restorative effect is refused by the editor with 409 unknown_effect.
        $disallowedBody = json_encode([
            'expected_revision' => 1,
            'set' => [
                'steps' => [[
                    'effect' => 'poison',
                    'value' => 5,
                    'requires' => [],
                    'narration' => 'Invalid.',
                    'failure_narration' => 'Invalid.',
                ]],
            ],
            'clear' => [],
        ], JSON_THROW_ON_ERROR);
        $disallowedAnswer = InteractCompositionEditor::answer($mendPath, InteractCompositionEditor::readBody($disallowedBody, $mendPath));
        self::assertSame(409, $disallowedAnswer['status']);
        self::assertSame('unknown_effect', $disallowedAnswer['body']['detail'] ?? null);

        // Out-of-bounds value is refused with 409 value_range.
        $rangeBody = json_encode([
            'expected_revision' => 1,
            'set' => [
                'steps' => [[
                    'effect' => 'cure_rads',
                    'value' => 150,
                    'requires' => [],
                    'narration' => 'Too high.',
                    'failure_narration' => 'Too high.',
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

    public function testRuntimeContextDaoAllowsFallout4BookMiscKeymFormTypes(): void
    {
        self::assertSame(['29', '30', '35', '43', '44', '47', '48'], RuntimeContextDao::INTERACT_TRANSFER_FORM_TYPES);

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

        // Also check interact.give.v1 admits BOOK (30), MISC (35), KEYM (47) when TakeItemFromPlayer is active.
        $conn->executeStatement(
            "UPDATE public.core_action SET is_activated = true, game_function = true, available_to_followers = true
             WHERE code_name = 'TakeItemFromPlayer'"
        );
        foreach (['0x0016969B', '0x0001F66A', '0x0005E1F2'] as $itemFormId) {
            $giveOk = $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.give.v1', 'item' => $itemFormId, 'quantity' => 1]), exchange: true);
            self::assertTrue($giveOk, "Expected FO4 item {$itemFormId} admitted for interact.give.v1");
        }
    }

    public function testBottlecapsFormId0x0000000FIsRefusedByPlayerExchangeAndRuntimeContextDao(): void
    {
        $sessionId = 'sess-p10-caps-' . bin2hex(random_bytes(4));
        $playthroughId = 'pt-p10-caps-' . bin2hex(random_bytes(4));
        $requestId = 'req-p10-caps-' . bin2hex(random_bytes(4));
        $turnId = 'turn-p10-caps-' . bin2hex(random_bytes(4));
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
        // Player holds BOTH a transferable Stimpak AND Bottlecaps (0x0000000F, form_type 35 MISC).
        $inventory = [
            ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 48, 'display_name' => 'Stimpak', 'count' => 2, 'equipped' => false],
            ['form_id' => '0x0000000F', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 35, 'display_name' => 'Bottlecap', 'count' => 100, 'equipped' => false],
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
        $conn->executeStatement(
            "UPDATE public.core_action SET is_activated = true, game_function = true, available_to_followers = true
             WHERE code_name = 'TakeItemFromPlayer'"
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
            'quantity' => 100,
            'recipient_teammate' => true,
        ];

        // RuntimeContextDao refuses Bottlecaps (0x0000000F) for both compare and give, even alongside Stimpak.
        self::assertFalse(
            $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.compare.v1', 'item' => '0x0000000F']), exchange: true),
            'Bottlecaps (0x0000000F) must be refused by RuntimeContextDao for interact.compare.v1'
        );
        self::assertFalse(
            $dao->canReadGlobals(array_merge($baseReq, ['type' => 'interact.give.v1', 'item' => '0x0000000F']), exchange: true),
            'Bottlecaps (0x0000000F) must be refused by RuntimeContextDao for interact.give.v1'
        );

        // PlayerExchange::read() also rejects Bottlecaps (0x0000000F) at input validation before touching storage.
        $compareInput = [
            'type' => 'interact.compare.v1',
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'context_request_id' => $requestId,
            'generation' => 1,
            'context_sequence' => 1,
            'opening' => 1,
            'request_id' => 1,
            'form_id' => '0x0001A4D7',
            'origin_plugin' => 'Fallout4.esm',
            'item' => '0x0000000F',
            'plugin' => 'Fallout4.esm',
            'quantity' => 100,
            'stack_base' => 15,
            'unique_id' => 1,
            'lifetime' => 1,
            'amount' => 10,
        ];
        try {
            PlayerExchange::read($compareInput);
            self::fail('Expected PlayerExchange::read() to refuse Bottlecaps (0x0000000F) on interact.compare.v1');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $giveInput = $compareInput + [
            'recipient_before' => 0,
            'recipient_teammate' => true,
        ];
        $giveInput['type'] = 'interact.give.v1';
        try {
            PlayerExchange::read($giveInput);
            self::fail('Expected PlayerExchange::read() to refuse Bottlecaps (0x0000000F) on interact.give.v1');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    /**
     * @return array<string, mixed>|string
     */
    private function validateSingleStep(string $effect, int|float $value): array|string
    {
        return InteractCompositions::validate([
            'id' => 'synth:test_effect',
            'rev' => 1,
            'label' => 'Test Effect',
            'target' => 'living',
            'failure_narration' => 'Nothing happens.',
            'steps' => [
                [
                    'effect' => $effect,
                    'value' => $value,
                    'requires' => [],
                    'alive' => true,
                    'narration' => 'The effect takes hold.',
                    'failure_narration' => 'The effect fails.',
                ],
            ],
        ]);
    }
}

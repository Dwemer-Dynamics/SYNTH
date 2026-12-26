<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Managers\ActionsManager\CompanionOrders;
use Synth\Managers\ActionsManager\FollowActorOrder;
use Synth\Managers\ContextManager\NpcActionOutcomes;
use Synth\Managers\ContextManager\WorldEvent;
use Synth\Managers\Conversation\NextSpeakerChoice;
use Synth\Managers\Conversation\TurnRechatPreparation;
use Synth\Managers\DecisionManager\DecisionRoute;
use Synth\Managers\DialogueManager\TurnRequestSetup;
use Synth\Managers\DialogueManager\TurnResponse;

/**
 * Tests Group Orders addressing, sleeping exclusion, failed unaimed decision withholding,
 * cross-turn accepted-order memory, wordless end-order, open Rechat on direct lines,
 * Return Greetings full prompt, speak_player_lines flag, and Barter Trade context phrasing.
 */
final class GroupOrdersAddressingTest extends TestCase
{
    private const PIPER = [
        'form_id' => '0x00002F1F',
        'origin_plugin' => 'Fallout4.esm',
        'playthrough_id' => 'pt-1',
        'display_name' => 'Piper',
    ];
    private const NICK = [
        'form_id' => '0x00002F25',
        'origin_plugin' => 'Fallout4.esm',
        'playthrough_id' => 'pt-1',
        'display_name' => 'Nick Valentine',
    ];

    protected function setUp(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nora');
        Bootstrap::set('GROUP_ORDER_COMMANDS', true);
        Bootstrap::forget('SYNTH_ORDER_GROUP_PLAN');
        Bootstrap::forget('SYNTH_SEALED_GROUP_ORDERS');
        Bootstrap::forget('PROMPT_HEAD');
        Bootstrap::forget('SYNTH_RETURN_GREETING_TURN');
        Bootstrap::forget('SYNTH_RETURN_GREETING_FULL_PROMPT');
        Bootstrap::forget('ACTIONS_BACKUP_ALWAYS');
        Bootstrap::forget('CORE_CONNECTOR_TWO_STEP');
        Bootstrap::forget('CORE_CONNECTOR_DECISION');
        Bootstrap::forget('CORE_CONNECTOR_SMALL');
    }

    protected function tearDown(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Player');
        Bootstrap::forget('GROUP_ORDER_COMMANDS');
        Bootstrap::forget('SYNTH_ORDER_GROUP_PLAN');
        Bootstrap::forget('SYNTH_SEALED_GROUP_ORDERS');
        Bootstrap::forget('PROMPT_HEAD');
        Bootstrap::forget('SYNTH_RETURN_GREETING_TURN');
        Bootstrap::forget('SYNTH_RETURN_GREETING_FULL_PROMPT');
        Bootstrap::forget('ACTIONS_BACKUP_ALWAYS');
        Bootstrap::forget('CORE_CONNECTOR_TWO_STEP');
        Bootstrap::forget('CORE_CONNECTOR_DECISION');
        Bootstrap::forget('CORE_CONNECTOR_SMALL');
    }

    public function testOrderSlotLimitAndAddressingRules(): void
    {
        self::assertSame(20, CompanionOrders::MAX_ORDER_SLOTS);
        $names = ['k1' => 'Piper [Reporter]', 'k2' => 'Nick Valentine'];

        // Aimed line with no explicit selected group skips group plan (direct line).
        $aimed = ['payload' => ['routing' => ['reason' => 'crosshair']]];
        $addr = CompanionOrders::groupAddressing($aimed, $names, 'Follow me.', 'k1');
        self::assertTrue($addr['skip_group_plan']);
        self::assertNull($addr['spoken_to']);

        // Followers-only roster (selected: false) with picked listener keeps unnamed order for that listener.
        $legacyAimed = ['payload' => ['group_roster_selected' => false, 'routing' => ['reason' => 'crosshair']]];
        $addrLegacy = CompanionOrders::groupAddressing($legacyAimed, $names, 'Come here.', 'k1');
        self::assertFalse($addrLegacy['skip_group_plan']);
        self::assertSame('Piper [Reporter]', $addrLegacy['addressed']);
        self::assertNull($addrLegacy['spoken_to']);

        // Unaimed line to the air (selected: false + nearest) naming NO companion gets "all companions" hint.
        $unaimed = ['payload' => ['group_roster_selected' => false, 'routing' => ['reason' => 'nearest']]];
        $addrUnaimed = CompanionOrders::groupAddressing($unaimed, $names, "Let's go.", 'k1');
        self::assertFalse($addrUnaimed['skip_group_plan']);
        self::assertNull($addrUnaimed['addressed']);
        self::assertSame('all companions', $addrUnaimed['spoken_to']);
        self::assertTrue($addrUnaimed['unaimed']);

        // Naming a companion withholds the "all companions" hint; bracketed titles do not count as names.
        $addrNamed = CompanionOrders::groupAddressing($unaimed, $names, 'Piper, wait here.', 'k1');
        self::assertNull($addrNamed['spoken_to']);
        self::assertTrue(CompanionOrders::namesCompanion('Nick, follow me.', $names));
        self::assertFalse(CompanionOrders::namesCompanion('Reporter, wait here.', $names));

        // Direct aimed line still opens Rechat to nearby heard NPCs (except WHISPER).
        self::assertTrue(NextSpeakerChoice::allowsOpenRechat(
            ['payload' => ['routing' => ['reason' => 'crosshair'], 'control' => ['mode' => 'STANDARD']]],
            [self::NICK]
        ));
        self::assertFalse(NextSpeakerChoice::allowsOpenRechat(
            ['payload' => ['routing' => ['reason' => 'crosshair'], 'control' => ['mode' => 'WHISPER']]],
            [self::NICK]
        ));
    }

    public function testSleepingCompanionExcludedUnlessListener(): void
    {
        $event = [
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'input_text',
            'generation' => 1,
            'context_sequence' => 1,
            'capabilities' => ['dialogue.turn_ownership', 'action.order_verified', 'action.follow_player'],
            'payload' => ['text' => 'Everyone, follow me.', 'control' => ['mode' => 'STANDARD']],
        ];
        $baseState = static fn (array $actor, string $posture): array => [
            'actor' => $actor,
            'alive' => true,
            'disabled' => false,
            'in_combat' => false,
            'hostile_to_player' => false,
            'life_state' => 'alive',
            'line_of_sight' => 'visible',
            'posture' => $posture,
            'wait_held' => false,
        ];
        $contextSleepingAudience = [
            'target' => self::PIPER,
            'payload' => [
                'audience' => [self::NICK],
                'actor_states' => [$baseState(self::PIPER, 'normal'), $baseState(self::NICK, 'sleeping')],
            ],
        ];
        // Sleeping Nick is left out, leaving only 1 eligible member -> no group plan.
        self::assertNull(CompanionOrders::groupPlan($event, null, $contextSleepingAudience, static fn (): bool => false));

        // When the sleeping companion IS the addressed listener, both are eligible.
        $contextSleepingListener = [
            'target' => self::NICK,
            'payload' => [
                'audience' => [self::PIPER],
                'actor_states' => [$baseState(self::NICK, 'sleeping'), $baseState(self::PIPER, 'normal')],
            ],
        ];
        $plan = CompanionOrders::groupPlan($event, null, $contextSleepingListener, static fn (): bool => false);
        self::assertNotNull($plan);
        self::assertSame('FollowPlayer', $plan['code']);
        self::assertCount(2, $plan['members']);
    }

    public function testCrossTurnGroupOrderMemoryAndRechatInjection(): void
    {
        $accepted = CompanionOrders::acceptedByActor([self::PIPER, self::NICK], 'FollowPlayer');
        $piperKey = \synth_wait_actor_key(self::PIPER);
        $nickKey = \synth_wait_actor_key(self::NICK);
        self::assertNotNull($piperKey);
        self::assertNotNull($nickKey);

        self::assertSame('follow the player', CompanionOrders::agreedOrderOf($accepted, $piperKey));
        self::assertSame('Nick Valentine: follow the player', CompanionOrders::othersAgreed($accepted, $piperKey));

        $chainKey = 'chain-rechat-test-1';
        CompanionOrders::sealGroupOrders($chainKey, $accepted, [$nickKey => false]);
        Bootstrap::set('PROMPT_HEAD', 'Stay in character.');
        Bootstrap::forget('SYNTH_RECHAT_VOLATILE_NOTES');
        $injected = TurnRechatPreparation::injectSealedGroupOrders($chainKey, self::PIPER);

        self::assertStringContainsString("You already agreed to the player's group order and are doing it now: follow the player.", $injected);
        self::assertStringContainsString('The other companions also agreed to the player\'s group order and are doing it now: Nick Valentine: follow the player.', $injected);
        self::assertSame('Stay in character.', (string) Bootstrap::config('PROMPT_HEAD'));
        self::assertStringContainsString($injected, (string) Bootstrap::config('SYNTH_RECHAT_VOLATILE_NOTES'));
    }

    public function testWordlessEndOrderAndSpeakPlayerLinesFlag(): void
    {
        self::assertTrue(CompanionOrders::allowsEmptyMessage('StopFollowing'));
        self::assertTrue(CompanionOrders::allowsEmptyMessage('ReleaseWait'));
        self::assertTrue(CompanionOrders::allowsEmptyMessage('end_order'));
        self::assertTrue(CompanionOrders::allowsEmptyMessage('end order'));
        self::assertFalse(CompanionOrders::allowsEmptyMessage('FollowPlayer'));
        self::assertFalse(CompanionOrders::allowsEmptyMessage('Attack'));

        $sent = [json_encode(['schema' => 'synth.action.v1', 'actor' => 'Piper', 'action' => 'StopFollowing'])];
        self::assertTrue(TurnResponse::isWordlessEndOrder($sent));

        $lines = [
            ['action' => 'say', 'speech_role' => 'player', 'speaker' => 'Nora', 'text' => 'Stop following.', 'metadata' => ['listener' => '__player_text_only']],
            ['action' => 'say', 'speech_role' => 'npc', 'speaker' => 'Piper', 'text' => ''],
            ['action' => 'rolecommand', 'speaker' => 'Piper', 'text' => 'StopFollowing'],
        ];
        TurnResponse::stripWordlessPlaceholderLines($lines);
        self::assertCount(2, $lines);
        self::assertSame('player', $lines[0]['speech_role']);
        self::assertSame('rolecommand', $lines[1]['action']);

        TurnResponse::applySpeakPlayerLinesFlag($lines, true);
        self::assertTrue($lines[0]['speak_player_lines']);
        self::assertTrue($lines[0]['metadata']['speak_player_lines']);
        self::assertArrayNotHasKey('speak_player_lines', $lines[1]);

        TurnResponse::applySpeakPlayerLinesFlag($lines, false);
        self::assertFalse($lines[0]['speak_player_lines']);
    }

    public function testReturnGreetingFullPromptComputesDaysAndNeutralMeetingPlace(): void
    {
        $anchor = 100_000_000;
        $now = $anchor + (3 * TurnRequestSetup::GAMETS_PER_DAY) + 500;
        $turn = TurnRequestSetup::returnGreetingTurn($now, $anchor, 'Diamond City', 'Nora');

        self::assertTrue($turn['full_prompt']);
        self::assertSame(3, $turn['days_apart']);
        self::assertSame('Diamond City', $turn['place']);
        self::assertStringContainsString('You and Nora have just met again at Diamond City.', $turn['instruction']);
        self::assertStringContainsString('about 3 days ago', $turn['instruction']);

        $prepared = TurnRequestSetup::prepareReturnGreeting([
            'type' => 'trigger',
            'payload' => [
                'kind' => 'auto_greeting',
                'game_time_ticks' => $now,
                'last_interaction_gamets' => 0,
                'meeting_place' => 'Goodneighbor',
            ],
        ]);
        self::assertNotNull($prepared);
        self::assertStringContainsString('You and Nora have just met again at Goodneighbor.', $prepared['instruction']);
        self::assertStringContainsString('in a long while', $prepared['instruction']);
        self::assertTrue((bool) Bootstrap::config('SYNTH_RETURN_GREETING_FULL_PROMPT'));
    }

    public function testBarterTradeWorldEventAndOutcomePhrasingUseCaps(): void
    {
        $arturo = ['form_id' => '0x00002F1B', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Arturo'];
        $pistol = ['form_id' => '0x00004822', 'origin_plugin' => 'Fallout4.esm', 'display_name' => '10mm Pistol', 'count' => 1];
        $stimpak = ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Stimpak', 'count' => 2];
        $caps = ['form_id' => '0x0000000F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Bottlecap', 'count' => 120];

        $soldAndBought = [
            'event_id' => 'world:1',
            'kind' => 'container_exchange',
            'age_ms' => 100,
            'actor' => $arturo,
            'given' => [$pistol],
            'taken' => [$stimpak],
            'truncated' => false,
            'trade' => true,
        ];
        WorldEvent::validate([$soldAndBought]);
        self::assertSame(
            'Nora sold 10mm Pistol to Arturo. Nora bought Stimpak x2 from Arturo.',
            WorldEvent::describe($soldAndBought, 'Nora')
        );

        $paidCaps = [
            'event_id' => 'world:2',
            'kind' => 'container_exchange',
            'age_ms' => 100,
            'actor' => $arturo,
            'given' => [$caps],
            'taken' => [],
            'truncated' => false,
            'trade' => true,
        ];
        WorldEvent::validate([$paidCaps]);
        self::assertSame('Nora paid 120 caps to Arturo.', WorldEvent::describe($paidCaps, 'Nora'));

        $receivedCaps = $paidCaps;
        $receivedCaps['event_id'] = 'world:3';
        $receivedCaps['given'] = [];
        $receivedCaps['taken'] = [$caps];
        self::assertSame('Nora received 120 caps from Arturo.', WorldEvent::describe($receivedCaps, 'Nora'));

        // Non-trade exchange keeps gives/takes phrasing.
        $gift = $soldAndBought;
        unset($gift['trade']);
        self::assertSame(
            'Nora gives Arturo 10mm Pistol. Nora takes Stimpak x2 from Arturo.',
            WorldEvent::describe($gift, 'Nora')
        );

        // Non-boolean trade is rejected.
        try {
            $bad = $paidCaps;
            $bad['trade'] = 'yes';
            WorldEvent::validate([$bad]);
            self::fail('Expected invalid_world_events for non-boolean trade');
        } catch (\DomainException $e) {
            self::assertSame('invalid_world_events', $e->getMessage());
        }

        // Trade helper in NpcActionOutcomes uses caps cleanly.
        self::assertSame(
            'Nora paid 45 caps to Arturo.',
            NpcActionOutcomes::describeTrade('Nora', 'Arturo', 'give', [['name' => 'Bottlecap', 'count' => 45, 'form_id' => '0x0000000F']])
        );
        self::assertSame(
            'Nora bought Stimpak x3 from Arturo.',
            NpcActionOutcomes::describeTrade('Nora', 'Arturo', 'take', [['name' => 'Stimpak', 'count' => 3, 'form_id' => '0x00023736']])
        );
    }

    public function testDecisionRouteKeepsGroupDecisionsOffBackupAlways(): void
    {
        Bootstrap::set('DECISIONS_ENABLED', false);
        self::assertSame(0, DecisionRoute::actionConnector(false));
        self::assertSame(0, DecisionRoute::agreedOrderConnector());
    }
}

<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Drivers\Llm\Response\JsonReplyStream;
use Synth\Drivers\Llm\Response\TwoStepReply;
use Synth\Managers\ActionsManager\ActionDeclaration;
use Synth\Managers\ActionsManager\ActionResolver;
use Synth\Managers\ActionsManager\CombatDecideFirst;
use Synth\Managers\ActionsManager\PlayerExchange;
use Synth\Managers\ActionsManager\TwoStepActions;
use Synth\Managers\ContextManager\TurnHistory;

/**
 * Tests #705 nested attack targets (acceptance + conflict/duplicate rejection) and Actions Polish
 * ("none"/"null"/"n/a" blank arguments, closed-choice stray item tolerance, player-target Surrender &
 * TakeCapsFromPlayer, InspectSurroundings append-not-repeat rule, and reply_action history persistence).
 */
final class TwoStepAttackNestedTest extends TestCase
{
    private const RAIDER_RID = '00045678';

    protected function setUp(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Nate');
        Bootstrap::forget('SYNTH_HISTORY_REPLY_ACTIONS');
    }

    protected function tearDown(): void
    {
        Bootstrap::set('PLAYER_NAME', 'Player');
        Bootstrap::forget('SYNTH_HISTORY_REPLY_ACTIONS');
    }

    public function testNestedAttackTargetAcceptedAndPassesFrozenActorChecks(): void
    {
        $raw = '{"action":"attack","arguments":{"target":"Raider"}}';
        $reply = TwoStepReply::parseActionReply($raw, ['Attack']);
        self::assertSame(['action' => 'attack', 'target' => 'Raider'], $reply);

        $complete = JsonReplyStream::completeReply($raw);
        self::assertSame(['action' => 'attack', 'target' => 'Raider'], $complete);

        // Frozen actor lookup: single match succeeds, duplicate actor names and empty offers drop the action.
        $raider = ['name' => 'Raider', 'rid' => self::RAIDER_RID];
        $offers = ['Attack' => ['name' => 'Attack', 'targets' => [$raider]]];
        self::assertSame(
            ['action' => 'Attack', 'action_target' => self::RAIDER_RID],
            ActionResolver::fieldsFor($reply, $offers)
        );
        $offers['Attack']['targets'][] = ['name' => 'Raider', 'rid' => '00045679'];
        self::assertSame(['action' => ''], ActionResolver::fieldsFor($reply, $offers));
        $offers['Attack']['targets'] = [];
        self::assertSame(['action' => ''], ActionResolver::fieldsFor($reply, $offers));

        // TwoStepActions::parse also accepts nested Attack target.
        $catalog = [
            'Attack' => [
                'description' => 'Attack target.',
                'properties' => ['target' => 'Target actor'],
                'required' => ['target'],
                'enums' => [],
            ],
        ];
        self::assertSame(
            ['code' => 'Attack', 'args' => ['target' => 'Raider']],
            TwoStepActions::parse($raw, $catalog)
        );
    }

    public function testAttackRejectsConflictingTopLevelAndNestedTargets(): void
    {
        $conflicting = '{"action":"attack","target":"Gunner","arguments":{"target":"Raider"}}';
        self::assertNull(JsonReplyStream::completeReply($conflicting));
        self::assertNull(TwoStepReply::parseActionReply($conflicting, ['Attack']));

        $catalog = [
            'Attack' => [
                'description' => 'Attack target.',
                'properties' => ['target' => 'Target actor'],
                'required' => ['target'],
                'enums' => [],
            ],
        ];
        self::assertNull(TwoStepActions::parse($conflicting, $catalog));
    }

    public function testAttackRejectsDuplicateNestedTargetKeys(): void
    {
        $duplicate = '{"arguments":{"target":"Gunner","target":"Raider"},"action":"attack"}';
        self::assertTrue(JsonReplyStream::hasMultipleEntries($duplicate, 'arguments'));
        self::assertNull(JsonReplyStream::completeReply($duplicate));
        self::assertNull(TwoStepReply::parseActionReply($duplicate, ['Attack']));

        $catalog = [
            'Attack' => [
                'description' => 'Attack target.',
                'properties' => ['target' => 'Target actor'],
                'required' => ['target'],
                'enums' => [],
            ],
        ];
        self::assertNull(TwoStepActions::parse($duplicate, $catalog));

        // Comma inside a quoted name must NOT trigger false positive multiple-entry detection.
        $commaInName = '{"action":"attack","arguments":{"target":"Raider, Veteran"}}';
        self::assertFalse(JsonReplyStream::hasMultipleEntries($commaInName, 'arguments'));
        self::assertSame(['action' => 'attack', 'target' => 'Raider, Veteran'], TwoStepReply::parseActionReply($commaInName, ['Attack']));
    }

    public function testAttackRejectsExtraArgumentsOrEmptyTarget(): void
    {
        self::assertNull(TwoStepReply::parseActionReply('{"action":"attack","arguments":{"target":"   "}}', ['Attack']));
        self::assertNull(TwoStepReply::parseActionReply('{"action":"attack","arguments":{"target":"Raider","extra":"x"}}', ['Attack']));
        self::assertNull(TwoStepReply::parseActionReply('{"action":"attack","arguments":["Raider"]}', ['Attack']));
    }

    public function testBlankPlaceholderArgumentsTreatedAsEmpty(): void
    {
        foreach (['', ' ', 'none', 'None', 'NULL', 'null', 'n/a', 'N/A'] as $blank) {
            self::assertTrue(ActionDeclaration::isBlankArgument($blank), "Expected blank: {$blank}");
        }
        self::assertFalse(ActionDeclaration::isBlankArgument('Piper'));

        $offered = ['InspectSurroundings' => ['name' => 'InspectSurroundings']];
        foreach (['none', 'None', 'null', 'n/a'] as $blank) {
            self::assertSame(
                ['action' => 'InspectSurroundings'],
                ActionResolver::fieldsFor(['action' => 'InspectSurroundings', 'target' => $blank, 'item' => $blank, 'amount' => 0], $offered)
            );
        }
        // A real target or item on a zero-argument action still drops it.
        self::assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(['action' => 'InspectSurroundings', 'target' => 'Piper', 'item' => '', 'amount' => 0], $offered)
        );
    }

    public function testClosedChoiceIgnoresStrayItemAndAmountBesideValidLabel(): void
    {
        $offered = ['PickupItem' => ['name' => 'PickupItem', 'choices' => ['Nuka-Cola', 'Stimpak']]];
        self::assertSame(
            ['action' => 'PickupItem', 'action_target' => 'Nuka-Cola'],
            ActionResolver::fieldsFor(['action' => 'PickupItem', 'target' => 'Nuka-Cola', 'item' => '0x0004835D', 'amount' => 0], $offered)
        );
        self::assertSame(
            ['action' => 'PickupItem', 'action_target' => 'Nuka-Cola'],
            ActionResolver::fieldsFor(['action' => 'PickupItem', 'target' => 'Nuka-Cola', 'item' => '', 'amount' => 2], $offered)
        );
        // Unoffered target still drops the action.
        self::assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(['action' => 'PickupItem', 'target' => 'Quantum', 'item' => '0x0004835D', 'amount' => 0], $offered)
        );
    }

    public function testSurrenderAndTakeCapsAcceptPlayerAsTarget(): void
    {
        $surrenderOffered = ['Surrender' => ['name' => 'Surrender']];
        foreach (['', 'Nate', ' nate ', 'player', 'The player', 'you', 'me', '0x00000014'] as $target) {
            self::assertSame(
                ['action' => 'Surrender'],
                ActionResolver::fieldsFor(['action' => 'Surrender', 'target' => $target, 'item' => '', 'amount' => 0], $surrenderOffered),
                "Surrender target '{$target}'"
            );
        }
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'Surrender', 'target' => 'Piper'], $surrenderOffered));
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'Surrender', 'target' => 'Nate', 'item' => '10mm Pistol'], $surrenderOffered));
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'Surrender', 'target' => '', 'amount' => 5], $surrenderOffered));

        $capsOffered = ['TakeCapsFromPlayer' => ['name' => 'TakeCapsFromPlayer']];
        foreach (['', 'Nate', ' nate ', 'player', 'you', 'me'] as $target) {
            self::assertSame(
                ['action' => 'TakeCapsFromPlayer', 'amount' => '250'],
                ActionResolver::fieldsFor(['action' => 'TakeCapsFromPlayer', 'target' => $target, 'item' => '', 'amount' => 250], $capsOffered),
                "TakeCapsFromPlayer target '{$target}'"
            );
        }
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'TakeCapsFromPlayer', 'target' => 'Piper', 'amount' => 250], $capsOffered));
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'TakeCapsFromPlayer', 'target' => 'Nate', 'item' => 'Stimpak', 'amount' => 250], $capsOffered));
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'TakeCapsFromPlayer', 'target' => 'Nate', 'amount' => 0], $capsOffered));
        self::assertSame(['action' => ''], ActionResolver::fieldsFor(['action' => 'TakeCapsFromPlayer', 'target' => 'Nate', 'amount' => 250, 'location' => 'Diamond City'], $capsOffered));

        self::assertTrue(CombatDecideFirst::namesPlayer('Nate'));
        self::assertNotNull(PlayerExchange::normalizeTakeCapsArguments(['target' => 'Nate', 'amount' => 100]));
        self::assertNull(PlayerExchange::normalizeTakeCapsArguments(['target' => 'Preston Garvey', 'amount' => 100]));
        self::assertNull(PlayerExchange::normalizeTakeCapsArguments(['target' => 'Nate', 'amount' => 100, 'location' => 'Diamond City']));
    }

    public function testDeclaredActionResolvesOptInGoThroughForReceipts(): void
    {
        require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';
        $byCode = \synth_protocol_declared_action('GoThrough');
        $byWire = \synth_protocol_declared_action('go_through');
        self::assertNotNull($byCode);
        self::assertNotNull($byWire);
        self::assertSame('action.go_through', $byCode->capability);
        self::assertSame('go_through', $byCode->wireName());
        self::assertSame('action.go_through', $byWire->capability);
        self::assertSame('go_through', $byWire->wireName());
    }

    public function testInspectSurroundingsFollowUpAppendsFixedRuleIdempotently(): void
    {
        require_once dirname(__DIR__, 2) . '/managers/ActionsManager/Native/action_catalog.php';
        $editable = 'Reply with one short in-character observation about the surroundings using the tool result below. Do not ask follow-up questions.';
        $resolved = \synthInspectSurroundingsFollowUpPrompt($editable);

        self::assertStringContainsString('Do not repeat or rephrase it: build on it', $resolved);
        self::assertStringEndsWith('Do not ask follow-up questions.', $resolved);
        self::assertSame(1, substr_count($resolved, 'Do not ask follow-up questions.'));
        // Calling twice does not duplicate the fixed rule.
        self::assertSame($resolved, \synthInspectSurroundingsFollowUpPrompt($resolved));
    }

    public function testReplyActionPersistsAndClearsOnReceiptDrop(): void
    {
        self::assertTrue(TurnHistory::noteReplyAction(null, 'req-1', 'GiveItemTo', 'Stimpak', 'act-1'));
        $stored = Bootstrap::config('SYNTH_HISTORY_REPLY_ACTIONS')['req-1'] ?? null;
        self::assertSame(['action' => 'GiveItemTo', 'item' => 'Stimpak', 'action_id' => 'act-1'], $stored);

        $line = TurnHistory::attachReplyAction(['text' => 'Here you go.'], [TurnHistory::REPLY_ACTION => $stored], own: true);
        self::assertSame('GiveItemTo', $line['action']);
        self::assertSame('Stimpak', $line['action_item']);

        $joined = TurnHistory::mergeReplyAction(['text' => 'First part.'], $line);
        self::assertSame('GiveItemTo', $joined['action']);
        self::assertSame('Stimpak', $joined['action_item']);

        // Dropping on non-applied receipt removes reply_action.
        self::assertSame(1, TurnHistory::dropReplyAction(null, 'req-1', 'act-1'));
        self::assertArrayNotHasKey('req-1', Bootstrap::config('SYNTH_HISTORY_REPLY_ACTIONS') ?? []);
    }
}

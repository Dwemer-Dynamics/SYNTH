<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Synth\Managers\ActionsManager\ActionCatalog;
use Synth\Managers\ActionsManager\ActionDefinitions;
use Synth\Managers\ActionsManager\ActionReceipt;
use Synth\Managers\ActionsManager\ActionResolver;
use Synth\Managers\ActionsManager\GoThroughAction;
use Synth\Managers\ActionsManager\TurnActionScope;
use Synth\Managers\ContextManager\NpcActionOutcomes;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;

/**
 * Tests GoThroughAction candidate attestation, closed-choice formatting, agreed-order integration,
 * receipt coverage, and TravelTo anywhere / quest-scene eligibility.
 */
final class GoThroughActionTest extends TestCase
{
    private const OWNER = '00002F1F';

    public function testKeepsExactRowsNearestFirst(): void
    {
        $doors = GoThroughAction::candidates(['ways_out' => [
            ['rid' => 'FF000ABC', 'name' => 'Home Plate (Wooden Door)', 'distance' => 210.5],
            ['rid' => '0001A6F2', 'name' => 'Outside, Diamond City Market (Door)', 'distance' => 80],
        ]], self::OWNER);

        self::assertSame([
            ['rid' => '0001A6F2', 'name' => 'Outside, Diamond City Market (Door)', 'distance' => 80.0],
            ['rid' => 'FF000ABC', 'name' => 'Home Plate (Wooden Door)', 'distance' => 210.5],
        ], $doors);
    }

    public function testKeepsOnlyNearestOfDuplicateName(): void
    {
        $doors = GoThroughAction::candidates(['ways_out' => [
            ['rid' => 'FF000001', 'name' => 'Dugout Inn (Door)', 'distance' => 300.0],
            ['rid' => 'FF000002', 'name' => 'dugout inn (door)', 'distance' => 120.0],
            ['rid' => 'FF000003', 'name' => 'Outside, Diamond City (Gate)', 'distance' => 50.0],
        ]], self::OWNER);

        self::assertSame(['Outside, Diamond City (Gate)', 'dugout inn (door)'], GoThroughAction::labels($doors));
        self::assertSame(['entrance_rid' => 'FF000002'], GoThroughAction::selection(['target' => 'dugout inn (door)'], $doors));
    }

    public function testDropsReferenceListedTwice(): void
    {
        $doors = GoThroughAction::candidates(['ways_out' => [
            ['rid' => 'FF000001', 'name' => 'Vault 111 (Elevator)', 'distance' => 300.0],
            ['rid' => 'FF000001', 'name' => 'Vault 111 (Hatch)', 'distance' => 100.0],
            ['rid' => 'FF000003', 'name' => 'Outside, Sanctuary Hills (Gate)', 'distance' => 50.0],
        ]], self::OWNER);

        self::assertSame([
            ['rid' => 'FF000003', 'name' => 'Outside, Sanctuary Hills (Gate)', 'distance' => 50.0],
        ], $doors);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function refusedRows(): array
    {
        return [
            'not an object' => ['Home Plate (Door)'],
            'extra key' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)', 'distance' => 10.0, 'count' => 1]],
            'missing distance' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)']],
            'lowercase rid' => [['rid' => 'ff000abc', 'name' => 'Home Plate (Door)', 'distance' => 10.0]],
            'prefixed rid' => [['rid' => '0xFF000ABC', 'name' => 'Home Plate (Door)', 'distance' => 10.0]],
            'zero rid' => [['rid' => '00000000', 'name' => 'Home Plate (Door)', 'distance' => 10.0]],
            'player rid' => [['rid' => '00000014', 'name' => 'Home Plate (Door)', 'distance' => 10.0]],
            'owner rid' => [['rid' => self::OWNER, 'name' => 'Home Plate (Door)', 'distance' => 10.0]],
            'blank name' => [['rid' => 'FF000ABC', 'name' => '   ', 'distance' => 10.0]],
            'untrimmed name' => [['rid' => 'FF000ABC', 'name' => ' Home Plate (Door)', 'distance' => 10.0]],
            'control char' => [['rid' => 'FF000ABC', 'name' => "Home\x07Plate", 'distance' => 10.0]],
            'long name' => [['rid' => 'FF000ABC', 'name' => str_repeat('a', GoThroughAction::MAX_NAME_BYTES + 1), 'distance' => 10.0]],
            'string distance' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)', 'distance' => '10']],
            'negative distance' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)', 'distance' => -1.0]],
            'out of range' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)', 'distance' => GoThroughAction::CANDIDATE_RANGE + 1.0]],
            'infinite distance' => [['rid' => 'FF000ABC', 'name' => 'Home Plate (Door)', 'distance' => INF]],
        ];
    }

    #[DataProvider('refusedRows')]
    public function testRefusesMalformedRows(mixed $row): void
    {
        self::assertSame([], GoThroughAction::candidates(['ways_out' => [$row]], self::OWNER));
    }

    public function testTooLongOrMissingListOffersNothing(): void
    {
        $rows = [];
        for ($i = 0; $i <= GoThroughAction::MAX_TARGETS; ++$i) {
            $rows[] = ['rid' => sprintf('FF%06X', $i + 1), 'name' => "Door {$i}", 'distance' => 10.0];
        }
        self::assertSame([], GoThroughAction::candidates(['ways_out' => $rows], self::OWNER));
        self::assertSame([], GoThroughAction::candidates([], self::OWNER));
        self::assertSame([], GoThroughAction::candidates(['ways_out' => ['a' => []]], self::OWNER));
    }

    public function testRowForNamesWaysOutInSummaryAndDescription(): void
    {
        $doors = GoThroughAction::candidates(['ways_out' => [
            ['rid' => 'FF000ABC', 'name' => 'Home Plate (Wooden Door)', 'distance' => 143.6],
            ['rid' => '0001A6F2', 'name' => 'Outside, Diamond City Market (Door)', 'distance' => 80],
        ]], self::OWNER);
        $row = GoThroughAction::rowFor(GoThroughAction::actions()[0], $doors);

        self::assertSame('go_through', $row['name']);
        self::assertLessThanOrEqual(80, strlen(GoThroughAction::SUMMARY));
        self::assertSame(['Outside, Diamond City Market (Door)', 'Home Plate (Wooden Door)'], $row['choices']);
        self::assertStringContainsString(
            'Ways in and out near you: Outside, Diamond City Market (Door) (1 m away), Home Plate (Wooden Door) (2 m away).',
            $row['description']
        );
        self::assertStringContainsString('Outside, Diamond City Market (Door)', $row['summary']);
        self::assertStringContainsString(
            'Accepted entrances: ["Outside, Diamond City Market (Door)","Home Plate (Wooden Door)"].',
            $row['description']
        );
        self::assertSame(
            'Exactly one of: ["Outside, Diamond City Market (Door)","Home Plate (Wooden Door)"].',
            $row['arguments']['target']
        );
    }

    public function testOnlyOfferedLabelSelectsEntrance(): void
    {
        $doors = [['rid' => 'FF000ABC', 'name' => 'Home Plate (Wooden Door)', 'distance' => 143.6]];

        self::assertSame(['entrance_rid' => 'FF000ABC'], GoThroughAction::selection(['target' => 'Home Plate (Wooden Door)'], $doors));
        self::assertSame(['entrance_rid' => 'FF000ABC'], GoThroughAction::selection(['action_target' => ' home plate (wooden door) '], $doors));
        self::assertNull(GoThroughAction::selection(['target' => 'FF000ABC'], $doors));
        self::assertNull(GoThroughAction::selection(['target' => 'Dugout Inn (Door)'], $doors));
        self::assertNull(GoThroughAction::selection(['target' => ''], $doors));
        self::assertNull(GoThroughAction::selection([], $doors));
    }

    public function testAgreedOrdersCapsAtSixAndIntegratesWithActionResolver(): void
    {
        $doors = [];
        for ($i = 1; $i <= 8; ++$i) {
            $doors[] = ['rid' => sprintf('000000A%d', $i), 'name' => "Exit {$i} (Door)", 'distance' => $i * 100.0];
        }
        $agreed = GoThroughAction::agreedOrders($doors);
        self::assertCount(GoThroughAction::MAX_AGREED, $agreed);
        self::assertSame('Exit 1 (Door)', $agreed['go_through_1']);
        self::assertSame('Exit 6 (Door)', $agreed['go_through_6']);

        $reply = GoThroughAction::agreedReply('go_through_2', $doors);
        self::assertSame('go_through', $reply['action']);
        self::assertSame(['entrance_rid' => '000000A2'], GoThroughAction::selection($reply, $doors));
        self::assertSame(['action' => 'TakeASeat'], GoThroughAction::agreedReply('TakeASeat', $doors));

        $live = static fn (): bool => false;
        $capturedQuestion = null;
        $fakeAsk = static function (ChoiceQuestion $q) use (&$capturedQuestion): ChoiceResult {
            $capturedQuestion = $q;
            return new ChoiceResult(
                [['id' => 'go_through_2', 'probability' => 0.95], ['id' => ChoiceQuestion::NONE, 'probability' => 0.05]],
                'go_through_2',
                ChoiceResult::SOURCE_MODEL,
                null,
                12,
                0.95
            );
        };
        // Entrances are NOT asked when GoThrough is not in the offered actions.
        self::assertSame(
            '',
            ActionResolver::agreedOrder([['code' => 'FollowPlayer']], 'Head outside now.', 'On it.', $live, $agreed, $fakeAsk)
        );
        // Entrances ARE asked when GoThrough is offered, and FollowPlayer clarifies it is not for going alone.
        $picked = ActionResolver::agreedOrder(
            [['code' => 'FollowPlayer'], ['code' => 'GoThrough']],
            'Head outside now.',
            'On it.',
            $live,
            $agreed,
            $fakeAsk
        );
        self::assertSame('go_through_2', $picked);
        self::assertNotNull($capturedQuestion);
        $descriptions = array_column($capturedQuestion->options, 'description', 'id');
        self::assertStringContainsString('Not when the player sends the NPC somewhere on its own', $descriptions['FollowPlayer']);
        self::assertStringContainsString('Exit 2 (Door)', $descriptions['go_through_2']);
    }

    public function testResultReceiptCoverageAndDefinitionValidity(): void
    {
        $fields = GoThroughAction::result(['entrance_rid' => 'FF000ABC']);
        self::assertSame(['go_through' => ['entrance_rid' => 'FF000ABC']], $fields);
        self::assertTrue(GoThroughAction::coversReceipt($fields, 'go_through'));
        self::assertTrue(GoThroughAction::coversReceipt($fields, 'GoThrough'));
        self::assertFalse(GoThroughAction::coversReceipt($fields, 'MoveTo'));
        self::assertFalse(GoThroughAction::isResult(['go_through' => ['entrance_rid' => 'ff000abc']]));
        self::assertFalse(GoThroughAction::isResult(['go_through' => ['entrance_rid' => 'FF000ABC', 'extra' => 1]]));
        self::assertTrue(ActionReceipt::covers(['action' => 'go_through', 'fields' => $fields]));

        $decl = ActionDefinitions::forCode('GoThrough');
        self::assertNotNull($decl);
        self::assertSame('action.go_through', $decl->capability);
        self::assertSame('go_through', $decl->wireName());
        ActionDefinitions::assertValid();

        // Receipt outcome renders cleanly in <action_outcomes>.
        $prompt = NpcActionOutcomes::prompt([
            ['action' => 'GoThrough', 'outcome' => 'refused', 'reason' => 'entrance_unavailable'],
            ['action' => 'GoThrough', 'outcome' => 'applied', 'reason' => 'went_through'],
        ]);
        self::assertStringContainsString('go through: did not happen (that entrance is not available)', $prompt);
        self::assertStringContainsString('go through: happened', $prompt);
    }

    public function testTravelToAllowedAnywhereExceptActiveQuestSceneAndNeedsNoBgl(): void
    {
        self::assertSame([], ActionCatalog::needs('TravelTo'));
        self::assertTrue(TurnActionScope::travelToAllowed(['payload' => ['world' => ['interior' => true]]]));
        self::assertFalse(TurnActionScope::travelToAllowed(['payload' => ['in_quest_scene' => true]]));
        self::assertFalse(TurnActionScope::travelToAllowed([], [
            'target' => ['form_id' => '0x00002F1F'],
            'payload' => ['actor_states' => [
                ['actor' => ['form_id' => '0x00002F1F'], 'in_quest_scene' => true],
            ]],
        ]));
    }
}

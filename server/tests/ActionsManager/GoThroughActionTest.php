<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\ActionIntentDao;
use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\NpcPlaceDao;
use Synth\Core\DbManager\Dao\PluginsDao;
use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Managers\ActionsManager\ActionCatalog;
use Synth\Managers\ActionsManager\ActionDefinitions;
use Synth\Managers\ActionsManager\ActionReceipt;
use Synth\Managers\ActionsManager\ActionResolver;
use Synth\Managers\ActionsManager\CompanionOrders;
use Synth\Managers\ActionsManager\GoThroughAction;
use Synth\Managers\ActionsManager\TurnActionScope;
use Synth\Managers\ContextManager\NpcActionOutcomes;
use Synth\Managers\DecisionManager\ChoiceQuestion;
use Synth\Managers\DecisionManager\ChoiceResult;

require_once dirname(__DIR__) . '/Fixtures/DaoTestDoubles.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/response.php';
require_once dirname(__DIR__, 2) . '/managers/MessageHandler/Native/synth_protocol_state.php';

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

    public function testAcceptsFlatClientWaysOutShapeAndBuildsCanonicalWireArguments(): void
    {
        $doors = GoThroughAction::candidates(['ways_out' => [
            [
                'name' => 'Outside, Diamond City Market (Door)',
                'door_ref' => ['form_id' => '0x0001a6f2', 'origin_plugin' => 'Fallout4.esm'],
                'destination_cell' => 'DiamondCityExt',
                'destination_worldspace' => 'Commonwealth',
            ],
            [
                'name' => 'Home Plate (Wooden Door)',
                'door_ref' => ['form_id' => '0xFF000ABC', 'origin_plugin' => 'Fallout4.esm'],
            ],
        ]], self::OWNER);

        self::assertCount(2, $doors);
        self::assertSame('0001A6F2', $doors[0]['rid']);
        self::assertSame(['form_id' => '0x0001A6F2', 'origin_plugin' => 'Fallout4.esm'], $doors[0]['door_ref']);
        self::assertSame('FF000ABC', $doors[1]['rid']);
        self::assertSame(
            'Ways in and out near you: Outside, Diamond City Market (Door), Home Plate (Wooden Door).',
            GoThroughAction::listing($doors)
        );

        $wire = GoThroughAction::wireArguments(['target' => 'outside, diamond city market (door)'], $doors);
        self::assertSame([
            'door' => 'Outside, Diamond City Market (Door)',
            'door_ref' => ['form_id' => '0x0001A6F2', 'origin_plugin' => 'Fallout4.esm'],
        ], $wire);
        self::assertTrue(GoThroughAction::isResult($wire));
        self::assertTrue(ActionReceipt::covers(['action' => 'go_through', 'fields' => $wire]));

        // Malformed client ways_out entries are refused (owner door_ref, bad plugin, extra keys, missing door_ref).
        self::assertSame([], GoThroughAction::candidates(['ways_out' => [
            ['name' => 'Door A', 'door_ref' => ['form_id' => '0x' . self::OWNER, 'origin_plugin' => 'Fallout4.esm']],
            ['name' => 'Door B', 'door_ref' => ['form_id' => '0x0001A6F2', 'origin_plugin' => '../bad.esm']],
            ['name' => 'Door C', 'door_ref' => ['form_id' => '0x0001A6F2', 'origin_plugin' => 'Fallout4.esm'], 'extra' => 1],
            ['name' => 'Door D'],
        ]], self::OWNER));
    }

    public function testResponseEmissionForGoThroughAndTravelToMatchesV2OrderContract(): void
    {
        $actor = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6-1',
            'display_name' => 'Piper',
        ];
        $player = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-p6-1',
            'display_name' => 'Sole Survivor',
        ];
        $event = [
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'type' => 'input_text',
            'session_id' => 'sess-p6-1',
            'request_id' => 'req-p6-1',
            'turn_id' => 'turn-p6-1',
            'generation' => 1,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'client_version' => '0.1.0',
            'runtime_version' => '1.10.163',
            'context_sequence' => 5,
            'capabilities' => [
                'dialogue.turn_ownership',
                'dialogue.native_turn',
                'action.order_verified',
                'action.go_through',
                'action.travel_to',
            ],
            'payload' => [
                'intent' => 'conversation',
                'text' => 'Head outside.',
                'control' => ['mode' => 'STANDARD'],
            ],
        ];
        $contextPayload = [
            'playthrough_id' => 'save-p6-1',
            'snapshot_sequence' => 5,
            'player' => $player,
            'target' => $actor,
            'audience' => [],
            'world' => ['interior' => true, 'location' => 'Publick Occurrences'],
            'ways_out' => [[
                'name' => 'Outside, Diamond City Market (Door)',
                'door_ref' => ['form_id' => '0x0001A6F2', 'origin_plugin' => 'Fallout4.esm'],
                'destination_cell' => 'DiamondCityExt',
                'destination_worldspace' => 'Commonwealth',
            ]],
        ];

        $fakeDb = new class($contextPayload) {
            public function __construct(private array $payload) {}
            public function escapeLiteral(string $value): string { return "'" . str_replace("'", "''", $value) . "'"; }
            public function escape(string $value): string { return str_replace("'", "''", $value); }
            public function fetchOne(string $sql): array|false
            {
                if (str_contains($sql, 'core_runtime_context')) {
                    return ['context_payload' => json_encode($this->payload, JSON_THROW_ON_ERROR)];
                }
                if (str_contains($sql, 'core_actor_identity')) {
                    return ['id' => 42];
                }
                return false;
            }
            public function fetchAll(string $sql): array { return []; }
            public function execQuery(string $sql): bool { return true; }
        };

        $prevDb = Bootstrap::db();
        $prevEvent = Bootstrap::requestEvent();
        $prevCaps = Bootstrap::config('SYNTH_CLIENT_CAPABILITIES');
        $prevReplyLines = Bootstrap::config('SYNTH_ORDER_REPLY_LINES');
        $prevIssued = Bootstrap::config('SYNTH_ORDER_ISSUED');
        $prevSeq = Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_SEQUENCE');

        try {
            Bootstrap::set('db', $fakeDb);
            Bootstrap::set('SYNTH_REQUEST_EVENT', [
                'session_id' => $event['session_id'],
                'request_id' => $event['request_id'],
                'turn_id' => $event['turn_id'],
                'generation' => $event['generation'],
                'runtime_variant' => $event['runtime_variant'],
                'protocol_version' => $event['protocol_version'],
                'context_sequence' => $event['context_sequence'],
                'json' => $event,
            ]);
            Bootstrap::set('SYNTH_CLIENT_CAPABILITIES', $event['capabilities']);
            Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', 0);
            Bootstrap::set('SYNTH_ORDER_REPLY_LINES', []);
            Bootstrap::set('SYNTH_ORDER_ISSUED', []);

            \DaoTestDoubles::originalContextFrom($fakeDb);
            \DaoTestDoubles::ownerFrom($fakeDb);
            \DaoTestDoubles::identityFrom($fakeDb);
            \DaoTestDoubles::actionIntentFrom($fakeDb);
            \DaoTestDoubles::pluginsFrom($fakeDb);

            // 1. GoThrough emission from real FlatLoadDoors ways_out context.
            CompanionOrders::noteReplyLine([
                'request_id' => 'req-p6-1',
                'line_id' => 'line:gt-reply-1',
                'payload' => ['speaker' => $actor],
            ]);
            $gtAction = \synth_protocol_action_from_legacy_line([
                'command_name' => 'GoThrough',
                'speaker' => 'Piper',
                'target' => 'Outside, Diamond City Market (Door)',
            ]);
            self::assertIsArray($gtAction);
            self::assertSame('go_through', $gtAction['name']);
            self::assertSame('action.go_through', $gtAction['capability']);
            self::assertSame('line:gt-reply-1', $gtAction['reply_line_id']);
            self::assertArrayNotHasKey('target', $gtAction);
            self::assertSame([
                'door' => 'Outside, Diamond City Market (Door)',
                'door_ref' => ['form_id' => '0x0001A6F2', 'origin_plugin' => 'Fallout4.esm'],
            ], (array) $gtAction['arguments']);

            // 2. TravelTo emission with resolved NpcPlace location + reply_line_id binding + anywhere flag.
            Bootstrap::set('SYNTH_ORDER_ISSUED', []);
            $placeConn = $this->createStub(Connection::class);
            $placeConn->method('fetchAssociative')->willReturnCallback(
                static fn (string $sql, array $params = []): array|false => strcasecmp((string) ($params[3] ?? ''), 'Diamond City') === 0
                    ? [
                        'place_name' => 'Diamond City',
                        'location_form_id' => '0x00002CF0',
                        'location_plugin' => 'Fallout4.esm',
                        'location_name' => 'Diamond City',
                    ]
                    : false
            );
            $placeEm = $this->createStub(EntityManagerInterface::class);
            $placeEm->method('getConnection')->willReturn($placeConn);
            NpcPlaceDao::inject(NpcPlaceDao::using($placeEm));
            $ttAction = \synth_protocol_action_from_legacy_line([
                'command_name' => 'TravelTo',
                'speaker' => 'Piper',
                'target' => 'Diamond City',
                'location' => 'Diamond City',
            ]);
            self::assertIsArray($ttAction);
            self::assertSame('travel_to', $ttAction['name']);
            self::assertSame('action.travel_to', $ttAction['capability']);
            self::assertSame('line:gt-reply-1', $ttAction['reply_line_id']);
            self::assertArrayNotHasKey('target', $ttAction);
            self::assertSame([
                'destination' => 'Diamond City',
                'location_form_id' => '0x00002CF0',
                'location_origin_plugin' => 'Fallout4.esm',
                'anywhere' => true,
            ], (array) $ttAction['arguments']);

            // 3. TravelTo with unresolvable free-text location returns null cleanly (never malformed wire output).
            Bootstrap::set('SYNTH_ORDER_ISSUED', []);
            $unresolved = \synth_protocol_action_from_legacy_line([
                'command_name' => 'TravelTo',
                'speaker' => 'Piper',
                'target' => 'Nonexistent Nowhere Place',
                'location' => 'Nonexistent Nowhere Place',
            ]);
            self::assertNull($unresolved);
        } finally {
            \DaoTestDoubles::reset();
            NpcPlaceDao::inject(null);
            LocationDao::inject(null);
            Bootstrap::set('db', $prevDb);
            Bootstrap::set('SYNTH_REQUEST_EVENT', $prevEvent);
            Bootstrap::set('SYNTH_CLIENT_CAPABILITIES', $prevCaps);
            Bootstrap::set('SYNTH_ORDER_REPLY_LINES', $prevReplyLines);
            Bootstrap::set('SYNTH_ORDER_ISSUED', $prevIssued);
            Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', $prevSeq);
        }
    }
}

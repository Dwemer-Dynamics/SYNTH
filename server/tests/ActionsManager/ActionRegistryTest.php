<?php declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ActionsManager\ActionDeclaration;
use Synth\Managers\ActionsManager\ActionDefinitions;
use Synth\Managers\ActionsManager\ActionEligibility;
use Synth\Managers\ActionsManager\ActionReceipt;
use Synth\Managers\ActionsManager\ActionRegistry;
use Synth\Managers\ActionsManager\ActionResolver;
use Synth\Managers\ContextManager\NpcActionOutcomes;

// Database-free: the action registry, the Action Editor merge, eligibility, receipts and the <action_outcomes> text.
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class ActionRegistryTest extends TestCase
{
    private const CONFIRM_EVENT = ['protocol_version' => 2, 'runtime_variant' => 'flat'];
    private const CONFIRM_CAPABILITIES = ['dialogue.turn_ownership', 'action.player_confirm'];

    protected function setUp(): void
    {
        ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    }

    public function testEveryDeclarationIsValidAndTheCheatActionsNeedThePlayer(): void
    {
        ActionDefinitions::assertValid();
        $codes = ActionRegistry::codes();
        self::assertCount(48, $codes);
        self::assertSame($codes, array_values(array_unique($codes)));
        $wire = array_map(static fn (ActionDeclaration $declaration): string => $declaration->wireName(), ActionRegistry::declarations());
        self::assertSame($wire, array_values(array_unique($wire)));
        foreach (ActionRegistry::declarations() as $declaration) {
            $cheat = in_array($declaration->code, ['DirectorCommand', 'SpawnCaps', 'SpawnItem', 'TeleportActor', 'KillTarget', 'BringNpc'], true);
            self::assertSame($cheat, $declaration->needsPlayerConfirm(), $declaration->code);
            self::assertSame($cheat, $declaration->receipt === 'confirm_result', $declaration->code);
            self::assertSame($cheat, $declaration->family === 'cheats', $declaration->code);
            self::assertSame($declaration, ActionRegistry::findByWireName($declaration->wireName()));
        }
        self::assertSame('action.inspect_actor', ActionRegistry::find('Inspect')->capability);
        self::assertSame('give_caps_to', ActionRegistry::find('GiveCapsTo')->wireName());
        self::assertNull(ActionRegistry::find('Talk'));
    }

    // One probe per family: names, offers, activation, cooldowns, follow-ups and dispatch equal the shipped catalog.
    public function testEachFamilyKeepsTheShippedCatalogPolicy(): void
    {
        $seed = self::seedRows();
        self::assertSame(array_keys($seed), array_values(array_intersect(array_keys($seed), ActionRegistry::codes())));
        self::assertEqualsCanonicalizing(ActionRegistry::codes(), array_keys($seed));
        foreach (array_keys(ActionDefinitions::FAMILIES) as $family) {
            $declarations = ActionDefinitions::family($family);
            self::assertNotSame([], $declarations, $family);
            foreach ($declarations as $declaration) {
                $row = $declaration->row();
                $shipped = $seed[$declaration->code];
                foreach (['action_name', 'available_to_npc', 'available_to_followers', 'available_to_narrator', 'is_activated'] as $field) {
                    self::assertSame($shipped[$field], $row[$field], "{$family}: {$declaration->code}.{$field}");
                }
                ksort($shipped['metadata']);
                $metadata = $row['metadata'];
                ksort($metadata);
                self::assertSame($shipped['metadata'], $metadata, "{$family}: {$declaration->code}.metadata");
                self::assertSame(intval($shipped['metadata']['cooldown_seconds'] ?? 0), $declaration->cooldownSeconds);
            }
        }
        // The handlers' own schemas: a sale names one priced item.
        self::assertSame(['target', 'item', 'amount'], ActionRegistry::find('Barter')->parameters['required']);
        self::assertStringContainsString('caps', ActionRegistry::find('Barter')->description);
    }

    // Probe: an Action Editor row changes the prompt text and the offer, never the wire name or the policy.
    public function testAnActionEditorRowChangesTextAndActivationOnly(): void
    {
        $declaration = ActionRegistry::find('GiveCapsTo');
        $base = $declaration->row();
        $custom = [
            'code_name' => 'GiveCapsTo',
            'action_name' => 'Hand_Over_Caps',
            'description' => 'Hand some caps over.',
            'return_message' => '',
            'is_activated' => 'f',
            'available_to_npc' => false,
            'available_to_followers' => '1',
            'available_to_narrator' => true,
            'parameters_json' => json_encode(['type' => 'object', 'required' => [], 'properties' => [
                'amount' => ['type' => 'string', 'description' => 'How many caps.'],
                'bogus' => ['type' => 'string', 'description' => 'Not declared.'],
            ]]),
            'metadata' => ['cooldown_seconds' => 1, 'dispatch' => 'server_action', 'custom_config' => ['followup' => ['enabled' => true]]],
        ];
        $row = ActionRegistry::merge($declaration, $custom);
        self::assertSame('Hand_Over_Caps', $row['action_name']);
        self::assertSame('Hand some caps over.', $row['description']);
        self::assertSame('', $row['return_message']);
        self::assertFalse($row['is_activated']);
        self::assertFalse($row['available_to_npc']);
        self::assertTrue($row['available_to_followers']);
        self::assertTrue($row['available_to_narrator']);
        self::assertSame('give_caps_to', $declaration->wireName());
        self::assertSame('action.give_caps_to', $declaration->capability);
        self::assertSame($base['parameters_json']['required'], $row['parameters_json']['required']);
        self::assertSame($base['parameters_json']['properties']['amount']['type'], $row['parameters_json']['properties']['amount']['type']);
        self::assertSame('How many caps.', $row['parameters_json']['properties']['amount']['description']);
        self::assertArrayNotHasKey('bogus', $row['parameters_json']['properties']);
        self::assertSame($base['metadata']['dispatch'], $row['metadata']['dispatch']);
        self::assertSame($base['metadata']['cooldown_seconds'] ?? null, $row['metadata']['cooldown_seconds'] ?? null);
        self::assertSame(['followup' => ['enabled' => true]], $row['metadata']['custom_config']);
        self::assertSame($base['game_function'], $row['game_function']);

        // Blank, oversized and broken text keeps the declared text.
        foreach (['', str_repeat('x', ActionRegistry::MAX_OVERRIDE_TEXT_BYTES + 1), "\xC3\x28"] as $text) {
            $kept = ActionRegistry::merge($declaration, ['description' => $text, 'action_name' => $text]);
            self::assertSame($base['description'], $kept['description']);
            self::assertSame($base['action_name'], $kept['action_name']);
        }
        $rows = ActionRegistry::rows(['GiveCapsTo' => $custom]);
        self::assertCount(48, $rows);
        self::assertSame('Hand_Over_Caps', $rows['GiveCapsTo']['action_name']);
        self::assertSame(ActionRegistry::find('Follow')->row(), $rows['Follow']);
    }

    // Probe: a cooldown counts game time and refuses a repeat inside it.
    public function testACooldownRefusesARepeatInGameTime(): void
    {
        $follow = ActionRegistry::find('Follow');
        self::assertGreaterThan(0, $follow->cooldownSeconds);
        $last = 1_000_000;
        $repeat = ActionEligibility::evaluate($follow, ['now_game_seconds' => $last + 10, 'last_game_seconds' => $last]);
        self::assertFalse($repeat['eligible']);
        self::assertSame(ActionEligibility::COOLDOWN, $repeat['reason']);
        self::assertSame($follow->cooldownSeconds - 10, $repeat['remaining_seconds']);
        self::assertTrue(ActionEligibility::evaluate($follow, ['now_game_seconds' => $last + $follow->cooldownSeconds, 'last_game_seconds' => $last])['eligible']);
        // An unreadable or rewound clock never blocks an action.
        foreach ([[null, $last], [$last, null], [$last - 5, $last], [0, 0]] as [$now, $then]) {
            self::assertTrue(ActionEligibility::evaluate($follow, ['now_game_seconds' => $now, 'last_game_seconds' => $then])['eligible']);
        }
        self::assertTrue(ActionEligibility::evaluate(ActionRegistry::find('Attack'), ['now_game_seconds' => $last, 'last_game_seconds' => $last])['eligible']);
        self::assertSame(ActionEligibility::UNKNOWN_ACTION, ActionEligibility::evaluate(null, [])['reason']);
    }

    // Probe: a player-confirmed action is never taken as run without the player's confirming receipt.
    public function testCheatActionsNeverRunWithoutAConfirmReceipt(): void
    {
        self::assertTrue(ActionEligibility::confirmAvailable(self::CONFIRM_EVENT, self::CONFIRM_CAPABILITIES));
        foreach ([
            [['protocol_version' => 1, 'runtime_variant' => 'flat'], self::CONFIRM_CAPABILITIES],
            [['protocol_version' => 2, 'runtime_variant' => 'vr'], self::CONFIRM_CAPABILITIES],
            [self::CONFIRM_EVENT, ['action.player_confirm']],
            [self::CONFIRM_EVENT, ['dialogue.turn_ownership']],
        ] as [$event, $capabilities]) {
            self::assertFalse(ActionEligibility::confirmAvailable($event, $capabilities));
        }
        foreach (ActionDefinitions::PLAYER_CONFIRM_CODES as $code) {
            $declaration = ActionRegistry::find($code);
            self::assertSame(ActionEligibility::CONFIRM_UNAVAILABLE, ActionEligibility::evaluate($declaration, ['confirm_available' => false])['reason'], $code);
            self::assertTrue(ActionEligibility::evaluate($declaration, ['confirm_available' => true])['eligible'], $code);
            self::assertFalse(ActionResolver::offerable($code, ['protocol_version' => 1], self::CONFIRM_CAPABILITIES), $code);
            self::assertTrue(ActionResolver::offerable($code, self::CONFIRM_EVENT, self::CONFIRM_CAPABILITIES), $code);

            $refused = ['outcome' => 'refused', 'reason' => 'binding_mismatch'];
            self::assertSame($refused, ActionReceipt::fromResult($declaration, ['status' => 'succeeded']), $code);
            self::assertSame($refused, ActionReceipt::fromResult($declaration, ['status' => 'succeeded', 'receipt' => ['outcome' => 'applied']]), $code);
            self::assertSame($refused, ActionReceipt::fromResult($declaration, ['status' => 'cancelled', 'receipt' => ActionReceipt::CONFIRMED]), $code);
            self::assertSame($refused, ActionReceipt::fromResult($declaration, ['status' => 'succeeded', 'receipt' => ['outcome' => 'done']]), $code);
            $applied = ActionReceipt::fromResult($declaration, ['status' => 'succeeded', 'receipt' => ActionReceipt::CONFIRMED]);
            self::assertSame(ActionReceipt::CONFIRMED, $applied, $code);
            self::assertTrue(ActionReceipt::confirms($applied));
            self::assertFalse(ActionReceipt::confirms($refused));
            $cancelled = ['outcome' => 'cancelled', 'reason' => 'player_cancel'];
            self::assertSame($cancelled, ActionReceipt::fromResult($declaration, ['status' => 'cancelled', 'receipt' => $cancelled]), $code);
        }
        // Ordinary actions: the status decides, and a receipt that contradicts it is ignored.
        $attack = ActionRegistry::find('Attack');
        self::assertSame(['outcome' => 'applied', 'reason' => null], ActionReceipt::fromResult($attack, ['status' => 'succeeded']));
        self::assertSame(['outcome' => 'applied', 'reason' => null], ActionReceipt::fromResult($attack, ['status' => 'succeeded', 'receipt' => ['outcome' => 'cancelled']]));
        self::assertSame(['outcome' => 'expired', 'reason' => 'expired'], ActionReceipt::fromResult($attack, ['status' => 'timed_out']));
        self::assertSame(['outcome' => 'refused', 'reason' => 'command_refused'],
            ActionReceipt::fromResult($attack, ['status' => 'rejected', 'receipt' => ['outcome' => 'refused', 'reason' => 'command_refused']]));
        $this->expectException(\InvalidArgumentException::class);
        ActionReceipt::validate(['outcome' => 'applied', 'reason' => 'player_cancel']);
    }

    // Probe: receipts render as <action_outcomes>, oldest first, at most four, closed codes only.
    public function testReceiptsRenderInActionOutcomes(): void
    {
        $newestFirst = [
            ['action' => 'Follow', 'outcome' => 'unknown', 'reason' => null],
            ['action' => 'SpawnCaps', 'outcome' => 'refused', 'reason' => 'confirm_unavailable'],
            ['action' => 'Barter', 'outcome' => 'cancelled', 'reason' => 'player_cancel'],
            ['action' => 'GiveCapsTo', 'outcome' => 'applied', 'reason' => null],
            ['action' => 'Follow', 'outcome' => 'refused', 'reason' => 'cooldown'],
            ['action' => 'Attack', 'outcome' => 'failed', 'reason' => null],
            ['action' => 'Inspect', 'outcome' => 'applied', 'reason' => null],
        ];
        $kept = NpcActionOutcomes::kept($newestFirst);
        self::assertSame(['Follow', 'GiveCapsTo', 'Barter', 'SpawnCaps'], array_column($kept, 'action'));
        $prompt = NpcActionOutcomes::prompt($kept);
        self::assertStringStartsWith("\n\n<action_outcomes>\nWhat the game reports about your own recent actions, oldest first.", $prompt);
        self::assertStringContainsString('<outcome>follow: did not happen (it was done too recently)</outcome>', $prompt);
        self::assertStringContainsString('<outcome>give caps to: happened</outcome>', $prompt);
        self::assertStringContainsString('<outcome>barter: was cancelled (the player cancelled it)</outcome>', $prompt);
        self::assertStringContainsString('<outcome>spawn caps: did not happen (the player could not be asked)</outcome>', $prompt);
        self::assertStringEndsWith("\n</action_outcomes>", $prompt);
        // Anything outside the vocabulary is left out; nothing left writes nothing.
        self::assertSame('', NpcActionOutcomes::prompt([
            ['action' => 'Talk', 'outcome' => 'applied', 'reason' => null],
            ['action' => 'Follow', 'outcome' => 'applied', 'reason' => 'player_cancel'],
            ['action' => 'Follow', 'outcome' => 'done', 'reason' => null],
            'junk',
        ]));
        self::assertSame('', NpcActionOutcomes::prompt(['a' => ['action' => 'Follow', 'outcome' => 'applied']]));
        self::assertSame('', NpcActionOutcomes::prompt(null));
    }

    public function testConfirmationSummaryIsTheDeclaredReturnMessage(): void
    {
        $spawn = ActionResolver::confirmation(ActionRegistry::find('SpawnCaps'), ['amount' => 100], 'Nora');
        self::assertSame(['mode' => 'player_confirm', 'summary' => 'Nora receives 100 caps.'], $spawn);
        $director = ActionResolver::confirmation(ActionRegistry::find('DirectorCommand'), ['instruction' => "Start\na storm"]);
        self::assertSame('Director: Start a storm', $director['summary']);
        $long = ActionResolver::confirmation(ActionRegistry::find('DirectorCommand'), ['instruction' => str_repeat('é', 400)]);
        self::assertSame(ActionResolver::CONFIRM_SUMMARY_MAX, mb_strlen($long['summary'], 'UTF-8'));
        self::assertStringEndsWith('...', $long['summary']);
        self::assertSame('the player receives 5 caps.', ActionResolver::confirmation(ActionRegistry::find('SpawnCaps'), ['amount' => 5])['summary']);
    }

    public function testTypedChoiceOptionsComeFromTheRegistry(): void
    {
        self::assertSame(
            [['id' => 'Follow', 'description' => 'Follow a target'], ['id' => 'Inspect', 'description' => 'Inspect']],
            ActionResolver::options(['Follow' => "Follow\na target", 'Talk' => 'Talk', 'Bogus' => 'Nothing', 'Inspect' => ''])
        );
        self::assertFalse(ActionResolver::offerable('Bogus', self::CONFIRM_EVENT, self::CONFIRM_CAPABILITIES));
        self::assertTrue(ActionResolver::offerable('Follow', ['protocol_version' => 1], []));
    }

    /** @return array<string, array<string, mixed>> The shipped catalog rows of data/core_action_seed.sql by code. */
    private static function seedRows(): array
    {
        require_once dirname(__DIR__, 2).'/managers/ActionsManager/Native/action_catalog.php';
        $sql = file_get_contents(dirname(__DIR__, 2).'/data/core_action_seed.sql');
        $json = static fn (string $value): array => json_decode(synthActionCatalogDecodeSqlQuotedText(preg_replace('/::jsonb$/', '', trim($value))), true);
        $rows = [];
        foreach (synthActionCatalogSplitSqlInsertTuples($sql) as $tuple) {
            $fields = synthActionCatalogSplitSqlTuple($tuple);
            $code = synthActionCatalogDecodeSqlQuotedText($fields[0]);
            $rows[$code] = [
                'action_name' => synthActionCatalogDecodeSqlQuotedText($fields[1]),
                'available_to_npc' => synthActionCatalogToBool($fields[4]),
                'available_to_followers' => synthActionCatalogToBool($fields[5]),
                'available_to_narrator' => synthActionCatalogToBool($fields[6]),
                'is_activated' => synthActionCatalogToBool($fields[7]),
                'metadata' => $json($fields[9]),
            ];
        }

        return $rows;
    }
}

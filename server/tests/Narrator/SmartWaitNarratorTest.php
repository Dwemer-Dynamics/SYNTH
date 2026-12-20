<?php

declare(strict_types=1);

namespace Synth\Tests\Narrator;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Core\DbManager\Dao\PrivateNarratorDao;
use Synth\Core\DbManager\Dao\PromptDao;
use Synth\Core\LlmDriver;
use Synth\Core\NarratorOutput;
use Synth\Drivers\Tts\TtsSynthesisInterface;
use Synth\Drivers\Tts\TtsWrapper;
use Synth\Managers\Narrator\PrivateNarratorManager;
use Synth\Managers\Narrator\PrivateNarratorProtocol;
use Synth\Managers\Narrator\PrivateNarratorTriggers;
use Synth\Managers\PromptManager\PromptDefaults;

require_once dirname(__DIR__, 2) . '/managers/Narrator/PrivateNarratorManager.php';

/**
 * Covers Smart Wait third-person grounding, prompt default refresh with override preservation,
 * combat-end cue wording and Home status copy.
 */
final class SmartWaitNarratorTest extends TestCase
{
    private const DEFINITION = 'nd-0123456789abcdef0123456789abcdef';
    private const OLD_SMART_WAIT_DEFAULT = 'The player just let wait.duration pass and wrote in wait.player_description what happens meanwhile. '
        . 'Narrate that stretch of time back to them in your own voice as a short lived-in scene: two to four past-tense sentences, '
        . 'addressed to the player as "you". Turn their description into moments rather than a summary: what they did, what they '
        . 'noticed, how the light, weather or sounds shifted as the time passed. Let anyone in wait.people_nearby appear only in '
        . 'small, believable moments that fit the description. End as the wait ends, with the player back in the present';
    private const OLD_COMBAT_OVER_DEFAULT = 'As their companion, make one brief in-character remark now that this recorded combat is over: {comment}';

    protected function tearDown(): void
    {
        HistoryEventDao::inject(null);
        PromptDao::inject(null);
    }

    public function testSmartWaitCueQueriesWindowFiltersNoiseAndSetsFixedThirdPersonRules(): void
    {
        $captured = null;
        $historyDao = new class($captured) extends HistoryEventDao {
            public function __construct(private mixed &$captured)
            {
            }

            public function smartWaitBeforeWait(array $event, int $fromGamets, int $toGamets, ?object $db = null, int $limit = 32): array
            {
                $this->captured = ['event' => $event, 'from' => $fromGamets, 'to' => $toGamets, 'limit' => $limit];

                // Newest first, matching SQL ORDER BY gamets DESC.
                return [
                    ['id' => 10, 'type' => 'world_event', 'data' => 'The player finished waiting.', 'party' => '{"input_event":{"kind":"mod_event","name":"wait_completed"}}', 'gamets' => 1000000],
                    ['id' => 9, 'type' => 'world_event', 'data' => 'Sole Survivor starts using the Cooking Station.', 'party' => '{"input_event":{"kind":"furniture_used"}}', 'gamets' => 999500],
                    ['id' => 8, 'type' => 'chat', 'data' => 'Piper: Stay by the fire. (talking to Sole Survivor)', 'party' => null, 'gamets' => 999000],
                    ['id' => 7, 'type' => 'chat', 'data' => 'Piper: Keep this secret. (whispering to Sole Survivor)', 'party' => null, 'gamets' => 998000],
                    ['id' => 6, 'type' => 'chat', 'data' => 'The Narrator: Private aside.', 'party' => null, 'gamets' => 997000],
                    ['id' => 5, 'type' => 'world_event', 'data' => 'Sole Survivor picks up Purified Water.', 'party' => '{"input_event":{"kind":"item_picked_up"}}', 'gamets' => 995000],
                    ['id' => 4, 'type' => 'world_event', 'data' => 'Sole Survivor uses the Red Button.', 'party' => '{"input_event":{"kind":"object_activated"}}', 'gamets' => 994000],
                    ['id' => 3, 'type' => 'chat', 'data' => 'DialogueGenericGreeting', 'party' => null, 'gamets' => 993000],
                    ['id' => 2, 'type' => 'infoaction', 'data' => '{"raw":"json"}', 'party' => null, 'gamets' => 992000],
                    ['id' => 1, 'type' => 'chat', 'data' => 'Piper: The rain started.', 'party' => null, 'gamets' => 990000],
                ];
            }
        };
        HistoryEventDao::inject($historyDao);
        $store = (object) ['rows' => []];
        PromptDao::inject($this->promptDaoDouble($store));

        $event = ['protocol_version' => 2, 'runtime_variant' => 'flat', 'session_id' => 'sess-1', 'generation' => 1, 'context_sequence' => 5];
        $context = [
            'player' => ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
            'target' => ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
            'payload' => [
                'playthrough_id' => 'pt-1',
                'world' => ['game_time_ticks' => 1833333, 'location' => 'Diamond City'],
                'audience' => [
                    ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
                    ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
                ],
            ],
        ];

        $cue = PrivateNarratorTriggers::cue(['kind' => 'smart_wait', 'hours' => 2, 'text' => 'Rain on the roof.'], $context, $event);

        $this->assertNotNull($captured);
        $this->assertSame(583333, $captured['from']);
        $this->assertSame(1000000, $captured['to']);
        $this->assertDoesNotMatchRegularExpression('/\byou(?:r|rs|rself)?\b/i', $cue['request']);
        $this->assertStringContainsString('third person', $cue['request']);
        $this->assertStringContainsString('Narrate in the third person only.', $cue['facts']);
        $this->assertStringContainsString('Never address the reader or use second-person pronouns.', $cue['facts']);
        $this->assertStringContainsString('Use wait.before_wait only for continuity.', $cue['facts']);
        $this->assertStringContainsString('Never retell them or reveal private conversations.', $cue['facts']);

        $wait = $this->extractWaitJson($cue['facts']);
        $this->assertSame('2 hours', $wait['duration']);
        $this->assertSame('Rain on the roof.', $wait['player_description']);
        $this->assertSame(['Piper'], $wait['people_nearby']);
        $this->assertSame([
            'Piper: The rain started.',
            'Sole Survivor picks up Purified Water.',
            'Piper: Stay by the fire. (talking to Sole Survivor)',
        ], $wait['before_wait']);
    }

    public function testBeforeWaitLinesEnforcesLineLimitAndTokenCharBudget(): void
    {
        $many = [];
        for ($i = 12; $i >= 1; $i--) {
            $many[] = ['type' => 'chat', 'data' => "Line {$i}", 'party' => null];
        }
        $kept = PrivateNarratorTriggers::beforeWaitLines($many);
        $this->assertSame(['Line 5', 'Line 6', 'Line 7', 'Line 8', 'Line 9', 'Line 10', 'Line 11', 'Line 12'], $kept);

        $long = [];
        for ($i = 8; $i >= 1; $i--) {
            $long[] = ['type' => 'chat', 'data' => "L{$i}:" . str_repeat('x', 600), 'party' => null];
        }
        $budgeted = PrivateNarratorTriggers::beforeWaitLines($long);
        // Each line clips to 500 chars; 6 lines = 3000 <= 3200 (800 tokens * 4), 7th would exceed 3200.
        $this->assertCount(6, $budgeted);
        $this->assertStringStartsWith('L3:', $budgeted[0]);
        $this->assertStringStartsWith('L8:', $budgeted[5]);
        $this->assertSame(500, mb_strlen($budgeted[0]));
        $this->assertLessThanOrEqual(3200, array_sum(array_map('mb_strlen', $budgeted)));
    }

    public function testSmartWaitTurnOmitsPrivateHistoryBackgroundSceneAndSecondPersonFraming(): void
    {
        $beforeWaitRows = [
            ['id' => 2, 'type' => 'chat', 'data' => 'Piper: Stay by the fire.', 'party' => null, 'gamets' => 999000],
            ['id' => 1, 'type' => 'chat', 'data' => 'Piper: The rain started.', 'party' => null, 'gamets' => 990000],
        ];
        HistoryEventDao::inject(new class($beforeWaitRows) extends HistoryEventDao {
            public function __construct(private readonly array $rows)
            {
            }

            public function smartWaitBeforeWait(array $event, int $fromGamets, int $toGamets, ?object $db = null, int $limit = 32): array
            {
                return $this->rows;
            }
        });
        $store = (object) ['rows' => [
            'narrator_smart_wait' => ['custom_prompt' => 'Describe the quiet rain in third person.', 'default_prompt' => self::OLD_SMART_WAIT_DEFAULT],
        ]];
        PromptDao::inject($this->promptDaoDouble($store));

        $smartMessages = $this->runTurn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'session_id' => 'sess-1',
            'generation' => 1,
            'context_sequence' => 5,
            'request_id' => 'req-sw',
            'turn_id' => 'turn-sw',
            'type' => 'narrator_turn',
            'capabilities' => [PrivateNarratorProtocol::CAPABILITY, PrivateNarratorProtocol::TRIGGER_CAPABILITY, PrivateNarratorProtocol::SMART_WAIT_CAPABILITY],
            'payload' => [
                'kind' => 'trigger',
                'definition_id' => self::DEFINITION,
                'state_id' => 1,
                'trigger' => ['kind' => 'smart_wait', 'hours' => 2, 'text' => 'Rain on the roof.'],
            ],
        ], expectPrivateContextReads: false);

        $this->assertCount(2, $smartMessages);
        $this->assertSame('system', $smartMessages[0]['role']);
        $this->assertSame('user', $smartMessages[1]['role']);
        $this->assertStringNotContainsString('speaks only to', $smartMessages[0]['content']);
        $this->assertStringNotContainsString('Nobody in the world can hear', $smartMessages[0]['content']);
        $this->assertStringNotContainsString('About Sole Survivor:', $smartMessages[0]['content']);
        $this->assertStringNotContainsString('Secret player background.', $smartMessages[0]['content']);
        $this->assertStringNotContainsString('Current scene:', $smartMessages[0]['content']);
        $this->assertStringNotContainsString('Private secret line.', $smartMessages[0]['content']);
        $this->assertStringContainsString('Narrate in the third person only.', $smartMessages[0]['content']);
        $this->assertStringContainsString('Never address the reader or use second-person pronouns.', $smartMessages[0]['content']);
        $this->assertStringContainsString('Never retell them or reveal private conversations.', $smartMessages[0]['content']);
        $this->assertSame('Describe the quiet rain in third person.', $smartMessages[1]['content']);
        $wait = $this->extractWaitJson($smartMessages[0]['content']);
        $this->assertSame(['Piper: The rain started.', 'Piper: Stay by the fire.'], $wait['before_wait'] ?? null);

        // Ordinary typed turn keeps private narrator history, player background, current scene and private-addressing framing.
        $typedMessages = $this->runTurn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'session_id' => 'sess-1',
            'generation' => 1,
            'context_sequence' => 5,
            'request_id' => 'req-typed',
            'turn_id' => 'turn-typed',
            'type' => 'narrator_turn',
            'capabilities' => [PrivateNarratorProtocol::CAPABILITY],
            'payload' => [
                'kind' => 'typed',
                'definition_id' => self::DEFINITION,
                'state_id' => 1,
                'text' => 'What do you make of this place?',
            ],
        ], expectPrivateContextReads: true);

        $this->assertCount(3, $typedMessages);
        $this->assertStringContainsString('speaks only to Sole Survivor', $typedMessages[0]['content']);
        $this->assertStringContainsString('About Sole Survivor: Secret player background.', $typedMessages[0]['content']);
        $this->assertStringContainsString('Current scene:', $typedMessages[0]['content']);
        $this->assertSame('Private secret line.', $typedMessages[1]['content']);
        $this->assertSame('What do you make of this place?', $typedMessages[2]['content']);
    }

    public function testPromptDefaultsRefreshesRetiredDefaultsAndPreservesCustomOverride(): void
    {
        $store = (object) ['rows' => [
            'narrator_smart_wait' => ['custom_prompt' => null, 'default_prompt' => self::OLD_SMART_WAIT_DEFAULT],
            'npc_combat_over_comment' => ['custom_prompt' => null, 'default_prompt' => self::OLD_COMBAT_OVER_DEFAULT],
        ]];
        PromptDao::inject($this->promptDaoDouble($store));

        $smartWait = PromptDefaults::effective('narrator_smart_wait');
        $this->assertStringContainsString('third person', $smartWait);
        $this->assertDoesNotMatchRegularExpression('/\byou(?:r|rs|rself)?\b/i', $smartWait);
        $this->assertSame($smartWait, $store->rows['narrator_smart_wait']['default_prompt']);
        $this->assertNull($store->rows['narrator_smart_wait']['custom_prompt']);

        $combat = PromptDefaults::effective('npc_combat_over_comment');
        $this->assertStringContainsString('{comment}', $combat);
        $this->assertStringContainsString('Avoid announcing the lull', $combat);
        $this->assertSame($combat, $store->rows['npc_combat_over_comment']['default_prompt']);

        // A user custom override survives both effective() and seedMissing() default refresh.
        $overrideStore = (object) ['rows' => [
            'narrator_smart_wait' => ['custom_prompt' => 'Custom wait wording.', 'default_prompt' => self::OLD_SMART_WAIT_DEFAULT],
        ]];
        PromptDao::inject($this->promptDaoDouble($overrideStore));
        $this->assertSame('Custom wait wording.', PromptDefaults::effective('narrator_smart_wait'));
        PromptDefaults::seedMissing();
        $this->assertSame('Custom wait wording.', $overrideStore->rows['narrator_smart_wait']['custom_prompt']);
        $this->assertStringContainsString('third person', (string) $overrideStore->rows['narrator_smart_wait']['default_prompt']);
        $this->assertSame('Custom wait wording.', PromptDefaults::effective('narrator_smart_wait'));
    }

    public function testHomeStatusCopyUsesAllSystemsNominal(): void
    {
        $homeJs = file_get_contents(dirname(__DIR__, 2) . '/ui/assets/home.js');
        $homeTwig = file_get_contents(dirname(__DIR__, 2) . '/ui/templates/home.twig');
        $this->assertIsString($homeJs);
        $this->assertIsString($homeTwig);
        $this->assertStringContainsString("'All Systems Nominal'", $homeJs);
        $this->assertStringNotContainsString('All systems go', $homeJs);
        $this->assertStringContainsString('assets/home.js?v=nominal-1', $homeTwig);
    }

    /** @return list<array{role: string, content: string}> */
    private function runTurn(array $event, bool $expectPrivateContextReads): array
    {
        $capturedMessages = [];
        $repository = $this->createMock(PrivateNarratorDao::class);
        $repository->method('lane')->willReturn(['state_id' => 1, 'playthrough_id' => 'pt-1']);
        $repository->method('state')->willReturn([
            'state_id' => 1,
            'applied' => [self::DEFINITION => 10],
            'persona_heads' => [self::DEFINITION => 50],
            'objects' => [],
            'selected' => self::DEFINITION,
            'transcript_head' => 50,
        ]);
        $repository->method('revision')->willReturn([
            'definition_id' => self::DEFINITION,
            'revision_id' => 10,
            'name' => 'The Chronicler',
            'voice' => 'TheNarrator',
            'profile_id' => 1,
            'personality' => 'Observant',
            'background' => 'Chronicles the Commonwealth.',
            'style' => 'Dry',
            'edit_generation' => 1,
            'scope' => 'narrator',
            'narrator_actions_enabled' => false,
        ]);
        $repository->method('profile')->willReturn([
            'profile' => ['id' => 1],
            'connector' => ['id' => 1, 'name' => 'mock'],
        ]);
        $repository->method('library')->willReturn([]);
        $repository->method('transcriptPage')->willReturn([[], null]);
        $repository->method('recordInput')->willReturn(2);
        $repository->method('recordGenerated');
        if ($expectPrivateContextReads) {
            $repository->expects($this->once())->method('transcript')->willReturn([
                ['role' => 'player', 'definition_id' => self::DEFINITION, 'speaker_name' => 'Sole Survivor', 'text' => 'Private secret line.'],
            ]);
            $repository->expects($this->once())->method('playerBackground')->willReturn('Secret player background.');
        } else {
            $repository->expects($this->never())->method('transcript');
            $repository->expects($this->never())->method('playerBackground');
        }

        $llm = $this->createMock(LlmDriver::class);
        $llm->method('supports')->willReturn(true);
        $llm->method('stream')->willReturnCallback(static function (array $connector, array $messages, callable $onDelta) use (&$capturedMessages): void {
            $capturedMessages = $messages;
            $onDelta('The rain drummed steadily across the corrugated roof while the hours slipped past.');
        });

        $speechDriver = $this->createMock(TtsSynthesisInterface::class);
        $speechDriver->method('settings')->willReturn(['LLM_LANG' => '']);
        $speechDriver->method('synthesize')->willReturn(['audio_b64' => '', 'duration_ms' => 100]);
        $speech = new TtsWrapper($speechDriver);

        $output = $this->createMock(NarratorOutput::class);
        $output->expects($this->never())->method('terminal');
        $output->expects($this->never())->method('fail');
        $output->expects($this->once())->method('complete');

        $context = [
            'player' => ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
            'target' => ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
            'payload' => [
                'playthrough_id' => 'pt-1',
                'world' => ['game_time_ticks' => 1833333, 'location' => 'Diamond City', 'weather' => 'Rain'],
                'audience' => [['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper']],
            ],
        ];

        $manager = new PrivateNarratorManager($repository, $llm, $speech, $output, static fn (): string => '', static fn (): array => $context);
        // Install narrator settings for Smart Wait admission without touching the database.
        $settingsProp = new \ReflectionProperty(PrivateNarratorManager::class, 'settings');
        $settingsProp->setValue($manager, ['enabled' => true, 'smart_wait_enabled' => true]);
        $turn = new \ReflectionMethod(PrivateNarratorManager::class, 'turn');
        $turn->invoke($manager, $event);

        return $capturedMessages;
    }

    /** @return array<string, mixed> */
    private function extractWaitJson(string $text): array
    {
        $this->assertSame(1, preg_match('/<wait>\n[^\n]+\n(\{[^\n]+\})\n/u', $text, $match));
        $decoded = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function promptDaoDouble(object $store): PromptDao
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturnCallback(static function (string $sql, array $params = []) use ($store): array|false {
            $key = strval($params[0] ?? '');

            return $store->rows[$key] ?? false;
        });
        $connection->method('fetchAllAssociative')->willReturnCallback(static function (string $sql, array $params = []) use ($store): array {
            $out = [];
            foreach ($params as $key) {
                $k = strval($key);
                if (isset($store->rows[$k])) {
                    $out[] = ['prompt_key' => $k, 'description' => $store->rows[$k]['description'] ?? ''] + $store->rows[$k];
                }
            }

            return $out;
        });
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params = []) use ($store): int {
            if (str_contains($sql, 'INSERT INTO public.core_prompt')) {
                [$key, $default, $description] = [strval($params[0]), strval($params[1]), strval($params[2])];
                $custom = $store->rows[$key]['custom_prompt'] ?? null;
                $store->rows[$key] = ['custom_prompt' => $custom, 'default_prompt' => $default, 'description' => $description];
            }

            return 1;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return PromptDao::using($em);
    }
}

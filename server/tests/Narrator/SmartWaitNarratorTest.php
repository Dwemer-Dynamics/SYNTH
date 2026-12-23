<?php

declare(strict_types=1);

namespace Synth\Tests\Narrator;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/Narrator/PrivateNarratorManager.php';

/**
 * Covers Smart Wait third-person grounding, nearby NPC memory publication and isolation,
 * prompt default refresh with override preservation, combat-end cue wording and Home status copy.
 */
final class SmartWaitNarratorTest extends \DatabaseTestCase
{
    private const DEFINITION = 'nd-0123456789abcdef0123456789abcdef';
    private const OLD_SMART_WAIT_DEFAULT = 'The player just let wait.duration pass and wrote in wait.player_description what happens meanwhile. '
        . 'Narrate that stretch of time back to them in your own voice as a short lived-in scene: two to four past-tense sentences, '
        . 'addressed to the player as "you". Turn their description into moments rather than a summary: what they did, what they '
        . 'noticed, how the light, weather or sounds shifted as the time passed. Let anyone in wait.people_nearby appear only in '
        . 'small, believable moments that fit the description. End as the wait ends, with the player back in the present';
    private const OLD_COMBAT_OVER_DEFAULT = 'As their companion, make one brief in-character remark now that this recorded combat is over: {comment}';

    public function tearDown(): void
    {
        HistoryEventDao::inject(null);
        PromptDao::inject(null);
        parent::tearDown();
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

    public function testPeopleNearbyEntriesDeduplicatesExcludesPlayerAndLegacyNarratorAndMatchesWaitPrompt(): void
    {
        $store = (object) ['rows' => []];
        PromptDao::inject($this->promptDaoDouble($store));

        $audience = [
            ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
            ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
            ['form_id' => '0x00090001', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'The Narrator'],
            ['form_id' => '0x00090002', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'the narrator'],
            ['form_id' => '0x00090003', 'origin_plugin' => 'Fallout4.esm', 'display_name' => '   '],
        ];
        for ($i = 2; $i <= 14; $i++) {
            $audience[] = [
                'form_id' => sprintf('0x000800%02X', $i),
                'origin_plugin' => 'Fallout4.esm',
                'display_name' => sprintf('Companion %02d', $i),
            ];
        }
        $context = [
            'player' => ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'pt-1', 'display_name' => 'Sole Survivor'],
            'target' => ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Piper'],
            'payload' => [
                'playthrough_id' => 'pt-1',
                'world' => ['game_time_ticks' => 1833333, 'location' => 'Diamond City'],
                'audience' => $audience,
            ],
        ];

        $entries = PrivateNarratorTriggers::peopleNearbyEntries($context);
        $this->assertCount(12, $entries);
        $this->assertSame('Piper', $entries[0]['display_name']);
        $this->assertSame('0x00002F1F', $entries[0]['form_id']);
        $this->assertSame('Fallout4.esm', $entries[0]['origin_plugin']);
        $this->assertSame('pt-1', $entries[0]['playthrough_id']);
        $this->assertSame('Companion 12', $entries[11]['display_name']);

        $cue = PrivateNarratorTriggers::cue(['kind' => 'smart_wait', 'hours' => 1, 'text' => 'Checked gear.'], $context);
        $wait = $this->extractWaitJson($cue['facts']);
        $expectedNames = array_column($entries, 'display_name');
        $expectedNames[] = '2 more';
        $this->assertSame($expectedNames, $wait['people_nearby']);
    }

    public function testSmartWaitTurnPassesResolvedMemoryToRecordGeneratedAndOmitsWhenNoNearbyNpcs(): void
    {
        $store = (object) ['rows' => []];
        PromptDao::inject($this->promptDaoDouble($store));

        $capturedMemory = 'unset';
        $this->runTurn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'session_id' => 'sess-1',
            'generation' => 1,
            'context_sequence' => 5,
            'request_id' => 'req-sw-mem',
            'turn_id' => 'turn-sw-mem',
            'type' => 'narrator_turn',
            'capabilities' => [PrivateNarratorProtocol::CAPABILITY, PrivateNarratorProtocol::TRIGGER_CAPABILITY, PrivateNarratorProtocol::SMART_WAIT_CAPABILITY],
            'payload' => [
                'kind' => 'trigger',
                'definition_id' => self::DEFINITION,
                'state_id' => 1,
                'trigger' => ['kind' => 'smart_wait', 'hours' => 2, 'text' => 'Private note about waiting.'],
            ],
        ], expectPrivateContextReads: false, actorIds: [
            '0x00000014' => 10,
            '0x00002F1F' => 21,
        ], capturedSmartWaitMemory: $capturedMemory);

        $this->assertSame([
            'hearer_ids' => [21],
            'recipient_names' => ['Piper'],
            'gamets' => 1833333,
            'location' => 'Diamond City',
        ], $capturedMemory);

        // Zero nearby NPCs (only player and legacy Narrator) passes null memory.
        $emptyMemory = 'unset';
        $this->runTurn([
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'session_id' => 'sess-1',
            'generation' => 1,
            'context_sequence' => 5,
            'request_id' => 'req-sw-none',
            'turn_id' => 'turn-sw-none',
            'type' => 'narrator_turn',
            'capabilities' => [PrivateNarratorProtocol::CAPABILITY, PrivateNarratorProtocol::TRIGGER_CAPABILITY, PrivateNarratorProtocol::SMART_WAIT_CAPABILITY],
            'payload' => [
                'kind' => 'trigger',
                'definition_id' => self::DEFINITION,
                'state_id' => 1,
                'trigger' => ['kind' => 'smart_wait', 'hours' => 1, 'text' => 'Alone at the campfire.'],
            ],
        ], expectPrivateContextReads: false, actorIds: [
            '0x00000014' => 10,
            '0x00090001' => 99,
        ], contextOverride: [
            'player' => ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
            'target' => null,
            'payload' => [
                'playthrough_id' => 'pt-1',
                'world' => ['game_time_ticks' => 1833333, 'location' => 'Sanctuary'],
                'audience' => [
                    ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'Sole Survivor'],
                    ['form_id' => '0x00090001', 'origin_plugin' => 'Fallout4.esm', 'display_name' => 'The Narrator'],
                ],
            ],
        ], capturedSmartWaitMemory: $emptyMemory);

        $this->assertNull($emptyMemory);
    }

    public function testSmartWaitNpcMemoryEndToEndOnPg17(): void
    {
        $serverRoot = dirname(__DIR__, 2);
        $childCode = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            require_once $argv[1] . '/lib/autoload.php';
            require_once $argv[1] . '/lib/runtime_bootstrap.php';
            require_once $argv[1] . '/core/dbmanager/legacy_session.php';
            require_once $argv[1] . '/managers/ListenerManager/Native/synth_ingress.php';
            require_once $argv[1] . '/managers/MessageHandler/Native/synth_protocol_state.php';
            require_once $argv[1] . '/managers/Narrator/PrivateNarratorManager.php';

            use Synth\Core\DbManager\Dao\ContextHistoryDao;
            use Synth\Core\DbManager\Dao\PrivateNarratorDao;
            use Synth\Core\DbManager\Dao\SaveDao;
            use Synth\Core\LlmDriver;
            use Synth\Core\NarratorOutput;
            use Synth\Drivers\Tts\TtsSynthesisInterface;
            use Synth\Drivers\Tts\TtsWrapper;
            use Synth\Managers\Narrator\PrivateNarratorManager;
            use Synth\Managers\Narrator\PrivateNarratorProtocol;

            $assert = static function (bool $cond, string $msg): void {
                if (!$cond) {
                    fwrite(STDERR, "ASSERTION FAILED: {$msg}\n");
                    exit(1);
                }
            };

            $db = new sql();
            \Synth\Bootstrap::set('db', $db);
            $conn = $db->getCatalogueSqlConnection();

            // Seed a valid narrator definition, revision, profile, connector and narrator settings.
            $connectorRow = $db->fetchOne('SELECT id FROM public.core_llm_connector ORDER BY id LIMIT 1');
            $connectorId = intval($connectorRow['id'] ?? 0);
            if ($connectorId < 1) {
                $ins = pg_query($conn, "INSERT INTO public.core_llm_connector (label, driver, model) VALUES ('SmartWaitTest', 'openrouterjson', 'test-model') RETURNING id");
                $connectorId = intval(pg_fetch_assoc($ins)['id']);
            }
            $profileRow = $db->fetchOne('SELECT id FROM public.core_profiles ORDER BY id LIMIT 1');
            $profileId = intval($profileRow['id'] ?? 0);
            $assert($profileId > 0, 'seed profile missing');
            pg_query_params($conn, 'UPDATE public.core_profiles SET llm_primary_id = $1 WHERE id = $2', [$connectorId, $profileId]);

            $definitionId = 'nd-a1060100a1060100a1060100a1060100';
            pg_query_params($conn, "INSERT INTO public.core_narrator_definition (definition_id, scope) VALUES ($1, 'narrator')", [$definitionId]);
            $revRes = pg_query_params($conn, "INSERT INTO public.core_narrator_definition_revision
                (definition_id, name, voice, profile_id, personality, background, style, narrator_actions_enabled)
                VALUES ($1, 'The Chronicler', 'TheNarrator', $2, 'Observant', 'Chronicles the Commonwealth.', 'Dry', false)
                RETURNING revision_id", [$definitionId, $profileId]);
            $assert($revRes !== false, 'failed to insert narrator revision');

            $db->upsertRowOnConflict('core_config_setting', [
                'scope' => 'narrator', 'config_key' => 'enabled', 'config_value' => 'true', 'description' => 'test',
            ], 'scope, config_key');
            $db->upsertRowOnConflict('core_config_setting', [
                'scope' => 'narrator', 'config_key' => 'smart_wait_enabled', 'config_value' => 'true', 'description' => 'test',
            ], 'scope, config_key');

            $playthrough = 'save:sw:a106-1';
            $sessionId = 'sess:sw:a106-1';
            $caps = [
                'dialogue.text',
                'dialogue.turn_ownership',
                'context.saved_anchor',
                PrivateNarratorProtocol::CAPABILITY,
                PrivateNarratorProtocol::TRIGGER_CAPABILITY,
                PrivateNarratorProtocol::SMART_WAIT_CAPABILITY,
            ];
            $makeBase = static fn (int $generation): array => [
                'schema' => 'synth.event.v2',
                'protocol_version' => 2,
                'session_id' => $sessionId,
                'generation' => $generation,
                'game' => 'fo4',
                'runtime_variant' => 'flat',
                'client_version' => '0.1.0',
                'runtime_version' => '1.11.240',
                'capabilities' => $caps,
            ];

            $player = ['form_id' => '0x00000014', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Sole Survivor'];
            $piper = ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Piper'];
            $cait = ['form_id' => '0x00079305', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Cait'];
            $preston = ['form_id' => '0x0001A4D7', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'Preston Garvey'];
            $legacyNarrator = ['form_id' => '0x00099999', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => $playthrough, 'display_name' => 'The Narrator'];

            $claimContext = static function (array $base, string $reqId, int $seq, ?array $target, array $audience, int $ticks, string $location, ?array $loaded = null) use ($db, $playthrough, $player, $assert): void {
                $payload = [
                    'playthrough_id' => $playthrough,
                    'snapshot_sequence' => $seq,
                    'player' => $player,
                    'audience' => $audience,
                    'world' => ['location' => $location, 'game_time_ticks' => $ticks],
                    'active_quests' => [],
                    'nearby_items' => [],
                    'points_of_interest' => [],
                ];
                if ($target !== null) {
                    $payload['target'] = $target;
                }
                if ($loaded !== null) {
                    $payload['loaded_context'] = $loaded;
                }
                $claim = synth_protocol_claim_request($db, $base + [
                    'type' => 'context',
                    'request_id' => $reqId,
                    'turn_id' => 'turn:' . $reqId,
                    'context_sequence' => 0,
                    'payload' => $payload,
                ]);
                $assert(($claim['status'] ?? '') === 'accepted', "context {$reqId} claim failed");
            };

            $runManager = static function (array $event, string $replyText) use ($db, $assert): array {
                $claim = synth_protocol_claim_request($db, $event, true);
                $assert(($claim['status'] ?? '') === 'accepted', "claim failed for {$event['request_id']}");
                $owner = $claim['owner'];
                $emitted = [];
                $output = new class($emitted) implements NarratorOutput {
                    public bool $completed = false;
                    public ?string $terminal = null;
                    public ?string $failed = null;
                    public function __construct(private array &$emitted) {}
                    public function assertActive(): void {}
                    public function allocateLine(): string { return 'dialogue:1'; }
                    public function dialogue(string $suffix, string $lineId, array $payload): void {}
                    public function emit(string $type, string $suffix, array $payload): void {
                        $this->emitted[] = ['type' => $type, 'payload' => $payload];
                    }
                    public function complete(): ?string { $this->completed = true; return 'complete'; }
                    public function terminal(string $code, string $detail = ''): void { $this->terminal = $code; }
                    public function fail(string $code, string $detail): void { $this->failed = "{$code}:{$detail}"; }
                    public function reject(string $reason): void { $this->terminal = $reason; }
                };
                $llm = new class($replyText) implements LlmDriver {
                    public function __construct(private string $reply) {}
                    public function supports(array $connector): bool { return true; }
                    public function stream(array $connector, array $messages, callable $onText): void {
                        $onText($this->reply);
                    }
                };
                $tts = new TtsWrapper(new class implements TtsSynthesisInterface {
                    public function getName(): string { return 'mock-tts'; }
                    public function settings(array $npcRow, array $profile): ?array { return ['LLM_LANG' => '']; }
                    public function queue(array $speaker, string $lineId, string $text, array $settings): string { return 'mock-key'; }
                    public function synthesize(string $speaker, string $lineId, string $text, array $settings, array $correlation): array {
                        return ['audio_b64' => '', 'duration_ms' => 100];
                    }
                });
                $dao = new PrivateNarratorDao($db, $owner);
                $manager = new PrivateNarratorManager(
                    $dao,
                    $llm,
                    $tts,
                    $output,
                    static fn (): string => '',
                    static fn (): array => synth_protocol_original_context($db, $event) ?? []
                );
                $manager->handle($event);
                $assert($output->terminal === null, "unexpected terminal for {$event['request_id']}: " . strval($output->terminal));
                $assert($output->failed === null, "unexpected fail for {$event['request_id']}: " . strval($output->failed));
                $assert($output->completed === true, "did not complete {$event['request_id']}");
                return ['emitted' => $emitted, 'dao' => $dao, 'owner' => $owner];
            };

            $readLegacyDialogue = static function (array $event, string $actor) use ($db): array {
                $parts = [
                    'history_prefix' => synth_protocol_history_cte($db, $event, $actor, responseRoles: true),
                    'conversation_rank' => null,
                    'identity_columns' => ',delivery_state,history_event_id,utterance_id,reader_identity_id,reader_player_id,speaker_identity_id,response_role,response_actor_identity_id',
                    'history_source' => 'native_history',
                    'visible_chat_state_sql' => "COALESCE(delivery_state,'spoken') IN ('emitted','spoken','presented')",
                    'remove_books' => '',
                    'sql_filter' => '',
                    'ext_sql_filter1' => '',
                    'ext_sql_filter2' => '',
                    'actor_filter' => false,
                    'limit' => 50,
                ];
                return (new ContextHistoryDao($db))->dialogueRows($actor, $parts);
            };

            $base1 = $makeBase(1);
            $assert(synth_protocol_claim_request($db, $base1 + [
                'type' => 'init', 'request_id' => 'req:init-1', 'turn_id' => 'turn:init-1',
                'context_sequence' => 0, 'payload' => ['locale' => 'en-US'],
            ])['status'] === 'accepted', 'init-1 failed');

            // Context 1 (pre-wait save anchor): Piper, Cait, Preston all present before the wait.
            $claimContext($base1, 'req:ctx-1', 1, $piper, [$piper, $cait, $preston], 1000000, 'Diamond City Market');

            // Select our private narrator definition on this lane.
            $selectRes = $runManager($base1 + [
                'type' => 'narrator_command',
                'request_id' => 'req:select-1',
                'turn_id' => 'turn:select-1',
                'context_sequence' => 1,
                'payload' => ['action' => 'select', 'definition_id' => $definitionId],
            ], '');
            $stateId = intval($selectRes['emitted'][0]['payload']['state_id'] ?? 0);
            $assert($stateId > 0, 'narrator select did not return state_id');

            // Context 2 (wait end): Piper (target) and Cait (audience) + legacy Narrator nearby; Preston ABSENT.
            $claimContext($base1, 'req:ctx-2', 2, $piper, [$piper, $cait, $legacyNarrator], 1833333, 'Diamond City Market');

            $playerSecret = 'PRIVATE_PLAYER_SECRET_WAIT_DESCRIPTION_999';
            $narratorAccount = 'A steady drizzle drummed on the corrugated awnings of Diamond City Market while Piper and Cait checked their packs in quiet company.';

            $swEvent = $base1 + [
                'type' => 'narrator_turn',
                'request_id' => 'req:sw-1',
                'turn_id' => 'turn:sw-1',
                'context_sequence' => 2,
                'payload' => [
                    'kind' => 'trigger',
                    'definition_id' => $definitionId,
                    'state_id' => $stateId,
                    'trigger' => ['kind' => 'smart_wait', 'hours' => 2.0, 'text' => $playerSecret],
                ],
            ];
            $swRes = $runManager($swEvent, $narratorAccount);

            // Resolve actor identity IDs to assert exact hearer scoping.
            $piperId = $swRes['dao']->actorIdentityId($piper['form_id'], $piper['origin_plugin'], $playthrough);
            $caitId = $swRes['dao']->actorIdentityId($cait['form_id'], $cait['origin_plugin'], $playthrough);
            $assert($piperId > 0 && $caitId > 0, 'failed to resolve Piper/Cait identity IDs');

            // Verify exact stored rows for req:sw-1.
            $ctxRows = $db->fetchAll("SELECT type, data, people, location, gamets, party, delivery_state
                FROM public.core_context_event WHERE synth_session_id = 'sess:sw:a106-1' AND synth_request_id = 'req:sw-1'");
            $assert(count($ctxRows) === 1, 'expected 1 core_context_event row, got ' . count($ctxRows));
            $assert($ctxRows[0]['type'] === 'infoaction', 'unexpected type: ' . $ctxRows[0]['type']);
            $assert($ctxRows[0]['data'] === $narratorAccount, 'stored data mismatch');
            $assert($ctxRows[0]['people'] === '|Piper|Cait|', 'unexpected people token: ' . $ctxRows[0]['people']);
            $assert($ctxRows[0]['location'] === 'Diamond City Market', 'unexpected location: ' . $ctxRows[0]['location']);
            $assert(intval($ctxRows[0]['gamets']) === 1833333, 'unexpected gamets: ' . $ctxRows[0]['gamets']);
            $assert($ctxRows[0]['delivery_state'] === 'emitted', 'unexpected delivery_state: ' . $ctxRows[0]['delivery_state']);
            $partyDecoded = json_decode((string) $ctxRows[0]['party'], true, flags: JSON_THROW_ON_ERROR);
            $assert($partyDecoded === ['source' => 'smart_wait', 'request_id' => 'req:sw-1'], 'unexpected party JSON');

            $histRows = $db->fetchAll("SELECT event_payload FROM public.core_history_event
                WHERE session_id = 'sess:sw:a106-1' AND generation = 1 AND request_id = 'req:sw-1'");
            $assert(count($histRows) === 1, 'expected 1 core_history_event row, got ' . count($histRows));
            $histPayload = json_decode((string) $histRows[0]['event_payload'], true, flags: JSON_THROW_ON_ERROR);
            $assert(($histPayload['synth_smart_wait_source'] ?? null) === 'smart_wait', 'missing synth_smart_wait_source');
            $assert(($histPayload['synth_dialogue_hearer_ids'] ?? null) === [$piperId, $caitId], 'unexpected hearer ids');

            // (c) Player's typed wait description NEVER enters core_context_event or core_history_event.
            $secretInCtx = $db->fetchOne("SELECT count(*) AS n FROM public.core_context_event WHERE data LIKE '%PRIVATE_PLAYER_SECRET_WAIT_DESCRIPTION_999%'");
            $secretInHist = $db->fetchOne("SELECT count(*) AS n FROM public.core_history_event WHERE event_payload::text LIKE '%PRIVATE_PLAYER_SECRET_WAIT_DESCRIPTION_999%'");
            $assert(intval($secretInCtx['n']) === 0 && intval($secretInHist['n']) === 0, 'player typed wait description leaked into NPC history tables');

            // (e) Replay / duplicate writes at most one row.
            $cancelledOnReplay = false;
            try {
                $swRes['dao']->recordGenerated($narratorAccount, null, [
                    'hearer_ids' => [$piperId, $caitId],
                    'recipient_names' => ['Piper', 'Cait'],
                    'gamets' => 1833333,
                    'location' => 'Diamond City Market',
                ]);
            } catch (\SYNTHProtocolCancelled) {
                $cancelledOnReplay = true;
            }
            $assert($cancelledOnReplay, 'expected SYNTHProtocolCancelled on duplicate recordGenerated');

            // Even if pending state is re-armed for the same (session_id, generation, request_id), NOT EXISTS prevents a second row.
            pg_query_params($conn, "UPDATE public.core_narrator_pending_output SET state = 'pending' WHERE session_id = $1 AND request_id = $2", [$sessionId, 'req:sw-1']);
            $swRes['dao']->recordGenerated($narratorAccount, null, [
                'hearer_ids' => [$piperId, $caitId],
                'recipient_names' => ['Piper', 'Cait'],
                'gamets' => 1833333,
                'location' => 'Diamond City Market',
            ]);
            $dupCtxCount = intval($db->fetchOne("SELECT count(*) AS n FROM public.core_context_event WHERE synth_session_id = 'sess:sw:a106-1' AND synth_request_id = 'req:sw-1'")['n']);
            $dupHistCount = intval($db->fetchOne("SELECT count(*) AS n FROM public.core_history_event WHERE session_id = 'sess:sw:a106-1' AND generation = 1 AND request_id = 'req:sw-1'")['n']);
            $assert($dupCtxCount === 1 && $dupHistCount === 1, "idempotency failed: ctx={$dupCtxCount}, hist={$dupHistCount}");

            // Coexistence guard: an emitted infoaction with empty party = '' must not crash SaveDao::conversationRows().
            pg_query_params($conn, "WITH pub AS (
                INSERT INTO public.core_context_event
                    (type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                     synth_session_id, synth_generation, synth_context_sequence, synth_request_id)
                VALUES ('infoaction', 'Unrelated non-json infoaction.', $1, 1833334, $2, $2, '|Piper|', 'Diamond City Market', '', 'emitted', $3, 1, 2, 'req:other-info')
                RETURNING *
            ) INSERT INTO public.core_history_event (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
            SELECT synth_session_id, synth_generation, synth_context_sequence, synth_request_id, sess, rowid, to_jsonb(pub) FROM pub",
                [$playthrough, time(), $sessionId]);

            // Post-wait contexts 3 (Piper), 4 (Cait), 5 (Preston Garvey) advance history_event_id frontier past req:sw-1.
            $claimContext($base1, 'req:ctx-3', 3, $piper, [$piper, $cait, $preston], 1833400, 'Diamond City Market');
            $claimContext($base1, 'req:ctx-4', 4, $cait, [$piper, $cait, $preston], 1833410, 'Diamond City Market');
            $claimContext($base1, 'req:ctx-5', 5, $preston, [$piper, $cait, $preston], 1833420, 'Diamond City Market');

            $saveDao = new SaveDao($db);

            // (a) Nearby NPCs (Piper and Cait) see the account in BOTH ContextHistoryDao::dialogueRows() and SaveDao::conversationRows().
            foreach ([['ctx' => 3, 'name' => 'Piper'], ['ctx' => 4, 'name' => 'Cait']] as $reader) {
                $readEvent = $base1 + [
                    'type' => 'input_text',
                    'request_id' => 'req:read-' . $reader['ctx'],
                    'turn_id' => 'turn:read-' . $reader['ctx'],
                    'context_sequence' => $reader['ctx'],
                    'payload' => ['text' => 'What did we do while waiting?', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
                ];
                $legacyRows = $readLegacyDialogue($readEvent, $reader['name']);
                $matchedLegacy = array_values(array_filter($legacyRows, static fn (array $r): bool => ($r['type'] ?? '') === 'infoaction' && ($r['data'] ?? '') === $narratorAccount));
                $assert(count($matchedLegacy) === 1, "{$reader['name']} did not see Smart Wait account in ContextHistoryDao::dialogueRows()");
                $assert(($matchedLegacy[0]['subtype'] ?? '') === 'CONTEXTI', "{$reader['name']} Smart Wait subtype mismatch");

                $nativeRows = $saveDao->conversationRows($readEvent, $reader['name'], ['emitted', 'spoken', 'presented'], 20);
                $matchedNative = array_values(array_filter($nativeRows, static fn (array $r): bool => ($r['type'] ?? '') === 'infoaction' && ($r['data'] ?? '') === $narratorAccount));
                $assert(count($matchedNative) === 1, "{$reader['name']} did not see Smart Wait account in SaveDao::conversationRows()");
                $assert(intval($matchedNative[0]['own']) === 0, "{$reader['name']} Smart Wait row had own != 0");
                // Non-Smart-Wait infoaction must not enter SaveDao::conversationRows().
                $unrelatedNative = array_values(array_filter($nativeRows, static fn (array $r): bool => ($r['data'] ?? '') === 'Unrelated non-json infoaction.'));
                $assert($unrelatedNative === [], 'unrelated infoaction leaked into SaveDao::conversationRows()');
            }

            // (b) Absent NPC (Preston Garvey) sees NOTHING in either reader.
            $prestonEvent = $base1 + [
                'type' => 'input_text',
                'request_id' => 'req:read-preston',
                'turn_id' => 'turn:read-preston',
                'context_sequence' => 5,
                'payload' => ['text' => 'What happened earlier?', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $prestonLegacy = array_values(array_filter($readLegacyDialogue($prestonEvent, 'Preston Garvey'), static fn (array $r): bool => ($r['data'] ?? '') === $narratorAccount));
            $prestonNative = $saveDao->conversationRows($prestonEvent, 'Preston Garvey', ['emitted', 'spoken', 'presented'], 20);
            $assert($prestonLegacy === [], 'absent Preston saw Smart Wait in ContextHistoryDao::dialogueRows()');
            $assert($prestonNative === [], 'absent Preston saw Smart Wait in SaveDao::conversationRows()');

            // (d) Zero nearby NPCs (only player + legacy Narrator) writes ZERO rows.
            $laneRow = $db->fetchOne("SELECT state_id FROM public.core_narrator_lane_head WHERE session_id = 'sess:sw:a106-1' AND generation = 1");
            $currentStateId = intval($laneRow['state_id']);
            $claimContext($base1, 'req:ctx-6', 6, null, [$player, $legacyNarrator], 2100000, 'Sanctuary Hills');
            $runManager($base1 + [
                'type' => 'narrator_turn',
                'request_id' => 'req:sw-empty',
                'turn_id' => 'turn:sw-empty',
                'context_sequence' => 6,
                'payload' => [
                    'kind' => 'trigger',
                    'definition_id' => $definitionId,
                    'state_id' => $currentStateId,
                    'trigger' => ['kind' => 'smart_wait', 'hours' => 1.0, 'text' => 'Sat quietly alone.'],
                ],
            ], 'Rain pattered over empty rooftops in Sanctuary Hills.');
            $emptyCtx = intval($db->fetchOne("SELECT count(*) AS n FROM public.core_context_event WHERE synth_session_id = 'sess:sw:a106-1' AND synth_request_id = 'req:sw-empty'")['n']);
            $emptyHist = intval($db->fetchOne("SELECT count(*) AS n FROM public.core_history_event WHERE session_id = 'sess:sw:a106-1' AND generation = 1 AND request_id = 'req:sw-empty'")['n']);
            $assert($emptyCtx === 0 && $emptyHist === 0, "zero nearby NPCs wrote rows: ctx={$emptyCtx}, hist={$emptyHist}");

            // (f) Rollback to an earlier context_sequence hides the Smart Wait account via NativeHistorySql saved ancestry.
            // Direct read at earlier context_sequence = 1 (before the wait):
            $preWaitEvent = $base1 + [
                'type' => 'input_text',
                'request_id' => 'req:read-prewait',
                'turn_id' => 'turn:read-prewait',
                'context_sequence' => 1,
                'payload' => ['text' => 'Before the wait.', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $assert(array_values(array_filter($readLegacyDialogue($preWaitEvent, 'Piper'), static fn (array $r): bool => ($r['data'] ?? '') === $narratorAccount)) === [], 'pre-wait context_sequence leaked Smart Wait in legacy reader');
            $assert($saveDao->conversationRows($preWaitEvent, 'Piper', ['emitted', 'spoken', 'presented'], 20) === [], 'pre-wait context_sequence leaked Smart Wait in SaveDao');

            // Reloading a save anchored at pre-wait (generation=1, context_sequence=1) into generation=2 hides it via NativeHistorySql ancestry:
            $base2 = $makeBase(2);
            $assert(synth_protocol_claim_request($db, $base2 + [
                'type' => 'init', 'request_id' => 'req:init-2', 'turn_id' => 'turn:init-2',
                'context_sequence' => 0, 'payload' => ['locale' => 'en-US'],
            ])['status'] === 'accepted', 'init-2 failed');
            $claimContext($base2, 'req:ctx-g2-1', 1, $piper, [$piper, $cait], 1000050, 'Diamond City Market', [
                'session_id' => $sessionId,
                'generation' => 1,
                'context_sequence' => 1,
                'playthrough_id' => $playthrough,
            ]);
            $rollbackEvent = $base2 + [
                'type' => 'input_text',
                'request_id' => 'req:read-rollback',
                'turn_id' => 'turn:read-rollback',
                'context_sequence' => 1,
                'payload' => ['text' => 'After reloading earlier save.', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $assert(array_values(array_filter($readLegacyDialogue($rollbackEvent, 'Piper'), static fn (array $r): bool => ($r['data'] ?? '') === $narratorAccount)) === [], 'rollback save anchor leaked Smart Wait in legacy reader');
            $assert($saveDao->conversationRows($rollbackEvent, 'Piper', ['emitted', 'spoken', 'presented'], 20) === [], 'rollback save anchor leaked Smart Wait in SaveDao');

            // Positive contrast: reloading a save anchored AFTER the wait (generation=1, context_sequence=3) into generation=3 preserves it!
            $base3 = $makeBase(3);
            $assert(synth_protocol_claim_request($db, $base3 + [
                'type' => 'init', 'request_id' => 'req:init-3', 'turn_id' => 'turn:init-3',
                'context_sequence' => 0, 'payload' => ['locale' => 'en-US'],
            ])['status'] === 'accepted', 'init-3 failed');
            $claimContext($base3, 'req:ctx-g3-1', 1, $piper, [$piper, $cait], 1833500, 'Diamond City Market', [
                'session_id' => $sessionId,
                'generation' => 1,
                'context_sequence' => 3,
                'playthrough_id' => $playthrough,
            ]);
            $postSaveEvent = $base3 + [
                'type' => 'input_text',
                'request_id' => 'req:read-postsave',
                'turn_id' => 'turn:read-postsave',
                'context_sequence' => 1,
                'payload' => ['text' => 'After reloading post-wait save.', 'control' => ['mode' => 'STANDARD', 'model_slot' => 1]],
            ];
            $postSaveNative = $saveDao->conversationRows($postSaveEvent, 'Piper', ['emitted', 'spoken', 'presented'], 20);
            $assert(count(array_values(array_filter($postSaveNative, static fn (array $r): bool => ($r['data'] ?? '') === $narratorAccount))) === 1, 'post-wait save reload lost Smart Wait memory');

            echo "SMART_WAIT_PG17_OK\n";
PHP;
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        $process = proc_open([PHP_BINARY, '-r', $childCode, '--', $serverRoot],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $serverRoot, $env);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $this->assertSame(0, $exit, "Smart Wait PG17 check failed:\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}");
        $this->assertStringContainsString('SMART_WAIT_PG17_OK', (string) $stdout);
    }

    /**
     * @param array<string, int> $actorIds
     * @param array<string, mixed>|null $contextOverride
     * @return list<array{role: string, content: string}>
     */
    private function runTurn(array $event, bool $expectPrivateContextReads, array $actorIds = [], ?array $contextOverride = null, mixed &$capturedSmartWaitMemory = null): array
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
        $repository->method('actorIdentityId')->willReturnCallback(static function (string $formId) use ($actorIds): ?int {
            return $actorIds[$formId] ?? null;
        });
        $repository->method('recordGenerated')->willReturnCallback(static function (string $text, ?array $invitation, ?array $smartWaitMemory = null) use (&$capturedSmartWaitMemory): void {
            $capturedSmartWaitMemory = $smartWaitMemory;
        });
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

        $context = $contextOverride ?? [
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

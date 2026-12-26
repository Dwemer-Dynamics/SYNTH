<?php

/**
 * Covers InteractPlanParser, InteractPlugins, InteractPlanner::validatedPlan(), and
 * PostgreSQL-backed InteractPlanner::plan() (idempotency, rate limit, toggles, errors).
 */
declare(strict_types=1);

namespace Synth\Tests\Interact;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Drivers\Llm\Response\InteractPlanParser;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\InteractManager\InteractCompositions;
use Synth\Managers\InteractManager\InteractPlanner;
use Synth\Managers\InteractManager\InteractPlugins;
use Synth\Managers\InteractManager\InteractRuns;

final class InteractPlannerTest extends \DatabaseTestCase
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
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
    }

    public function tearDown(): void
    {
        Database::reset();
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testInteractPlanParserReadsPlainAndFencedJsonAndRefusesMalformedReplies(): void
    {
        $schema = ['name' => 'interact_plan', 'strict' => false, 'schema' => ['type' => 'object']];
        $parser = new InteractPlanParser($schema);
        self::assertSame('interact_plan', $parser->getSchemaName());
        self::assertSame($schema, $parser->getJsonSchema());

        $plain = $parser->parse('{"steps":[{"effect":"heal","value":25,"extra":1}],"failure_narration":"Nothing."}');
        self::assertIsArray($plain);
        self::assertCount(1, $plain['steps']);
        self::assertSame(1, $plain['steps'][0]['extra']);

        $fenced = $parser->parse("```json\n{\"steps\":[],\"failure_narration\":\"No effect.\"}\n```");
        self::assertSame(['steps' => [], 'failure_narration' => 'No effect.'], $fenced);

        self::assertNull($parser->parse(''));
        self::assertNull($parser->parse('not json'));
        self::assertNull($parser->parse('{"steps":[]}'));
        self::assertNull($parser->parse('{"failure_narration":"missing steps"}'));
        self::assertNull($parser->parse(str_repeat(' ', InteractPlanParser::MAX_REPLY_BYTES + 1)));
    }

    public function testValidatedPlanKeepsOnlyValidFallout4EffectsAndDropsDependentSteps(): void
    {
        $request = [
            'target_kind' => 'living',
            'item' => null,
            'effects_supported' => ['heal' => 1, 'restore_limbs' => 1, 'cure_rads' => 1],
        ];
        $step = static fn (string $effect, int|float $value, array $requires = [], int $duration = 0): array => [
            'effect' => $effect, 'value' => $value, 'duration' => $duration, 'direction' => '', 'axis' => '',
            'requires' => $requires, 'alive' => true, 'narration' => "The player applied {$effect}.", 'failure_narration' => '',
        ];
        $plan = InteractPlanner::validatedPlan([
            'steps' => [
                array_replace($step('heal', 20), ['direction' => 'toward', 'axis' => 'x']),
                $step('poison', 5),                     // unregistered -> dropped
                $step('restore_limbs', 25, [1]),        // depends on dropped step -> dropped
                $step('cure_rads', 300),                // out of bounds -> dropped
                $step('cure_rads', 30, [0]),            // valid, requires step 0
                $step('heal', 10, [], 5),               // untimed effect with duration -> dropped
            ],
            'failure_narration' => '',
        ], $request, 5);

        self::assertSame(['heal', 'cure_rads'], array_column($plan['steps'], 'effect'));
        self::assertSame('toward', $plan['steps'][0]['direction']);
        self::assertSame('x', $plan['steps'][0]['axis']);
        self::assertSame([[], [0]], array_column($plan['steps'], 'requires'));
        self::assertSame([0, 1], array_column($plan['steps'], 'index'));
        self::assertSame(InteractPlanner::DEFAULT_FAILURE, $plan['failure_narration']);
    }

    public function testPluginActionStepsStayWithinTheirDeclarationAndReserveSynthNamespace(): void
    {
        $descriptor = static fn (string $id, array $targets = ['living'], string $item = 'forbidden'): array => [
            'id' => $id, 'description' => 'Apply a custom field kit.', 'targets' => $targets, 'item' => $item,
            'min' => 0, 'max' => 3, 'whole' => true, 'rev' => 4,
        ];
        $accepted = InteractPlugins::accept([
            $descriptor('medkit:patch'),
            $descriptor('synth:reserved'),
            $descriptor('recipe:reserved'),
            $descriptor('twice:seen'),
            $descriptor('twice:seen'),
            $descriptor('objects:only', ['object']),
            ['id' => 'bad:shape'] + $descriptor('bad:shape') + ['extra' => 1],
        ]);
        self::assertSame(['medkit:patch', 'objects:only'], array_keys($accepted));

        $legacy = InteractPlugins::accept([[
            'version' => 1, 'id' => 'old:wave', 'description' => 'Wave.', 'targets' => ['living_actor', 'dead_actor'],
            'item' => 'optional', 'min' => 0, 'max' => 1, 'whole' => true,
        ]]);
        self::assertSame(['living', 'dead'], $legacy['old:wave']['targets']);
        self::assertNull($legacy['old:wave']['rev']);

        $request = [
            'target_kind' => 'living',
            'item' => null,
            'effects_supported' => ['heal' => 1, 'cure_rads' => 1],
            'plugins' => $accepted,
        ];
        $step = static fn (string $effect, int|float $value, array $extra = []): array => $extra + [
            'effect' => $effect, 'value' => $value, 'duration' => 0, 'direction' => '', 'axis' => '',
            'requires' => [], 'alive' => true, 'narration' => "The player used {$effect}.", 'failure_narration' => '',
        ];
        $plan = InteractPlanner::validatedPlan(['steps' => [
            $step('medkit:patch', 2),
            $step('medkit:patch', 9),
            $step('medkit:patch', 1, ['duration' => 5]),
            $step('objects:only', 0),
            $step('heal', 10, ['requires' => [0]]),
            $step('cure_rads', 15),
        ], 'failure_narration' => 'Nothing.'], $request, 2);

        self::assertSame(['medkit:patch', 'heal'], array_column($plan['steps'], 'effect'));
        self::assertSame(['rev' => 4, 'min' => 0, 'max' => 3, 'whole' => true], $plan['steps'][0]['plugin']);
        self::assertSame([0], $plan['steps'][1]['requires']);
    }

    public function testRecipeStepExpandsIntoBuiltInFallout4Steps(): void
    {
        $mend = InteractCompositions::definition('synth:mend');
        self::assertNotNull($mend);
        $request = [
            'target_kind' => 'living',
            'item' => null,
            'effects_supported' => ['heal' => 1, 'restore_limbs' => 1, 'cure_rads' => 1],
        ];
        $step = static fn (string $effect, int|float $value, array $requires = []): array => [
            'effect' => $effect, 'value' => $value, 'duration' => 0, 'direction' => '', 'axis' => '',
            'requires' => $requires, 'alive' => true, 'narration' => "The player used {$effect}.", 'failure_narration' => '',
        ];
        $reply = ['steps' => [
            $step('cure_rads', 15),
            $step('recipe:synth:mend', 0, [0]),
            $step('heal', 5, [1]),
        ], 'failure_narration' => ''];
        $recipes = ['recipe:synth:mend' => $mend];

        $plan = InteractPlanner::validatedPlan($reply, $request, 5, $recipes);
        self::assertSame(['cure_rads', 'heal', 'restore_limbs', 'heal'], array_column($plan['steps'], 'effect'));
        self::assertSame([[], [0], [0], [1, 2]], array_column($plan['steps'], 'requires'));
        foreach (array_slice($plan['steps'], 1, 2) as $member) {
            self::assertSame([0, '', ''], [$member['duration'], $member['direction'], $member['axis']]);
        }
        self::assertSame('The wound closes and color returns to the face.', $plan['steps'][1]['narration']);
        self::assertSame([['id' => 'synth:mend', 'rev' => 1, 'start' => 1, 'count' => 2]], $plan['recipes']);

        // When adding the expanded recipe exceeds maxSteps, it is dropped whole, and any step requiring it is dropped too.
        $short = InteractPlanner::validatedPlan($reply, $request, 2, $recipes);
        self::assertSame(['cure_rads'], array_column($short['steps'], 'effect'));
        self::assertSame([], $short['recipes']);
    }

    public function testPlanRejectsUnexpectedMagicField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The interact plan has unexpected or missing fields.');

        InteractPlanner::plan($this->basePlanInput() + ['magic' => null]);
    }

    public function testPlanLifecycleDisabledRateLimitDuplicateMismatchAndReceiptOnPostgres(): void
    {
        $playthroughId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $sessionId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $now = new DateTimeImmutable('2026-12-26T14:00:00Z', new DateTimeZone('UTC'));

        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, game, runtime_variant, runtime_version, client_version, active_generation, playthrough_id, state, capabilities)
             VALUES (?, 'fo4', 'flat', '1.11.240.0', '1.0.0', 1, ?, 'active', '[]'::jsonb)",
            [$sessionId, $playthroughId]
        );

        $input = $this->basePlanInput([
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'request_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
        ]);

        // Disabled switch refuses with 409 interact_disabled before calling the model.
        ConfigManager::shared()->setEditable('INTERACT_FREETEXT', false);
        $disabled = InteractPlanner::plan($input, static fn () => self::fail('Model must not be called when disabled.'), $now);
        self::assertSame(409, $disabled['status']);
        self::assertSame('interact_disabled', $disabled['body']['error']);
        ConfigManager::shared()->setEditable('INTERACT_FREETEXT', true);

        // Model failure returns 503 planner_unavailable.
        $unavailable = InteractPlanner::plan($input, static function (): never {
            throw new RuntimeException('stubbed failure');
        }, $now);
        self::assertSame(503, $unavailable['status']);
        self::assertSame('planner_unavailable', $unavailable['body']['error']);

        // Successful plan stores under synth:freetext rev 1 and returns interact.plan_run with status created.
        $calls = 0;
        $stubAsk = static function (array $messages, array $schema) use (&$calls): array {
            $calls++;
            self::assertStringContainsString('Fallout 4', $messages[0]['content']);
            self::assertSame('interact_plan', $schema['name']);

            return [
                'steps' => [[
                    'effect' => 'heal',
                    'value' => 25,
                    'duration' => 0,
                    'direction' => '',
                    'axis' => '',
                    'requires' => [],
                    'alive' => true,
                    'narration' => 'The player patched the wound with a stimpak.',
                    'failure_narration' => 'The wound refused to close.',
                ]],
                'failure_narration' => 'Nothing came of the treatment.',
            ];
        };

        $created = InteractPlanner::plan($input, $stubAsk, $now);
        self::assertSame(200, $created['status']);
        self::assertSame('interact.plan_run', $created['body']['type']);
        self::assertSame('created', $created['body']['status']);
        self::assertSame('Nothing came of the treatment.', $created['body']['failure_narration']);
        self::assertCount(1, $created['body']['steps']);
        self::assertSame('heal', $created['body']['steps'][0]['effect']);
        self::assertSame(1, $calls);

        // Identical retry answers duplicate without calling the model again.
        $dup = InteractPlanner::plan($input, $stubAsk, $now->modify('+2 seconds'));
        self::assertSame(200, $dup['status']);
        self::assertSame('duplicate', $dup['body']['status']);
        self::assertSame($created['body']['run_id'], $dup['body']['run_id']);
        self::assertSame(1, $calls);

        // Same request_id with changed intent returns 409 interact_run_mismatch.
        $mismatch = InteractPlanner::plan(array_merge($input, ['intent' => 'Something totally different']), $stubAsk, $now);
        self::assertSame(409, $mismatch['status']);
        self::assertSame('interact_run_mismatch', $mismatch['body']['error']);

        // Rate limit of 1/min rejects a second new plan in the same 60 seconds.
        ConfigManager::shared()->setEditable('INTERACT_RATE_PER_MINUTE', 1);
        $limited = InteractPlanner::plan(
            array_merge($input, ['request_id' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd']),
            $stubAsk,
            $now->modify('+5 seconds')
        );
        self::assertSame(409, $limited['status']);
        self::assertSame('rate_limited', $limited['body']['error']);

        // After 61 seconds, a new empty plan is admitted and its empty receipt narrates failure_narration.
        $emptyReqId = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $emptyPlan = InteractPlanner::plan(
            array_merge($input, ['request_id' => $emptyReqId, 'intent' => 'Fly to the moon']),
            static fn (): array => ['steps' => [], 'failure_narration' => 'Gravity had other ideas.'],
            $now->modify('+61 seconds')
        );
        self::assertSame(200, $emptyPlan['status']);
        self::assertSame('created', $emptyPlan['body']['status']);
        self::assertSame([], $emptyPlan['body']['steps']);

        $emptyReceipt = InteractRuns::record([
            'run_id' => $emptyPlan['body']['run_id'],
            'request_id' => $emptyReqId,
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'target_rid' => '0001A4D7',
            'steps' => [],
        ], $now->modify('+65 seconds'));
        self::assertSame(200, $emptyReceipt['status']);
        self::assertSame('Gravity had other ideas.', $emptyReceipt['body']['narration']['text']);
    }

    public function testMidFlightGenerationBumpDuringPlanRefusesStaleWrite(): void
    {
        $playthroughId = 'abababab-abab-4aba-8aba-abababababab';
        $sessionId = 'cdcdcdcd-cdcd-4cdc-8cdc-cdcdcdcdcdcd';
        $requestId = 'efefefef-efef-4efe-8efe-efefefefefef';
        $now = new DateTimeImmutable('2026-12-26T15:00:00Z', new DateTimeZone('UTC'));

        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, game, runtime_variant, runtime_version, client_version, active_generation, playthrough_id, state, capabilities)
             VALUES (?, 'fo4', 'flat', '1.11.240.0', '1.0.0', 1, ?, 'active', '[]'::jsonb)",
            [$sessionId, $playthroughId]
        );

        $input = $this->basePlanInput([
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'request_id' => $requestId,
        ]);

        // Simulate a load transition / init bumping active_generation while the LLM request is in flight.
        $result = InteractPlanner::plan($input, static function () use ($conn, $sessionId): array {
            $conn->executeStatement(
                'UPDATE public.core_runtime_session SET active_generation = 2 WHERE session_id = ?',
                [$sessionId]
            );

            return [
                'steps' => [[
                    'effect' => 'heal',
                    'value' => 20,
                    'duration' => 0,
                    'direction' => '',
                    'axis' => '',
                    'requires' => [],
                    'alive' => true,
                    'narration' => 'The wound closes.',
                    'failure_narration' => 'Nothing happened.',
                ]],
                'failure_narration' => 'Nothing happened.',
            ];
        }, $now);

        self::assertSame(409, $result['status']);
        self::assertSame('interact_session_mismatch', $result['body']['error']);
        self::assertSame(
            0,
            (int) $conn->fetchOne('SELECT COUNT(*) FROM public.core_interact_run WHERE session_id = ? AND request_id = ?', [$sessionId, $requestId])
        );
    }

    public function testAskModelForwardsJsonSchemaTimeoutsAndMaxBytesToProvider(): void
    {
        $playthroughId = 'f0f0f0f0-f0f0-4f0f-8f0f-f0f0f0f0f0f0';
        $sessionId = 'a1a1a1a1-a1a1-4a1a-8a1a-a1a1a1a1a1a1';
        $now = new DateTimeImmutable('2026-12-26T16:00:00Z', new DateTimeZone('UTC'));

        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session (session_id, game, runtime_variant, runtime_version, client_version, active_generation, playthrough_id, state, capabilities)
             VALUES (?, 'fo4', 'flat', '1.11.240.0', '1.0.0', 1, ?, 'active', '[]'::jsonb)",
            [$sessionId, $playthroughId]
        );
        $badge = $conn->fetchOne("INSERT INTO public.core_api_badge (label, api_key) VALUES ('Interact fixture', 'offline') RETURNING id");
        foreach (['openrouterjson', 'openaijson'] as $index => $driver) {
            $requestId = sprintf('1111000%d-1111-4111-8111-111100001111', $index);
            $connectorId = (int) $conn->fetchOne(
                "INSERT INTO public.core_llm_connector (label, driver, service, url, model, local_api_key_id)
                 VALUES ('Interact planner', ?, 'local', 'http://127.0.0.1:1/v1/chat/completions', 'local', ?) RETURNING id",
                [$driver, $badge]
            );
            ConfigManager::shared()->setEditable('CORE_CONNECTOR_DIRECTOR', $connectorId);

            $capturedHttp = null;
            $capturedPayload = null;
            Bootstrap::set('mockConnectorSend', static function (string $url, $context) use (&$capturedHttp, &$capturedPayload): string {
                $options = stream_context_get_options($context);
                $capturedHttp = $options['http'] ?? [];
                $capturedPayload = json_decode((string) ($capturedHttp['content'] ?? ''), true);

                return json_encode([
                    'choices' => [[
                        'message' => [
                            'content' => json_encode([
                                'steps' => [[
                                    'effect' => 'heal',
                                    'value' => 15,
                                    'duration' => 0,
                                    'direction' => '',
                                    'axis' => '',
                                    'requires' => [],
                                    'alive' => true,
                                    'narration' => 'The bandage holds.',
                                    'failure_narration' => 'The bandage slips.',
                                ]],
                                'failure_narration' => 'Nothing came of it.',
                            ], JSON_THROW_ON_ERROR),
                        ],
                    ]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10, 'total_tokens' => 20],
                ], JSON_THROW_ON_ERROR);
            });

            try {
                $result = InteractPlanner::plan($this->basePlanInput([
                    'playthrough_id' => $playthroughId,
                    'session_id' => $sessionId,
                    'request_id' => $requestId,
                ]), null, $now);
            } finally {
                Bootstrap::forget('mockConnectorSend');
            }

            self::assertSame(200, $result['status'], 'Driver ' . $driver . ' failed: ' . json_encode($result));
            self::assertIsArray($capturedPayload);
            self::assertIsArray($capturedHttp);
            self::assertFalse($capturedPayload['stream'] ?? true);
            self::assertSame('json_schema', $capturedPayload['response_format']['type'] ?? null);
            self::assertSame('interact_plan', $capturedPayload['response_format']['json_schema']['name'] ?? null);
            self::assertEqualsCanonicalizing(
                ['heal', 'restore_limbs', 'cure_rads', 'recipe:synth:mend', 'recipe:synth:splint', 'recipe:synth:radaway'],
                $capturedPayload['response_format']['json_schema']['schema']['properties']['steps']['items']['properties']['effect']['enum'] ?? null
            );
            self::assertSame(InteractPlanner::TOTAL_TIMEOUT_S, (float) ($capturedHttp['timeout'] ?? 0));
            self::assertSame(InteractPlanner::CONNECT_TIMEOUT_S, (float) ($capturedHttp['connect_timeout'] ?? 0));
            self::assertSame(InteractPlanner::READ_TIMEOUT_S, (float) ($capturedHttp['read_timeout'] ?? 0));
            foreach (['TIMEOUT', 'READ_TIMEOUT', 'CONNECT_TIMEOUT', 'MAX_RESPONSE_BYTES', 'OMIT_PAYLOAD_LOGS'] as $internalKey) {
                self::assertArrayNotHasKey($internalKey, $capturedPayload);
            }

            // An oversized response (> 16384 bytes) is rejected cleanly as 503 planner_unavailable.
            Bootstrap::set('mockConnectorSend', static fn (): string => str_repeat('x', InteractPlanner::MAX_RESPONSE_BYTES + 128));
            try {
                $oversized = InteractPlanner::plan($this->basePlanInput([
                    'playthrough_id' => $playthroughId,
                    'session_id' => $sessionId,
                    'request_id' => str_replace('0000', '9999', $requestId),
                ]), null, $now->modify('+2 seconds'));
            } finally {
                Bootstrap::forget('mockConnectorSend');
            }
            self::assertSame(503, $oversized['status']);
            self::assertSame('planner_unavailable', $oversized['body']['error']);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function basePlanInput(array $overrides = []): array
    {
        return array_merge([
            'request_id' => '12345678-1234-4123-8123-1234567890ab',
            'playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => '22222222-2222-4222-8222-222222222222',
            'target_rid' => '0001A4D7',
            'target_kind' => 'living',
            'intent' => 'Patch up their wounded arm',
            'item' => null,
            'snapshot' => ['target' => ['name' => 'Preston Garvey']],
            'effects_supported' => [
                ['name' => 'heal', 'v' => 1],
                ['name' => 'restore_limbs', 'v' => 1],
                ['name' => 'cure_rads', 'v' => 1],
            ],
            'plugins' => [],
        ], $overrides);
    }
}

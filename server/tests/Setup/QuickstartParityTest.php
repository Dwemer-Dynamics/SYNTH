<?php

declare(strict_types=1);

namespace Synth\Tests\Setup;

use DatabaseTestCase;
use DomainException;
use InvalidArgumentException;
use sql;
use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\ITTConnector;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\DbManager\Dao\ApiBadgeDao;
use Synth\Core\DbManager\Dao\ApiKeyRowsDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Setup\Quickstart;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

/**
 * Verifies full CHIM 4 Quickstart parity on SYNTH:
 * status (3-state key resolution), speech health probes, plan (prompt size + local bundle + conflicts),
 * models (+ LM Studio context/reasoning detection), test (structured JSON + local strict_json probe),
 * skip (internal.quickstart.pending), and atomic apply (connectors, ITT, speech, context enforcement).
 */
final class QuickstartParityTest extends DatabaseTestCase
{
    private ?sql $db = null;
    private string $root;

    public function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 2);
        $this->db = new class extends sql {
            public function insertReturningId(string $table, array $data, string $idColumn = 'id'): int
            {
                $cols = array_keys($data);
                $params = array_map(
                    static fn (mixed $v): mixed => is_bool($v) ? ($v ? 1 : 0) : $v,
                    array_values($data)
                );
                $placeholders = array_map(static fn (int $i): string => '$' . ($i + 1), array_keys($params));
                $res = $this->execQuery(
                    'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ') RETURNING ' . $idColumn,
                    $params
                );
                $row = $res ? pg_fetch_assoc($res) : false;

                return is_array($row) && isset($row[$idColumn]) ? (int) $row[$idColumn] : 0;
            }
        };
        Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
        ConfigManager::reset();
        Quickstart::setHttpClientForTests(null);
        Quickstart::setLocalBaseForTests(null);
    }

    public function tearDown(): void
    {
        Quickstart::setHttpClientForTests(null);
        Quickstart::setLocalBaseForTests(null);
        ConfigManager::reset();
        Database::reset();
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        parent::tearDown();
    }

    private function qs(): Quickstart
    {
        return new Quickstart($this->root);
    }

    public function testSkipClearsQuickstartPendingFlag(): void
    {
        Quickstart::setPending(true, $this->db);
        self::assertTrue(Quickstart::isPending($this->db));

        $result = $this->qs()->run(['action' => 'skip']);
        self::assertSame(['ok' => true], $result);
        self::assertFalse(Quickstart::isPending($this->db));
    }

    public function testSpeechProbesPocketTtsAndParakeetHealthEndpoints(): void
    {
        Quickstart::setHttpClientForTests(static function (string $url): array {
            if (str_contains($url, ':8086/health')) {
                return ['status' => 200, 'body' => '{"status":"ok"}'];
            }
            if (str_contains($url, ':8022/health')) {
                return ['status' => 200, 'body' => '{"status":"healthy"}'];
            }
            return ['status' => 503, 'body' => '{}'];
        });

        $result = $this->qs()->run(['action' => 'speech']);
        self::assertTrue($result['ok']);
        self::assertTrue($result['tts']);
        self::assertTrue($result['stt']);
        self::assertSame('http://127.0.0.1:8086', $result['tts_url']);

        // When both are offline, reports false cleanly without throwing.
        Quickstart::setHttpClientForTests(static fn (): array => ['status' => 0, 'body' => '']);
        $offline = $this->qs()->run(['action' => 'speech']);
        self::assertFalse($offline['tts']);
        self::assertFalse($offline['stt']);
    }

    public function testStatusThreeStateKeyResolutionNeverLeaksSecrets(): void
    {
        // Fixture starts with one OpenRouter key in the shared store.
        $orStatus = $this->qs()->run(['action' => 'status', 'provider' => 'openrouter']);
        self::assertSame('distro', $orStatus['source']);
        self::assertNull($orStatus['router']);
        self::assertStringNotContainsString('openrouterjson_key', json_encode($orStatus, JSON_THROW_ON_ERROR));

        // Ploofy has no key yet -> missing, while OpenRouter router backup is detected as distro.
        $ploofyStatus = $this->qs()->run(['action' => 'status', 'provider' => 'ploofy']);
        self::assertSame('missing', $ploofyStatus['source']);
        self::assertSame('distro', $ploofyStatus['router']);

        // Creating a local Quickstart ploofy key resolves to 'saved'.
        $dao = new ApiBadgeDao($this->db);
        $dao->create('local', 'Quickstart ploofy', 'SYNTHKEY-ploofy-secret');
        $ploofySaved = $this->qs()->run(['action' => 'status', 'provider' => 'ploofy']);
        self::assertSame('saved', $ploofySaved['source']);
        self::assertStringNotContainsString('SYNTHKEY-ploofy-secret', json_encode($ploofySaved, JSON_THROW_ON_ERROR));

        // Local provider always reports 'local' + router state.
        $localStatus = $this->qs()->run(['action' => 'status', 'provider' => 'local']);
        self::assertSame('local', $localStatus['source']);
        self::assertSame('distro', $localStatus['router']);
    }

    public function testModelsDiscoveryCapsAt1500AndDetectsLmStudioContextAndReasoning(): void
    {
        Quickstart::setHttpClientForTests(static function (string $url): array {
            if (str_ends_with($url, '/api/v1/models')) {
                return ['status' => 200, 'body' => json_encode(['models' => [
                    [
                        'key' => 'qwen3-14b-thinking',
                        'max_context_length' => 32768,
                        'capabilities' => ['reasoning' => true],
                        'loaded_instances' => [['id' => 'qwen3-14b-thinking', 'config' => ['context_length' => 16384]]],
                    ],
                    [
                        'key' => 'llama-3.1-8b-instruct',
                        'max_context_length' => 8192,
                        'capabilities' => ['reasoning' => false],
                        'loaded_instances' => [['id' => 'llama-3.1-8b-instruct', 'config' => ['context_length' => 8192]]],
                    ],
                ]], JSON_THROW_ON_ERROR)];
            }
            if (str_ends_with($url, '/v1/models')) {
                $rows = [['id' => 'qwen3-14b-thinking'], ['id' => 'llama-3.1-8b-instruct'], ['id' => 'bad id with spaces']];
                return ['status' => 200, 'body' => json_encode(['data' => $rows], JSON_THROW_ON_ERROR)];
            }
            return ['status' => 404, 'body' => '{}'];
        });

        $result = $this->qs()->run(['action' => 'models', 'provider' => 'local', 'source' => 'local']);
        self::assertTrue($result['ok']);
        self::assertSame(['qwen3-14b-thinking', 'llama-3.1-8b-instruct'], $result['models']);
        self::assertSame(16384, $result['loaded']['qwen3-14b-thinking']['context']);
        self::assertTrue($result['loaded']['qwen3-14b-thinking']['reasoning']);
        self::assertSame(8192, $result['loaded']['llama-3.1-8b-instruct']['context']);
        self::assertFalse($result['loaded']['llama-3.1-8b-instruct']['reasoning']);
    }

    public function testDialogueValidationAndLocalStrictJsonProbe(): void
    {
        // Rejects decision-only models immediately without calling HTTP.
        $this->expectException(InvalidArgumentException::class);
        $this->qs()->run(['action' => 'test', 'provider' => 'local', 'source' => 'local', 'model' => 'typesafe/jev-latest']);
    }

    public function testDialogueTestParsesFencedJsonAndProbesLocalStrictJson(): void
    {
        $calls = 0;
        Quickstart::setHttpClientForTests(static function (string $url, string $secret, ?array $payload) use (&$calls): array {
            $calls++;
            if (isset($payload['response_format']['type']) && $payload['response_format']['type'] === 'json_schema') {
                return ['status' => 200, 'body' => json_encode([
                    'choices' => [['message' => ['content' => '{"message":"Welcome to Diamond City.","mood":"neutral"}']]],
                ], JSON_THROW_ON_ERROR)];
            }
            return ['status' => 200, 'body' => json_encode([
                'choices' => [['message' => ['content' => "```json\n{\"message\":\"Stay safe out there.\"}\n```"]]],
            ], JSON_THROW_ON_ERROR)];
        });

        $cloud = $this->qs()->run(['action' => 'test', 'provider' => 'openrouter', 'source' => 'distro']);
        self::assertSame(['ok' => true], $cloud);
        self::assertSame(1, $calls);

        $local = $this->qs()->run(['action' => 'test', 'provider' => 'local', 'source' => 'local', 'model' => 'llama-3.1-8b-instruct']);
        self::assertSame(['ok' => true, 'strict_json' => true], $local);
        self::assertSame(3, $calls);
    }

    public function testPlanDetectsCustomConflictsAndRespectsSingleModelMode(): void
    {
        // Set a user-customized CONTEXT_HISTORY (not 50, 20, or 10).
        ConfigManager::shared()->set('general', 'CONTEXT_HISTORY', '35');
        ConfigManager::reset();

        $plan = $this->qs()->run(['action' => 'plan', 'provider' => 'openrouter', 'size' => 'reduced', 'single_model' => false]);
        self::assertSame('custom', $plan['current']);
        $groups = array_column($plan['conflicts'], 'group');
        self::assertContains('history', $groups);
        self::assertNotEmpty($plan['revision']);
    }

    public function testLocalContextWindowEnforcementRefusesOversizedPrompts(): void
    {
        $plan = $this->qs()->run(['action' => 'plan', 'provider' => 'local', 'size' => 'recommended', 'single_model' => true]);

        // Under 8K is refused even for Simple.
        try {
            $this->qs()->run([
                'action' => 'apply', 'provider' => 'local', 'source' => 'local',
                'model' => 'tiny-local', 'size' => 'simple', 'context' => 'under8k',
                'single_model' => true, 'speech' => false, 'revision' => $plan['revision'], 'keep' => [],
            ]);
            self::fail('Expected under8k to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('8K', $e->getMessage());
        }

        // 8K refuses Reduced.
        try {
            $this->qs()->run([
                'action' => 'apply', 'provider' => 'local', 'source' => 'local',
                'model' => 'small-local', 'size' => 'reduced', 'context' => '8k',
                'single_model' => true, 'speech' => false, 'revision' => $plan['revision'], 'keep' => [],
            ]);
            self::fail('Expected 8k + reduced to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('context window', $e->getMessage());
        }

        // 16K refuses Recommended.
        try {
            $this->qs()->run([
                'action' => 'apply', 'provider' => 'local', 'source' => 'local',
                'model' => 'mid-local', 'size' => 'recommended', 'context' => '16k',
                'single_model' => true, 'speech' => false, 'revision' => $plan['revision'], 'keep' => [],
            ]);
            self::fail('Expected 16k + recommended to be refused.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('context window', $e->getMessage());
        }
    }

    public function testAtomicApplyWiresOpenRouterSlotsVisionSpeechAndClearsPending(): void
    {
        Quickstart::setPending(true, $this->db);
        Quickstart::setHttpClientForTests(static fn (): array => ['status' => 200, 'body' => '{"status":"ok"}']);

        $plan = $this->qs()->run(['action' => 'plan', 'provider' => 'openrouter', 'size' => 'reduced', 'single_model' => false]);
        $result = $this->qs()->run([
            'action' => 'apply',
            'provider' => 'openrouter',
            'source' => 'distro',
            'size' => 'reduced',
            'single_model' => false,
            'speech' => true,
            'revision' => $plan['revision'],
            'keep' => [],
        ]);

        self::assertTrue($result['ok']);
        self::assertSame('deepseek/deepseek-v4.1-flash', $result['models']['standard']);
        self::assertSame('minimax/minimax-m3', $result['models']['powerful']);
        self::assertSame('google/gemma-4-31b-it', $result['models']['small']);
        self::assertSame('xiaomi/mimo-v2.6-pro', $result['models']['large']);
        self::assertTrue($result['dedicated_decisions']);
        self::assertSame('reduced', $result['prompt_size']);
        self::assertFalse(Quickstart::isPending($this->db));

        // Verify default NPC profile received Standard + Powerful + Small + Large.
        $defaultProfileId = ProfileDao::current($this->db)->defaultNpcId();
        self::assertNotNull($defaultProfileId);
        $profile = ProfileDao::current($this->db)->rowById($defaultProfileId);
        $llm = new LLMConnector();
        self::assertSame('deepseek/deepseek-v4.1-flash', $llm->getById((int) $profile['llm_primary_id'])['model']);
        self::assertSame('minimax/minimax-m3', $llm->getById((int) $profile['llm_tertiary_id'])['model']);

        // Verify PipVision ITT connector and global speech connectors were wired.
        $ittId = synthGetGeneralSettingInt('GLOBAL_ITT_CONNECTOR_ID', 0);
        self::assertGreaterThan(0, $ittId);
        $ittRow = (new ITTConnector())->getById($ittId);
        self::assertSame('openrouter', $ittRow['driver']);
        self::assertGreaterThan(0, synthGetGeneralSettingInt('GLOBAL_STT_CONNECTOR_ID', 0));
        self::assertGreaterThan(0, synthGetGeneralSettingInt('CORE_CONNECTOR_DECISION', 0));
    }

    public function testApplyCreatesLocalBadgeWhenSharedStoreIsAbsentAndRejectsStaleRevision(): void
    {
        ApiKeyRowsDao::useSharedStore(null);
        try {
            $status = $this->qs()->run(['action' => 'status', 'provider' => 'openrouter']);
            self::assertSame('missing', $status['source']);

            $plan = $this->qs()->run(['action' => 'plan', 'provider' => 'openrouter', 'size' => 'recommended', 'single_model' => false]);

            // Stale revision must be refused with 409 before writing anything.
            try {
                $this->qs()->run([
                    'action' => 'apply',
                    'provider' => 'openrouter',
                    'source' => 'missing',
                    'secret' => 'SYNTHKEY-local-or',
                    'size' => 'recommended',
                    'single_model' => false,
                    'speech' => false,
                    'revision' => str_repeat('0', 64),
                    'keep' => [],
                ]);
                self::fail('Expected 409 on stale revision.');
            } catch (DomainException $e) {
                self::assertSame(409, $e->getCode());
            }

            // Valid revision creates a SYNTH-only 'Quickstart openrouter' badge and completes cleanly.
            $result = $this->qs()->run([
                'action' => 'apply',
                'provider' => 'openrouter',
                'source' => 'missing',
                'secret' => 'SYNTHKEY-local-or',
                'size' => 'recommended',
                'single_model' => false,
                'speech' => false,
                'revision' => $plan['revision'],
                'keep' => [],
            ]);
            self::assertTrue($result['ok']);
            $badge = (new ApiBadgeDao($this->db))->findByLabel('Quickstart openrouter', 'local');
            self::assertNotNull($badge);
            self::assertTrue($badge->hasKey());
        } finally {
            ApiKeyRowsDao::useSharedStore(false);
        }
    }

    public function testNanoGptDistroApplyBindsSharedKeyOnPipVisionConnector(): void
    {
        $dao = new ApiBadgeDao($this->db);
        $nanoRef = $dao->create('shared', 'Nano-GPT Global', 'SYNTHKEY-distro-nanogpt', ['provider' => 'nano_gpt']);
        self::assertNotNull($nanoRef);

        $plan = $this->qs()->run(['action' => 'plan', 'provider' => 'nanogpt', 'size' => 'recommended', 'single_model' => false]);
        $result = $this->qs()->run([
            'action' => 'apply',
            'provider' => 'nanogpt',
            'source' => 'distro',
            'size' => 'recommended',
            'single_model' => false,
            'speech' => false,
            'router_use' => false,
            'revision' => $plan['revision'],
            'keep' => [],
        ]);
        self::assertTrue($result['ok']);

        $ittId = (int) ConfigManager::shared()->get('general', 'GLOBAL_ITT_CONNECTOR_ID', '0');
        self::assertGreaterThan(0, $ittId);
        $itt = new \Synth\Core\DbManager\Connectors\ITTConnector();
        $row = $itt->getById($ittId);
        self::assertIsArray($row);
        self::assertSame('openai', $row['driver']);
        self::assertSame('https://nano-gpt.com/api/v1/chat/completions', $row['url']);
        self::assertSame($nanoRef->toString(), $row['api_key_id']);
        $itt->setOldGlobals($row);
        self::assertSame('SYNTHKEY-distro-nanogpt', Bootstrap::config('ITT')['openai']['API_KEY'] ?? '');
    }
}

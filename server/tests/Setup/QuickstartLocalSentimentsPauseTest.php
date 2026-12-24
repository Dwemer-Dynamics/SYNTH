<?php

/**
 * Verifies Sentiment Relationships default-on config schema and Quickstart local-model pause behavior.
 */
declare(strict_types=1);

namespace Synth\Tests\Setup;

use DatabaseTestCase;
use sql;
use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\SentimentManager\SentimentManager;
use Synth\Managers\Setup\Quickstart;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/drivers/llm/Native/local_llm_setup.php';

final class QuickstartLocalSentimentsPauseTest extends DatabaseTestCase
{
    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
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
    }

    public function tearDown(): void
    {
        ConfigManager::reset();
        Database::reset();
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        parent::tearDown();
    }

    public function testConfSchemaDefaultsSentimentsEnabledTrueWithoutTrialWording(): void
    {
        $definitions = ConfigManager::declaredDefinitions();
        self::assertArrayHasKey('SENTIMENTS_ENABLED', $definitions);
        self::assertTrue($definitions['SENTIMENTS_ENABLED']['default']);
        $description = (string) ($definitions['SENTIMENTS_ENABLED']['description'] ?? '');
        self::assertStringNotContainsStringIgnoringCase('trial', $description);
        self::assertStringNotContainsString('Existing relationships keep working', $description);
        self::assertSame('all', $definitions['SENTIMENTS_BACKFILL']['default'] ?? null);
        self::assertSame(['SENTIMENTS_ENABLED' => 'Sentiment Relationships'], Quickstart::LOCAL_PAUSE_SETTINGS);
    }

    public function testLocalModelSetupPausesSentimentsUnlessSingleModelModeIsOn(): void
    {
        $config = ConfigManager::forSession($this->db);
        self::assertTrue(SentimentManager::globalEnabled($config, $this->db), 'Sentiment Relationships default on');

        $payload = [
            'server_type' => 'lm_studio',
            'url' => 'http://127.0.0.1:1234/v1/chat/completions',
            'model' => 'local-test-model',
            'timeout' => 30,
            'scope' => 'conversations',
        ];

        $pausedResult = \synthLocalLlmApplySetup($payload);
        self::assertTrue($pausedResult['ok']);
        self::assertSame(['SENTIMENTS_ENABLED' => 'Sentiment Relationships'], $pausedResult['paused']);
        self::assertStringContainsString('Paused Sentiment Relationships', $pausedResult['message']);
        ConfigManager::reset();
        $config = ConfigManager::forSession($this->db);
        self::assertFalse(SentimentManager::globalEnabled($config, $this->db));

        // Explicit single_model=true keeps Sentiment Relationships as saved.
        $config->set('general', 'SENTIMENTS_ENABLED', 'true');
        $singleResult = \synthLocalLlmApplySetup($payload + ['single_model' => true]);
        self::assertTrue($singleResult['ok']);
        self::assertSame([], $singleResult['paused']);
        ConfigManager::reset();
        $config = ConfigManager::forSession($this->db);
        self::assertTrue(SentimentManager::globalEnabled($config, $this->db));

        // Persisted SINGLE_MODEL_MODE=true also keeps Sentiment Relationships when single_model is omitted.
        $config->set('general', 'SINGLE_MODEL_MODE', 'true');
        $persistedSingleResult = \synthLocalLlmApplySetup($payload);
        self::assertTrue($persistedSingleResult['ok']);
        self::assertSame([], $persistedSingleResult['paused']);
        ConfigManager::reset();
        $config = ConfigManager::forSession($this->db);
        self::assertTrue(SentimentManager::globalEnabled($config, $this->db));
    }
}

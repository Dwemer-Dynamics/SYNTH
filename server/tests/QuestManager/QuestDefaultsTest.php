<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\QuestManager\AuthoredQuestProgression;
use Synth\Managers\QuestManager\QuestDraftGenerator;

final class QuestDefaultsTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new sql();
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
        foreach (['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_LARGE', 'SINGLE_MODEL_MODE'] as $key) {
            Bootstrap::forget($key);
        }
    }

    public function tearDown(): void
    {
        foreach (['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_LARGE', 'SINGLE_MODEL_MODE'] as $key) {
            Bootstrap::forget($key);
        }
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testSchemaDefaultsEnableQuestSwitches(): void
    {
        $defs = ConfigManager::declaredDefinitions();
        self::assertTrue($defs['QUEST_AUTHORED_ENABLED']['default']);
        self::assertTrue($defs['QUEST_AUTHORED_PROGRESSION_ENABLED']['default']);
        self::assertTrue($defs['QUEST_DRAFTS_ENABLED']['default']);
    }

    public function testAuthoredQuestProgressionDefaultsOnAndPreservesStoredFalse(): void
    {
        $config = ConfigManager::shared();
        $config->delete('general', AuthoredQuestProgression::SETTING);

        // Unset evaluates to true (default on).
        self::assertTrue(AuthoredQuestProgression::enabled());

        // Explicit stored false is preserved.
        $config->setEditable(AuthoredQuestProgression::SETTING, false);
        self::assertFalse(AuthoredQuestProgression::enabled());

        // Explicit stored true turns it back on.
        $config->setEditable(AuthoredQuestProgression::SETTING, true);
        self::assertTrue(AuthoredQuestProgression::enabled());
    }

    public function testQuestDraftGeneratorDefaultsOnAndPreservesStoredFalse(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $largeId = (int) $conn->fetchOne(
            "INSERT INTO public.core_llm_connector (label, driver, model, url, metadata)
             VALUES ('Quest Large LLM', 'openaijson', 'local-large', 'http://127.0.0.1:11434/v1/chat/completions', '{}')
             RETURNING id"
        );
        Bootstrap::set('CORE_CONNECTOR_LARGE', (string) $largeId);

        $config = ConfigManager::shared();
        $config->delete('general', QuestDraftGenerator::ENABLED_SETTING);
        $config->delete('general', QuestDraftGenerator::CONNECTOR_SETTING);

        // Unset defaults to enabled and inherits Large Tasks Model via CORE_CONNECTOR_SUMMARY.
        $defaultSettings = QuestDraftGenerator::settings();
        self::assertTrue($defaultSettings['enabled']);
        self::assertSame($largeId, $defaultSettings['connector_id']);

        // Explicit stored false stays disabled and returns no connector.
        $config->setEditable(QuestDraftGenerator::ENABLED_SETTING, false);
        $offSettings = QuestDraftGenerator::settings();
        self::assertFalse($offSettings['enabled']);
        self::assertNull($offSettings['connector_id']);
    }
}

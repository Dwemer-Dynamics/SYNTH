<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\ConnectorReadiness;
use Synth\Drivers\Llm\ModelSlot;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ConfigManager\SavedConnectorTests;
use Synth\Managers\ConfigManager\WebSettings;

final class LargeModelDefaultsTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new class extends \sql {
            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                }
            }
        };
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
        foreach ([
            'RELLLM_CONNECTOR',
            'BGL_LIFE_CONNECTOR',
            'CORE_CONNECTOR_MEDIUMTERM',
            'CORE_CONNECTOR_LARGE',
            'CORE_CONNECTOR_PROFILES',
            'SINGLE_MODEL_MODE',
        ] as $key) {
            Bootstrap::forget($key);
        }
    }

    public function tearDown(): void
    {
        foreach ([
            'RELLLM_CONNECTOR',
            'BGL_LIFE_CONNECTOR',
            'CORE_CONNECTOR_MEDIUMTERM',
            'CORE_CONNECTOR_LARGE',
            'CORE_CONNECTOR_PROFILES',
            'SINGLE_MODEL_MODE',
        ] as $key) {
            Bootstrap::forget($key);
        }
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testModelSlotFallsBackToLargeWhenUnsetAndHonorsExplicitZeroOff(): void
    {
        $base = [
            'CORE_CONNECTOR_LARGE' => '11',
            'CORE_CONNECTOR_PROFILES' => '12',
            'SINGLE_MODEL_MODE' => 'false',
        ];

        foreach (['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM'] as $key) {
            // Unset (missing or empty) inherits CORE_CONNECTOR_LARGE.
            self::assertSame(11, ModelSlot::role($key, $base), "{$key} unset must inherit Large");
            self::assertSame(11, ModelSlot::role($key, $base + [$key => '']), "{$key} empty must inherit Large");

            // Explicit 0 / '0' means Off and must never fall back to Large.
            self::assertSame(0, ModelSlot::role($key, $base + [$key => '0']), "{$key}='0' must stay Off");
            self::assertSame(0, ModelSlot::role($key, $base + [$key => 0]), "{$key}=0 must stay Off");

            // Explicit positive connector wins.
            self::assertSame(27, ModelSlot::role($key, $base + [$key => '27']), "{$key} explicit id must win");
        }
    }

    public function testBglInnerLifePrefersLargeBeforeProfilesAndHonorsExplicitZero(): void
    {
        Bootstrap::set('CORE_CONNECTOR_LARGE', '21');
        Bootstrap::set('CORE_CONNECTOR_PROFILES', '22');

        // Unset BGL_LIFE_CONNECTOR uses Large before Profiles.
        self::assertSame(21, BglInnerLife::connectorId());

        // Without Large, falls back to Profiles.
        Bootstrap::forget('CORE_CONNECTOR_LARGE');
        self::assertSame(22, BglInnerLife::connectorId());

        // Explicit 0 turns Background Life off even when Large and Profiles are set.
        Bootstrap::set('CORE_CONNECTOR_LARGE', '21');
        Bootstrap::set('BGL_LIFE_CONNECTOR', '0');
        self::assertNull(BglInnerLife::connectorId());

        // Explicit connector id wins over Large and Profiles.
        Bootstrap::set('BGL_LIFE_CONNECTOR', '33');
        self::assertSame(33, BglInnerLife::connectorId());
    }

    public function testWebSettingsCanSaveExplicitOffAndClearBackToDefaultNull(): void
    {
        $config = ConfigManager::shared();
        $defs = $config->definitions();

        foreach (['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM'] as $key) {
            self::assertArrayHasKey($key, $defs);
            self::assertNull($defs[$key]['default'], "{$key} schema default must be null");

            // Ensure absent row reads as default null.
            $config->delete('general', $key);
            $initial = WebSettings::item($key);
            self::assertNull($initial['value']);
            self::assertSame('default', $initial['source']);

            // Explicit 0 stores '0' (Off).
            $off = WebSettings::patch($key, 0, $initial['revision']);
            self::assertSame('0', $off['value']);
            self::assertSame('global', $off['source']);

            // Clearing stores empty string (keeping managed row present) and restores default null (Use large tasks model).
            $cleared = WebSettings::patch($key, ['clear' => true], $off['revision']);
            self::assertNull($cleared['value']);
            self::assertSame('default', $cleared['source']);
            self::assertNotSame($off['revision'], $cleared['revision']);
            self::assertSame('', $config->get('general', $key), "{$key} cleared row must remain present with empty string");
        }

        // Verify runtime bootstrap overrides legacy conf.sample.php defaults (e.g. 5 / 4) and inherits CORE_CONNECTOR_LARGE.
        $config->set('general', 'CORE_CONNECTOR_LARGE', '99');
        Bootstrap::set('RELLLM_CONNECTOR', 5);
        Bootstrap::set('CORE_CONNECTOR_MEDIUMTERM', 4);
        Bootstrap::set('BGL_LIFE_CONNECTOR', 6);
        synthGeneralSettingsToRuntimeGlobals($config->all('general'));
        self::assertSame('', Bootstrap::config('RELLLM_CONNECTOR'));
        self::assertSame('', Bootstrap::config('CORE_CONNECTOR_MEDIUMTERM'));
        self::assertSame('', Bootstrap::config('BGL_LIFE_CONNECTOR'));
        self::assertSame(99, ModelSlot::role('RELLLM_CONNECTOR'));
        self::assertSame(99, ModelSlot::role('CORE_CONNECTOR_MEDIUMTERM'));
        self::assertSame(99, \Synth\Managers\Relationships\RelationshipSettings::connectorId());
        self::assertSame(99, BglInnerLife::connectorId());

        // Managed general settings must never report pending DB updates after clearing.
        synthSeedMissingManagedGeneralSettings();
        foreach (['RELLLM_CONNECTOR', 'BGL_LIFE_CONNECTOR', 'CORE_CONNECTOR_MEDIUMTERM'] as $key) {
            self::assertSame('', $config->get('general', $key), "bootstrap seeding must not overwrite cleared {$key}");
        }
        self::assertFalse(synthRuntimeNeedsDbUpdates(), 'clearing managed connectors must not mark DB updates needed');
    }

    public function testSavedConnectorTestsResolvesLargeFallbackAndRespectsExplicitOff(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $largeId = (int) $conn->fetchOne(
            "INSERT INTO public.core_llm_connector (label, driver, model, url, metadata)
             VALUES ('Large Test LLM', 'openaijson', 'local-large', 'http://127.0.0.1:11434/v1/chat/completions', '{}')
             RETURNING id"
        );
        self::assertGreaterThan(0, $largeId);

        $config = ConfigManager::shared();
        $config->set('general', 'CORE_CONNECTOR_LARGE', (string) $largeId);
        $config->delete('general', 'BGL_LIFE_CONNECTOR');
        $config->delete('general', 'RELLLM_CONNECTOR');
        $config->set('general', 'CORE_CONNECTOR_MEDIUMTERM', '0');

        $plan = (new SavedConnectorTests(ConnectorReadiness::current()))->plan();
        $byLabel = [];
        foreach ($plan['slots'] as $slot) {
            $byLabel[$slot['label']] = $slot;
        }

        self::assertArrayHasKey('Background Life (Large)', $byLabel);
        self::assertSame($largeId, $byLabel['Background Life (Large)']['connector_id'] ?? null);
        self::assertArrayHasKey('Relationships (Large)', $byLabel);
        self::assertSame($largeId, $byLabel['Relationships (Large)']['connector_id'] ?? null);
        self::assertArrayHasKey('Recollections', $byLabel);
        self::assertSame('skipped', $byLabel['Recollections']['status'] ?? null);
    }

    public function testOpenAiCompatibleDriverEnforces120SecondTimeoutFloor(): void
    {
        self::assertSame(120, OpenAiCompatibleDriver::DEFAULT_TIMEOUT_SECONDS);
        self::assertSame(120, OpenAiCompatibleDriver::resolveTimeout());
        self::assertSame(120, OpenAiCompatibleDriver::resolveTimeout(30));
        self::assertSame(120, OpenAiCompatibleDriver::resolveTimeout(60));
        self::assertSame(180, OpenAiCompatibleDriver::resolveTimeout(180));
        self::assertSame(1200, OpenAiCompatibleDriver::resolveTimeout(5000));
    }
}

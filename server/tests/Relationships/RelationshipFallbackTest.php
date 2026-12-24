<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/Relationships/Native/relationship_runtime.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\Relationships\RelationshipBuildPreview;
use Synth\Managers\Relationships\RelationshipBuildRefused;
use Synth\Managers\Relationships\RelationshipSettings;

final class RelationshipFallbackTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $db = new sql();
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
        foreach ([
            'RELATIONSHIP_SYSTEM_ENABLED',
            'RELLLM_CONNECTOR',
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
            'RELATIONSHIP_SYSTEM_ENABLED',
            'RELLLM_CONNECTOR',
            'CORE_CONNECTOR_LARGE',
            'CORE_CONNECTOR_PROFILES',
            'SINGLE_MODEL_MODE',
        ] as $key) {
            Bootstrap::forget($key);
        }
        ConfigManager::reset();
        parent::tearDown();
    }

    public function testRelationshipSettingsFallbackOrderAndExplicitOff(): void
    {
        Bootstrap::set('CORE_CONNECTOR_LARGE', '41');
        Bootstrap::set('CORE_CONNECTOR_PROFILES', '42');

        // Unset RELLLM_CONNECTOR falls back to Large Tasks Model first.
        self::assertSame(41, RelationshipSettings::connectorId());

        // Without Large, falls back to Biography Model (CORE_CONNECTOR_PROFILES).
        Bootstrap::forget('CORE_CONNECTOR_LARGE');
        self::assertSame(42, RelationshipSettings::connectorId());

        // Explicit 0 turns relationship evaluation off even with fallbacks set.
        Bootstrap::set('CORE_CONNECTOR_LARGE', '41');
        Bootstrap::set('RELLLM_CONNECTOR', '0');
        self::assertNull(RelationshipSettings::connectorId());

        // Explicit positive RELLLM_CONNECTOR wins.
        Bootstrap::set('RELLLM_CONNECTOR', '55');
        self::assertSame(55, RelationshipSettings::connectorId());
    }

    public function testDedicatedConnectorRuntimeHelperHonorsLargeFallbackAndOff(): void
    {
        Bootstrap::set('RELATIONSHIP_SYSTEM_ENABLED', true);
        Bootstrap::set('CORE_CONNECTOR_LARGE', '41');

        self::assertTrue(synthRelationshipUsesDedicatedConnector());

        Bootstrap::set('RELLLM_CONNECTOR', '0');
        self::assertFalse(synthRelationshipUsesDedicatedConnector());

        Bootstrap::forget('RELLLM_CONNECTOR');
        Bootstrap::set('RELATIONSHIP_SYSTEM_ENABLED', false);
        self::assertFalse(synthRelationshipUsesDedicatedConnector());
    }

    public function testBuildPreviewUsesLargeFallbackAndRefusesExplicitOff(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $pt = 'pt-rel-fallback-a108';
        $sourceId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x0002F25E', 'Fallout4.esm', 'Piper Wright') RETURNING id",
            [$pt]
        );
        self::assertGreaterThan(0, $sourceId);

        // When RELLLM_CONNECTOR is unset and CORE_CONNECTOR_LARGE is set, preview does not fail with NO_CONNECTOR.
        // With no heard lines yet, it proceeds past connector resolution and refuses with NO_EVIDENCE.
        Bootstrap::set('CORE_CONNECTOR_LARGE', '41');
        try {
            RelationshipBuildPreview::current()->preview($pt, $sourceId, ['event_limit' => 25]);
            self::fail('Expected NO_EVIDENCE refusal when no heard lines exist');
        } catch (RelationshipBuildRefused $refusal) {
            self::assertSame(RelationshipBuildRefused::NO_EVIDENCE, $refusal->reason);
        }

        // Explicit 0 refuses immediately with NO_CONNECTOR and mentions the large tasks model fallback.
        Bootstrap::set('RELLLM_CONNECTOR', '0');
        try {
            RelationshipBuildPreview::current()->preview($pt, $sourceId, ['event_limit' => 25]);
            self::fail('Expected NO_CONNECTOR refusal when RELLLM_CONNECTOR is explicitly 0');
        } catch (RelationshipBuildRefused $refusal) {
            self::assertSame(RelationshipBuildRefused::NO_CONNECTOR, $refusal->reason);
            self::assertStringContainsString('large tasks model', strtolower($refusal->getMessage()));
        }
    }
}

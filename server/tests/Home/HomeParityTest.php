<?php

declare(strict_types=1);

namespace Synth\Tests\Home;

use PHPUnit\Framework\TestCase;
use Synth\Core\Entities\System\AuditRequest;
use Synth\Managers\ServerStatus\ReplyModelTest;

require_once dirname(__DIR__, 2) . '/api/v1/home/event-types.php';

final class HomeParityTest extends TestCase
{
    public function testAuditOutcomeCountsNormalizeAndExcludeRunningFromFailureRatio(): void
    {
        $row = AuditRequest::normalizeOutcomeRow([
            'completed' => '5',
            'running' => '5',
            'failed' => '0',
            'cancelled' => '0',
            'unknown' => '0',
            'total' => '10',
        ]);
        self::assertSame(5, $row['success']);
        self::assertSame(5, $row['completed']);
        self::assertSame(5, $row['running']);
        self::assertSame(10, $row['total']);
        self::assertEqualsWithDelta(0.0, AuditRequest::failureRatio($row), 0.0001, 'In-flight running requests must not count as failures.');

        // 7 completed + 1 running + 2 failed out of 10 => 20% failure threshold hit.
        $warnRow = AuditRequest::normalizeOutcomeRow([
            'completed' => 7,
            'running' => 1,
            'failed' => 2,
            'cancelled' => 0,
            'unknown' => 0,
            'total' => 10,
        ]);
        self::assertEqualsWithDelta(0.2, AuditRequest::failureRatio($warnRow), 0.0001);

        // Legacy payload with only 'success' and 'total' still works cleanly.
        $legacy = AuditRequest::normalizeOutcomeRow(['success' => 9, 'total' => 10]);
        self::assertSame(9, $legacy['completed']);
        self::assertSame(0, $legacy['running']);
        self::assertEqualsWithDelta(0.1, AuditRequest::failureRatio($legacy), 0.0001);
    }

    public function testHomeEventTypesPayloadSortsPaginatesAndFiltersZeroCounts(): void
    {
        $rows = [
            ['type' => 'inputtext', 'event_count' => 12],
            ['type' => 'chat', 'event_count' => 45],
            ['type' => 'bgl.travel', 'event_count' => 12],
            ['type' => 'empty_type', 'event_count' => 0],
            ['type' => 'quest_update', 'event_count' => 3],
        ];

        $page1 = \synthBuildHomeEventTypesPayload($rows, 'pt-commonwealth-1', 2, 0);
        self::assertTrue($page1['ok']);
        self::assertSame('playthrough', $page1['scope']);
        self::assertSame('pt-commonwealth-1', $page1['playthrough_id']);
        self::assertSame(4, $page1['total']);
        self::assertSame(72, $page1['total_events']);
        self::assertSame([
            ['event_type' => 'chat', 'event_count' => 45],
            ['event_type' => 'bgl.travel', 'event_count' => 12],
        ], $page1['items']);

        $page2 = \synthBuildHomeEventTypesPayload($rows, null, 2, 2);
        self::assertSame('all', $page2['scope']);
        self::assertNull($page2['playthrough_id']);
        self::assertSame([
            ['event_type' => 'inputtext', 'event_count' => 12],
            ['event_type' => 'quest_update', 'event_count' => 3],
        ], $page2['items']);
    }

    public function testReplyModelTestDeduplicatesRoutesProbesOnceAndEnforcesLock429(): void
    {
        $defaultProfile = [
            'llm_primary_id' => 10,
            'llm_secondary_id' => 11,
            'llm_tertiary_id' => 10, // Shares primary connector -> deduplicated
            'llm_fallback_id' => 12,
        ];
        $settings = [
            'CORE_CONNECTOR_CHAT_BACKUP' => 10, // Same as Dialogue -> skipped with explanation
            'CORE_CONNECTOR_SMALL' => 11,       // Shares Fast -> deduplicated
            'CORE_CONNECTOR_LARGE' => 13,
            'DECISIONS_ENABLED' => false,
            'BGL_ENABLED' => true,
            'BGL_LIFE_ENABLED' => true,
            'BGL_LIFE_CONNECTOR' => 13,         // Shares Large Tasks -> deduplicated
        ];

        $routes = ReplyModelTest::collectRoutes($defaultProfile, $settings);
        $connectors = [
            10 => ['id' => 10, 'label' => 'Primary OpenAI', 'model' => 'gpt-4.1', 'driver' => 'openai'],
            11 => ['id' => 11, 'label' => 'Fast Local', 'model' => 'qwen-7b', 'driver' => 'openai'],
            12 => ['id' => 12, 'label' => 'Backup Claude', 'model' => 'claude-sonnet', 'driver' => 'anthropic'],
            13 => ['id' => 13, 'label' => 'Large Reasoning', 'model' => 'gpt-4.1-mini', 'driver' => 'openai'],
        ];

        $probedIds = [];
        $report = ReplyModelTest::run(
            static function (array $connector) use (&$probedIds): array {
                $id = (int) $connector['id'];
                $probedIds[] = $id;
                if ($id === 12) {
                    return ['status' => 'fail', 'ms' => 180, 'message' => 'HTTP 401 unauthorized'];
                }

                return ['status' => 'pass', 'ms' => 95, 'message' => 'OK'];
            },
            $routes,
            $connectors
        );

        self::assertTrue($report['ok']);
        self::assertTrue($report['dialogue_ready']);
        // Each unique connector ID is probed strictly once.
        self::assertSame([10, 11, 12, 13], $probedIds);

        $byRole = [];
        foreach ($report['results'] as $entry) {
            foreach ($entry['roles'] as $role) {
                $byRole[$role] = $entry;
            }
        }
        self::assertSame('pass', $byRole['Dialogue (Standard)']['status']);
        self::assertContains('Powerful', $byRole['Dialogue (Standard)']['roles']);
        self::assertContains('Small Tasks', $byRole['Fast']['roles']);
        self::assertContains('Background Life', $byRole['Large Tasks']['roles']);
        self::assertSame('fail', $byRole['Profile Backup']['status']);
        self::assertSame('skip', $byRole['Global Backup']['status']);
        self::assertSame('skip', $byRole['Decisions']['status']);

        // Lock enforcement: when lock is already held exclusively, withLock returns 429 busy.
        $lockPath = sys_get_temp_dir() . '/synth-reply-model-lock-' . bin2hex(random_bytes(6)) . '.lock';
        $holder = fopen($lockPath, 'c+');
        self::assertIsResource($holder);
        self::assertTrue(flock($holder, LOCK_EX | LOCK_NB));
        try {
            $busy = ReplyModelTest::withLock($lockPath, static fn (): array => ['ok' => true]);
            self::assertSame(429, $busy['http_status']);
            self::assertSame('busy', $busy['body']['code']);
        } finally {
            flock($holder, LOCK_UN);
            fclose($holder);
        }

        // Once released, withLock succeeds with 200.
        $free = ReplyModelTest::withLock($lockPath, static fn (): array => ['ok' => true, 'ran' => true]);
        self::assertSame(200, $free['http_status']);
        self::assertTrue($free['body']['ran']);
        @unlink($lockPath);
    }

    public function testHomeAndBglTwigTemplatesCompileWithoutSyntaxErrors(): void
    {
        $uiDir = dirname(__DIR__, 2) . '/ui';
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader($uiDir . '/templates'), ['strict_variables' => false]);

        foreach (['home.twig', 'roleplay-bgl.twig', 'components/top-nav.twig', 'components/synth-nav.twig', 'components/ui.twig'] as $template) {
            $loaded = $twig->load($template);
            self::assertNotNull($loaded, "Template {$template} should compile cleanly.");
        }
    }

    public function testReplyModelTestUsesCaseAccurateLlmConnectorClass(): void
    {
        self::assertTrue(
            class_exists(\Synth\Core\DbManager\Connectors\LLMConnector::class),
            'LLMConnector class must resolve with exact case on Linux autoloaders.'
        );
        $source = file_get_contents(dirname(__DIR__, 2) . '/managers/ServerStatus/ReplyModelTest.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('Connectors\\LlmConnector', $source);
        self::assertStringNotContainsString('new LlmConnector(', $source);
        self::assertStringContainsString('setOldGlobals(', $source);
    }

    public function testHomeAndBglRouteGuardsAndBodyLimitsAreConfigured(): void
    {
        $root = dirname(__DIR__, 2);

        $indexSource = file_get_contents($root . '/api/index.php');
        self::assertIsString($indexSource);
        self::assertStringContainsString("'health/llm' => 64", $indexSource);
        self::assertStringContainsString("'bgl/map-tiles' => 3145728", $indexSource);

        $replyModelsSource = file_get_contents($root . '/api/v1/reply-models.php');
        self::assertIsString($replyModelsSource);
        self::assertStringContainsString('RequestBody::refusalStatus($_SERVER, 64)', $replyModelsSource);
        self::assertStringContainsString("!== 'application/json'", $replyModelsSource);

        $mapTilesSource = file_get_contents($root . '/api/v1/bgl/map-tiles.php');
        self::assertIsString($mapTilesSource);
        self::assertStringNotContainsString('$isBrowser', $mapTilesSource);
        self::assertStringContainsString("synthManagementRequestRefusal(\$_SERVER, 'browser', true)", $mapTilesSource);

        $mapTileSource = file_get_contents($root . '/api/v1/bgl/map-tile.php');
        self::assertIsString($mapTileSource);
        self::assertStringContainsString('LocalAccess::allows(', $mapTileSource);
        self::assertStringNotContainsString("synthManagementRequestRefusal(\$_SERVER, 'browser')", $mapTileSource);

        $summarySource = file_get_contents($root . '/api/v1/home/summary.php');
        self::assertIsString($summarySource);
        self::assertStringNotContainsString('core_diary_result WHERE', $summarySource);
        self::assertStringContainsString("DiaryResultDao::current()->browserCount(['role' => 'player'])", $summarySource);
        self::assertStringContainsString("'active_playthrough_id'", $summarySource);

        $bglRosterSource = file_get_contents($root . '/api/v1/editing/bgl-roster.php');
        self::assertIsString($bglRosterSource);
        self::assertSame(1, substr_count($bglRosterSource, 'BglInception::plant('), 'bgl-roster.php must not duplicate BglInception::plant().');
        self::assertSame(1, substr_count($bglRosterSource, 'BglDrive::command('), 'bgl-roster.php must not duplicate BglDrive::command().');
    }
}

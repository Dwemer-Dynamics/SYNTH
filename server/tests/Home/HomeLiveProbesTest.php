<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\LLMConnector;
use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EntityEditor;
use Synth\Managers\ConfigManager\ConfigManager;

final class HomeLiveProbesTest extends DatabaseTestCase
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
    }

    public function testLlmConnectorClassAndProjectionOnLinux(): void
    {
        self::assertTrue(class_exists(LLMConnector::class));
        $llm = new LLMConnector();
        $fakeConnector = [
            'id' => 999999,
            'label' => 'Probe OpenAI',
            'driver' => 'openaijson',
            'service' => 'openai',
            'url' => 'http://127.0.0.1:1/v1/chat/completions',
            'model' => 'gpt-4.1-mini',
            'metadata' => '{}',
        ];
        $llm->setOldGlobals($fakeConnector);
        $projected = Bootstrap::config('CONNECTOR')['openaijson'] ?? [];
        self::assertSame('http://127.0.0.1:1/v1/chat/completions', $projected['url'] ?? null);
        self::assertSame('gpt-4.1-mini', $projected['model'] ?? null);
    }

    public function testContextEventDashboardTypeCountsFiltersByPlaythrough(): void
    {
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts) VALUES ('probe_alpha', 'a', 'pt-alpha', 100, 100, 100)"
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts) VALUES ('probe_beta', 'b', 'pt-beta', 101, 101, 101)"
        );

        $alphaRows = ContextEventDao::current()->dashboardTypeCounts('pt-alpha');
        $alphaTypes = array_column($alphaRows, 'type');
        self::assertContains('probe_alpha', $alphaTypes);
        self::assertNotContains('probe_beta', $alphaTypes);

        $allRows = ContextEventDao::current()->dashboardTypeCounts(null);
        $allTypes = array_column($allRows, 'type');
        self::assertContains('probe_alpha', $allTypes);
        self::assertContains('probe_beta', $allTypes);
    }

    public function testPlayerDiaryCountAndPlaythroughProfileCreatedAtOrder(): void
    {
        $count = DiaryResultDao::current()->browserCount(['role' => 'player']);
        self::assertGreaterThanOrEqual(0, $count);

        $list = EntityEditor::createDefault()->list('playthrough-profile', [
            'limit' => '25',
            'offset' => '0',
            'order' => '-created_at',
        ]);
        self::assertIsArray($list);
        self::assertArrayHasKey('items', $list);
    }

    public function testHomeSummaryAndBglRosterRoutesExecuteCleanlyAgainstPg(): void
    {
        $capture = new \stdClass();
        $capture->status = null;
        $capture->body = null;
        $capture->code = null;

        if (!function_exists('synthApiSend')) {
            eval('
                function synthApiSend(int $status, array $body): void {
                    $GLOBALS["__synth_probe_capture"]->status = $status;
                    $GLOBALS["__synth_probe_capture"]->body = $body;
                    $GLOBALS["__synth_probe_capture"]->code = null;
                }
                function synthApiRefuse(int $status, string $error, string $code = ""): void {
                    $GLOBALS["__synth_probe_capture"]->status = $status;
                    $GLOBALS["__synth_probe_capture"]->body = ["ok" => false, "error" => $error, "code" => $code];
                    $GLOBALS["__synth_probe_capture"]->code = $code;
                }
            ');
        }
        $GLOBALS['__synth_probe_capture'] = $capture;

        // 1. GET /api/v1/home/summary populates all 8 Chronicle keys, active_playthrough_id, and player_hero.
        $_GET = [];
        $route = 'home/summary';
        $method = 'GET';
        require dirname(__DIR__, 2) . '/api/v1/home/summary.php';

        self::assertSame(200, $capture->status);
        self::assertIsArray($capture->body);
        self::assertTrue($capture->body['ok'] ?? false);
        foreach (['days', 'npcs', 'lines', 'player_words', 'memories', 'player_diary', 'readables', 'deaths'] as $key) {
            self::assertArrayHasKey($key, $capture->body['chronicle'] ?? [], "Chronicle key '{$key}' missing.");
        }
        self::assertArrayHasKey('active_playthrough_id', $capture->body);
        self::assertArrayHasKey('portrait_media_id', $capture->body['player_hero'] ?? []);

        // 2. GET /api/v1/home/event-types?playthrough=pt-alpha returns scoped counts only.
        $conn = Database::getEntityManager()->getConnection();
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts) VALUES ('probe_only_alpha', 'a', 'pt-alpha', 100, 100, 100)"
        );
        $conn->executeStatement(
            "INSERT INTO public.core_context_event (type, data, sess, gamets, localts, ts) VALUES ('probe_only_beta', 'b', 'pt-beta', 101, 101, 101)"
        );
        $_GET = ['playthrough' => 'pt-alpha'];
        $route = 'home/event-types';
        $method = 'GET';
        require dirname(__DIR__, 2) . '/api/v1/home/event-types.php';
        self::assertSame(200, $capture->status);
        self::assertSame('playthrough', $capture->body['scope'] ?? null);
        self::assertSame('pt-alpha', $capture->body['playthrough_id'] ?? null);
        $returnedTypes = array_column($capture->body['items'] ?? [], 'event_type');
        self::assertContains('probe_only_alpha', $returnedTypes);
        self::assertNotContains('probe_only_beta', $returnedTypes);

        // 3. GET /api/v1/edit/bgl/current/player returns 200 ok.
        $_GET = [];
        $route = 'edit/bgl/current/player';
        $method = 'GET';
        require dirname(__DIR__, 2) . '/api/v1/editing/bgl-roster.php';
        self::assertSame(200, $capture->status);
        self::assertTrue($capture->body['ok'] ?? false);
        self::assertArrayHasKey('player', $capture->body);
    }
}

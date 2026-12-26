<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\BglNavGraph;
use Synth\Managers\BglManager\BglRoutes;

/**
 * Verifies POST /api/v1/bgl/nav-graph, BglNavGraphDao, BglNavGraph entity, and BglRoutes
 * on the unified canonical frame contract ([exterior, lower_plugin, local] + {nodes, links, doors}).
 */
final class BglNavUploadTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $base = '';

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
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        Database::reset();
        parent::tearDown();
    }

    private function startScratchServer(): void
    {
        if (is_resource($this->server)) {
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $root = dirname(__DIR__);
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => self::$testDatabaseName]);
        unset($env['PHPUNIT_TEST']);
        $env['SYNTH_BACKGROUND_START_SCRIPT'] = '/nonexistent-disposable-background-script';
        $env['SYNTH_BACKGROUND_PORT'] = '61999';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root, $root . '/router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
            $env
        );
        $this->base = "http://127.0.0.1:{$port}";
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        self::fail('The scratch test server did not start.');
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: string}
     */
    private function httpCall(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init($this->base . $path);
        $allow = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$allow): int {
                if (stripos($line, 'Allow:') === 0) {
                    $allow = trim(substr($line, 6));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, $raw, $allow];
    }

    /** @return array<string, mixed> */
    private function sampleUploadPayload(string $signature = '0123456789abcdef'): array
    {
        return [
            'type' => 'bgl.nav.graph',
            'signature' => $signature,
            'plugins' => ['Fallout4.esm', 'DLCRobot.esm'],
            'frames' => [
                ['plugin' => 'Fallout4.esm', 'local' => 0x3C, 'interior' => false],
                ['plugin' => 'DLCRobot.esm', 'local' => 0x100, 'interior' => true],
            ],
            'nodes' => [
                0, 0, 0, 0,
                0, 5000, 0, 0,
                0, 5000, 5000, 0,
                1, 100, 100, 0,
            ],
            'edges' => [0, 1, 1, 2],
            'doors' => [2, 3],
        ];
    }

    public function testValidateUploadNormalizesToOneFrameContractAndRoutesCleanly(): void
    {
        $row = BglRoutes::validateUpload($this->sampleUploadPayload('abcdef0123456789'));
        self::assertSame('abcdef0123456789', $row['signature']);
        self::assertSame(['fallout4.esm', 'dlcrobot.esm'], $row['plugins']);
        self::assertSame([
            [true, 'fallout4.esm', 0x3C],
            [false, 'dlcrobot.esm', 0x100],
        ], $row['frames']);
        self::assertSame(4, $row['node_count']);
        self::assertSame(3, $row['edge_count']);

        $from = [
            'interior' => false,
            'x' => 50.0,
            'y' => 0.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];
        $to = [
            'interior' => true,
            'x' => 110.0,
            'y' => 100.0,
            'z' => 0.0,
            'cell_form_id' => '0x01000100',
            'cell_plugin' => 'DLCRobot.esm',
            'worldspace_form_id' => null,
            'worldspace_plugin' => null,
        ];
        $route = BglRoutes::routeOnGraph($row, $from, $to);
        self::assertNotNull($route);
        // 50 snap + 5000 + 5000 + 256 door + 10 snap = 10316
        self::assertEqualsWithDelta(10316.0, $route['length'], 1.0);
        self::assertSame([[50, 0], [0, 0], [5000, 0], [5000, 5000]], $route['points']);
    }

    public function testValidateUploadRejectsMalformedIdsAndPayloadViolations(): void
    {
        $badCases = [
            'uppercase signature' => ['signature' => '0123456789ABCDEF'],
            'short signature' => ['signature' => '01234567'],
            'traversal plugin' => ['plugins' => ['../Fallout4.esm']],
            'bad plugin ext' => ['plugins' => ['Fallout4.txt']],
            'duplicate plugin case' => ['plugins' => ['Fallout4.esm', 'fallout4.esm']],
            'frame plugin unlisted' => ['frames' => [['plugin' => 'Missing.esp', 'local' => 60, 'interior' => false]]],
            'frame local zero' => ['frames' => [['plugin' => 'Fallout4.esm', 'local' => 0, 'interior' => false]]],
            'frame local overflow' => ['frames' => [['plugin' => 'Fallout4.esm', 'local' => 0x1000000, 'interior' => false]]],
            'frame esl overflow' => [
                'plugins' => ['Fallout4.esm', 'Light.esl'],
                'frames' => [['plugin' => 'Light.esl', 'local' => 0x1000, 'interior' => false]],
            ],
            'frame legacy rid key' => ['frames' => [['rid' => '0000003C', 'interior' => false]]],
            'node frame out of bounds' => ['nodes' => [9, 0, 0, 0]],
            'node coord out of range' => ['nodes' => [0, 5000000, 0, 0]],
            'edge self loop' => ['edges' => [1, 1]],
            'edge out of range' => ['edges' => [0, 99]],
            'door self loop' => ['doors' => [2, 2]],
            'unexpected top-level key' => ['extra_field' => true],
        ];

        foreach ($badCases as $label => $override) {
            $payload = array_merge($this->sampleUploadPayload(), $override);
            try {
                BglRoutes::validateUpload($payload);
                self::fail("Expected InvalidArgumentException for {$label}");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testDaoAndEntityPersistenceTouchAndKeepGraphsTrimming(): void
    {
        $sig1 = '1111111111111111';
        $sig2 = '2222222222222222';
        $sig3 = '3333333333333333';
        $sig4 = '4444444444444444';

        self::assertFalse(BglRoutes::known($sig1));
        self::assertNull(BglNavGraph::newestSignature(null));

        $stored1 = BglRoutes::storeUpload($this->sampleUploadPayload($sig1));
        self::assertSame(['nodes' => 4, 'edges' => 3], $stored1);
        self::assertTrue(BglRoutes::known($sig1));
        self::assertSame($sig1, BglNavGraph::newestSignature(null));

        $found = BglNavGraph::find(null, $sig1);
        self::assertNotNull($found);
        self::assertSame(4, $found['node_count']);
        self::assertSame(3, $found['edge_count']);
        self::assertSame(['fallout4.esm', 'dlcrobot.esm'], $found['plugins']);

        // Store 2 more graphs, then touch sig1 so sig2 is oldest and gets trimmed when sig4 arrives.
        BglRoutes::storeUpload($this->sampleUploadPayload($sig2));
        BglRoutes::storeUpload($this->sampleUploadPayload($sig3));
        self::assertTrue(BglNavGraph::touch(null, $sig1));
        self::assertSame($sig1, BglNavGraph::newestSignature(null));

        BglRoutes::storeUpload($this->sampleUploadPayload($sig4));
        self::assertNotNull(BglNavGraph::find(null, $sig1));
        self::assertNull(BglNavGraph::find(null, $sig2));
        self::assertNotNull(BglNavGraph::find(null, $sig3));
        self::assertNotNull(BglNavGraph::find(null, $sig4));
    }

    public function testHttpNavGraphEndpointEnforcesSecurityAndPersistsOnOneFrameContract(): void
    {
        $this->startScratchServer();

        // Wrong method -> 405 with Allow: POST.
        [$status, , $allow] = $this->httpCall('GET', '/api/v1/bgl/nav-graph');
        self::assertSame(405, $status);
        self::assertSame('POST', $allow);

        $checkBody = json_encode(['type' => 'bgl.nav.graph.check', 'signature' => 'aa11bb22cc33dd44'], JSON_THROW_ON_ERROR);
        $validHeaders = [
            'Content-Type: application/json',
            'X-Synth-Request: bgl-nav-graph',
        ];

        // Missing X-Synth-Request -> 403.
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, ['Content-Type: application/json']);
        self::assertSame(403, $status);
        self::assertSame('forbidden', json_decode($raw, true)['code'] ?? null);

        // Wrong X-Synth-Request marker -> 403.
        [$status] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, [
            'Content-Type: application/json',
            'X-Synth-Request: wrong-marker',
        ]);
        self::assertSame(403, $status);

        // Cross-origin -> 403.
        [$status] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, array_merge($validHeaders, [
            'Origin: http://evil.example',
        ]));
        self::assertSame(403, $status);

        // Forwarding header (non-direct loopback) -> 403 (loopback policy preserved).
        [$status] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, array_merge($validHeaders, [
            'X-Forwarded-For: 192.168.1.99',
        ]));
        self::assertSame(403, $status);

        // Query parameters refused -> 400.
        [$status] = $this->httpCall('POST', '/api/v1/bgl/nav-graph?extra=1', $checkBody, $validHeaders);
        self::assertSame(400, $status);

        // Non-JSON Content-Type -> 415.
        [$status] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, [
            'Content-Type: text/plain',
            'X-Synth-Request: bgl-nav-graph',
        ]);
        self::assertSame(415, $status);

        // Invalid signature -> 400.
        $badSig = json_encode(['type' => 'bgl.nav.graph.check', 'signature' => 'NOT-HEX'], JSON_THROW_ON_ERROR);
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $badSig, $validHeaders);
        self::assertSame(400, $status);
        self::assertSame('bad_body', json_decode($raw, true)['code'] ?? null);

        // Invalid frame ID in upload -> 400.
        $badUpload = $this->sampleUploadPayload('aa11bb22cc33dd44');
        $badUpload['frames'][0]['local'] = 0;
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', json_encode($badUpload, JSON_THROW_ON_ERROR), $validHeaders);
        self::assertSame(400, $status);
        self::assertSame('bad_body', json_decode($raw, true)['code'] ?? null);

        // Valid check before upload -> 200 known: false.
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, $validHeaders);
        self::assertSame(200, $status);
        self::assertSame([
            'type' => 'bgl.nav.graph.status',
            'signature' => 'aa11bb22cc33dd44',
            'known' => false,
        ], json_decode($raw, true));

        // Valid upload -> 200 stored with exact counts.
        $uploadJson = json_encode($this->sampleUploadPayload('aa11bb22cc33dd44'), JSON_THROW_ON_ERROR);
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $uploadJson, $validHeaders);
        self::assertSame(200, $status);
        self::assertSame([
            'type' => 'bgl.nav.graph.stored',
            'signature' => 'aa11bb22cc33dd44',
            'known' => true,
            'nodes' => 4,
            'edges' => 3,
        ], json_decode($raw, true));

        // Subsequent check -> 200 known: true.
        [$status, $raw] = $this->httpCall('POST', '/api/v1/bgl/nav-graph', $checkBody, $validHeaders);
        self::assertSame(200, $status);
        self::assertSame([
            'type' => 'bgl.nav.graph.status',
            'signature' => 'aa11bb22cc33dd44',
            'known' => true,
        ], json_decode($raw, true));

        // Confirm persisted row in DB routes cleanly via BglRoutes::route().
        $from = [
            'interior' => false,
            'x' => 10.0,
            'y' => 0.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];
        $to = [
            'interior' => false,
            'x' => 5010.0,
            'y' => 5000.0,
            'z' => 0.0,
            'cell_form_id' => null,
            'cell_plugin' => null,
            'worldspace_form_id' => '0x0000003C',
            'worldspace_plugin' => 'Fallout4.esm',
        ];
        $route = BglRoutes::route($from, $to);
        self::assertNotNull($route);
        self::assertEqualsWithDelta(10020.0, $route['length'], 1.0);
    }
}

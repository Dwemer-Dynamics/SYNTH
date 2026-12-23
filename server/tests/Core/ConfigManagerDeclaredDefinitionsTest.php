<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Managers\ConfigManager\CommentChance;
use Synth\Managers\ConfigManager\ConfigManager;

final class ConfigManagerDeclaredDefinitionsTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        parent::tearDown();
    }

    public function testDeclaredDefinitionsForwardsNumericMinMaxBoundsFromConfSchema(): void
    {
        require_once dirname(__DIR__, 2) . '/managers/ConfigManager/ConfigManager.php';

        $definitions = ConfigManager::declaredDefinitions();

        $expectedNumeric = [
            'WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS' => ['min' => 1, 'max' => 60],
            'WORLDKNOWLEDGE_RESULT_LIMIT' => ['min' => 1, 'max' => 5],
            'WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS' => ['min' => 1000, 'max' => 20000],
        ];
        foreach ($expectedNumeric as $key => $bounds) {
            self::assertArrayHasKey($key, $definitions, "Expected definition for {$key}");
            self::assertSame($bounds['min'], $definitions[$key]['min'] ?? null, "Unexpected min for {$key}");
            self::assertSame($bounds['max'], $definitions[$key]['max'] ?? null, "Unexpected max for {$key}");
        }

        // Boolean and string settings without numeric bounds must not emit min/max.
        foreach (['WORLDKNOWLEDGE_GAMEPLAY', 'WORLDKNOWLEDGE_RUMORS_REACH_MINOR', 'PROMPT_HEAD'] as $unboundedKey) {
            self::assertArrayHasKey($unboundedKey, $definitions, "Expected definition for {$unboundedKey}");
            self::assertArrayNotHasKey('min', $definitions[$unboundedKey], "{$unboundedKey} must not include min");
            self::assertArrayNotHasKey('max', $definitions[$unboundedKey], "{$unboundedKey} must not include max");
        }

        // Every editable conf_schema.json key matches its declared numeric min/max presence and value.
        $schema = synthFlattenConfSchema();
        foreach ($definitions as $key => $definition) {
            if (isset(CommentChance::LABELS[$key])) {
                self::assertSame(0, $definition['min']);
                self::assertSame(100, $definition['max']);
                continue;
            }
            self::assertArrayHasKey($key, $schema);
            $raw = $schema[$key];
            if (isset($raw['min']) && (is_int($raw['min']) || is_float($raw['min']))) {
                self::assertSame($raw['min'], $definition['min'] ?? null, "min mismatch on {$key}");
            } else {
                self::assertArrayNotHasKey('min', $definition, "unexpected min on {$key}");
            }
            if (isset($raw['max']) && (is_int($raw['max']) || is_float($raw['max']))) {
                self::assertSame($raw['max'], $definition['max'] ?? null, "max mismatch on {$key}");
            } else {
                self::assertArrayNotHasKey('max', $definition, "unexpected max on {$key}");
            }
        }
    }

    public function testEditConfigSchemaEndpointIncludesMinMaxBounds(): void
    {
        $this->startLoopbackServer();

        $ch = curl_init($this->baseUrl . '/api/v1/edit/config/_schema');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Sec-Fetch-Site: same-origin'],
        ]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        self::assertSame(200, $status, $raw);
        $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        self::assertTrue($body['ok'] ?? false);
        self::assertIsArray($body['entity']['settings'] ?? null);

        $byKey = [];
        foreach ($body['entity']['settings'] as $entry) {
            if (is_array($entry) && is_string($entry['key'] ?? null)) {
                $byKey[$entry['key']] = $entry;
            }
        }

        self::assertSame(1, $byKey['WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS']['min'] ?? null);
        self::assertSame(60, $byKey['WORLDKNOWLEDGE_RUMORS_MAX_AGE_DAYS']['max'] ?? null);
        self::assertSame(1, $byKey['WORLDKNOWLEDGE_RESULT_LIMIT']['min'] ?? null);
        self::assertSame(5, $byKey['WORLDKNOWLEDGE_RESULT_LIMIT']['max'] ?? null);
        self::assertSame(1000, $byKey['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS']['min'] ?? null);
        self::assertSame(20000, $byKey['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS']['max'] ?? null);

        self::assertArrayNotHasKey('min', $byKey['WORLDKNOWLEDGE_GAMEPLAY'] ?? []);
        self::assertArrayNotHasKey('max', $byKey['WORLDKNOWLEDGE_GAMEPLAY'] ?? []);
        self::assertArrayNotHasKey('min', $byKey['WORLDKNOWLEDGE_RUMORS_REACH_MINOR'] ?? []);
        self::assertArrayNotHasKey('max', $byKey['WORLDKNOWLEDGE_RUMORS_REACH_MINOR'] ?? []);
    }

    private function startLoopbackServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $root = dirname(__DIR__, 2);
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
        $this->baseUrl = "http://127.0.0.1:{$port}";
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        self::fail('The loopback test server did not start.');
    }
}

<?php declare(strict_types=1);

namespace Synth\Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// api/index.php -> api/routes.php -> api/v1/<area>/ against a throwaway php -S on loopback, served through
// router.php like the development server. Each adapter route must reach the same implementation as its legacy
// root entry point: the same request gets the same answer from both. The probes are invalid requests the legacy
// script refuses itself, so the comparison needs no game data.
final class ApiV1RoutesTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $base = '';

    protected function setUp(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);
        $root = dirname(__DIR__, 2);
        // The legacy entry points treat PHPUNIT_TEST as an in-process test run; the server must not inherit it.
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        // Like the other php -S tests: legacy main.php must not start the real background service, which outlives the test.
        $env['SYNTH_BACKGROUND_START_SCRIPT'] = '/nonexistent-disposable-background-script';
        $env['SYNTH_BACKGROUND_PORT'] = '61999';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, $root.'/router.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $root,
            $env
        );
        $this->base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        self::fail('The test server did not start');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: string} status, normalized body, Allow header
     */
    private function call(string $method, string $path, ?string $body = null, array $headers = ['Content-Type: application/json']): array
    {
        $ch = curl_init($this->base . $path);
        $allow = '';
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$allow): int {
                if (stripos($line, 'Allow:') === 0) {
                    $allow = trim(substr($line, 6));
                }
                return strlen($line);
            }]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        // Request ids and clocks differ between two calls; everything else must match.
        $raw = (string) preg_replace('/"(request_id|timestamp)":"[^"]*"/', '"$1":"-"', $raw);
        return [$status, $raw, $allow];
    }

    /** @return array<string, array{0: string, 1: string}> route, a wire type that belongs to it */
    public static function eventRoutes(): array
    {
        return [
            'context/event' => ['context/event', 'context'],
            'dialogue/request' => ['dialogue/request', 'activate'],
            'dialogue/spoken' => ['dialogue/spoken', 'speech_receipt'],
            'dialogue/cancel' => ['dialogue/cancel', 'cancel'],
            'user/input' => ['user/input', 'input_text'],
            'save/loaded' => ['save/loaded', 'init'],
            'locations/save' => ['locations/save', 'location_catalog'],
            'save/created' => ['save/created', 'save_created'],
            'narrator/checkpoint' => ['narrator/checkpoint', 'narrator_command'],
        ];
    }

    #[DataProvider('eventRoutes')]
    public function testEventRouteReachesMainPhpWithTheSameAnswer(string $route, string $type): void
    {
        $body = json_encode(['type' => $type]);
        $legacy = $this->call('POST', '/main.php', $body);
        self::assertGreaterThanOrEqual(400, $legacy[0]);
        self::assertLessThan(500, $legacy[0]);
        self::assertSame($legacy, $this->call('POST', "/api/v1/$route", $body));
        // Method, content type and malformed JSON are refused by the shared decoder with the legacy answers.
        self::assertSame($this->call('POST', '/main.php', '{bad'), $this->call('POST', "/api/v1/$route", '{bad'));
        self::assertSame($this->call('POST', '/main.php', $body, ['Content-Type: text/plain']),
            $this->call('POST', "/api/v1/$route", $body, ['Content-Type: text/plain']));
    }

    #[DataProvider('eventRoutes')]
    public function testEventRouteRefusesAnotherRoutesType(string $route): void
    {
        [$status, $body] = $this->call('POST', "/api/v1/$route", json_encode(['type' => 'equipment']));
        self::assertSame(422, $status);
        self::assertSame('route_type_mismatch', json_decode($body, true)['code'] ?? null);
    }

    public function testNarratorCheckpointAcceptsACommandAndAReceiptButNotATurn(): void
    {
        $receipt = json_encode(['type' => 'narrator_receipt']);
        self::assertSame($this->call('POST', '/main.php', $receipt), $this->call('POST', '/api/v1/narrator/checkpoint', $receipt));
        [$status, $body] = $this->call('POST', '/api/v1/narrator/checkpoint', json_encode(['type' => 'narrator_turn']));
        self::assertSame(422, $status);
        self::assertSame('route_type_mismatch', json_decode($body, true)['code'] ?? null);
    }

    public function testReadablesReadNeedsAReadingEvent(): void
    {
        [$status, $body] = $this->call('POST', '/api/v1/readables/read', json_encode(['type' => 'context', 'payload' => ['world' => []]]));
        self::assertSame(422, $status);
        self::assertSame('route_type_mismatch', json_decode($body, true)['code'] ?? null);
        $event = json_encode(['type' => 'context', 'payload' => ['reading_event' => []]]);
        self::assertSame($this->call('POST', '/main.php', $event), $this->call('POST', '/api/v1/readables/read', $event));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function gameDataRoutes(): array
    {
        return ['npc/add' => ['npc/add', 'actor_profile'], 'plugins/manifest' => ['plugins/manifest', 'loaded_plugins']];
    }

    #[DataProvider('gameDataRoutes')]
    public function testGameDataRouteReachesTheGameDataEndpoint(string $route, string $type): void
    {
        self::assertLessThan(500, $this->call('POST', "/api/v1/$route", json_encode(['type' => $type]))[0]);
        // A body the endpoint refuses on its own (gamedata.php was deleted in R06) is left for it to refuse.
        [$status, $answer] = $this->call('POST', "/api/v1/$route", '{bad');
        self::assertSame(400, $status);
        self::assertSame('Invalid JSON', json_decode($answer, true)['error'] ?? null);
        [$status, $answer] = $this->call('POST', "/api/v1/$route", json_encode(['type' => 'equipment']));
        self::assertSame(422, $status);
        self::assertSame('route_type_mismatch', json_decode($answer, true)['code'] ?? null);
    }

    public function testSpeechAndVisionReachTheirEndpoints(): void
    {
        // stt.php was deleted (R06); the route answers a body without metadata itself.
        [$status, $answer] = $this->call('POST', '/api/v1/speech/transcribe', 'x', ['Content-Type: text/plain']);
        self::assertSame(400, $status);
        self::assertSame('Missing STT metadata', json_decode($answer, true)['error'] ?? null);
        self::assertSame($this->call('POST', '/itt.php', '{bad'), $this->call('POST', '/api/v1/vision/describe', '{bad'));
    }

    public function testHealthReachesHealthPhp(): void
    {
        self::assertSame($this->call('GET', '/health.php?check=live'), $this->call('GET', '/api/v1/health/live'));
        self::assertSame($this->call('GET', '/health.php?check=db'), $this->call('GET', '/api/v1/health/db'));
        self::assertSame($this->call('GET', '/health.php'), $this->call('GET', '/api/v1/health'));
    }

    public function testMessagesReachTtsStatusPhp(): void
    {
        self::assertSame($this->call('GET', '/tts_status.php?cache_key=not-a-key'), $this->call('GET', '/api/v1/messages/not-a-key'));
    }

    public function testWrongMethodIsRefusedWithAllow(): void
    {
        [$status, $body, $allow] = $this->call('GET', '/api/v1/user/input');
        self::assertSame(405, $status);
        self::assertSame('POST', $allow);
        self::assertSame('Method not allowed', json_decode($body, true)['error'] ?? null);
        [$status, , $allow] = $this->call('POST', '/api/v1/health');
        self::assertSame(405, $status);
        self::assertSame('GET, HEAD', $allow);
    }

    public function testUnknownRouteIs404WithAGenericError(): void
    {
        [$status, $body] = $this->call('GET', '/api/v1/no/such/route');
        self::assertSame(404, $status);
        self::assertSame('Route not found', json_decode($body, true)['error'] ?? null);
    }

    // The edit API describes itself without touching the database; every refusal below is decided before any read.
    public function testEditApiDescribesItselfAndRefusesWhatIsNotAllowlisted(): void
    {
        [$status, $body] = $this->call('GET', '/api/v1/edit');
        self::assertSame(200, $status);
        $decoded = json_decode($body, true);
        $entities = array_column($decoded['entities'], null, 'name');
        self::assertSame(['config', 'api-badge', 'npc'], array_slice(array_keys($entities), 0, 3));
        self::assertSame(['value'], $entities['config']['writable_fields']);
        // Composite keys come from the mapping, in column order; the API key itself is write-only.
        self::assertSame(['refid', 'plugin'], $entities['npc-actor']['key']);
        self::assertSame(['playthrough_id', 'location_id'], $entities['location-state']['key']);
        self::assertSame(['list', 'read'], $entities['memory']['operations']);
        self::assertTrue(array_column($entities['api-badge']['fields'], null, 'name')['api_key']['write_only']);

        [$status, $body] = $this->call('GET', '/api/v1/edit/no-such-entity');
        self::assertSame([404, 'unknown_entity'], [$status, json_decode($body, true)['code'] ?? null]);
        [$status, , $allow] = $this->call('PUT', '/api/v1/edit/npc/1', '{}');
        self::assertSame([405, 'GET, HEAD, PATCH, DELETE'], [$status, $allow]);
        // A generic write needs the X-Synth-Request marker, and a cross-origin one is refused; both before any read.
        [$status, $body] = $this->call('PATCH', '/api/v1/edit/npc/1', '{"npc_name":"x"}');
        self::assertSame([403, 'forbidden'], [$status, json_decode($body, true)['code'] ?? null]);
        [$status] = $this->call('PATCH', '/api/v1/edit/npc/1', '{"npc_name":"x"}', ['Content-Type: application/json', 'X-Synth-Request: edit-api', 'Origin: http://evil.example']);
        self::assertSame(403, $status);
        [$status] = $this->call('DELETE', '/api/v1/edit/api-badge/local/1', null, ['X-Synth-Request: edit-api', 'Sec-Fetch-Site: cross-site']);
        self::assertSame(403, $status);
        [$status] = $this->call('GET', '/api/v1/edit/config/a/b');
        self::assertSame(404, $status);
        [$status, , $allow] = $this->call('POST', '/api/v1/edit');
        self::assertSame([405, 'GET, HEAD'], [$status, $allow]);
        // A cross-origin browser write is refused before the body is read.
        [$status] = $this->call('PATCH', '/api/v1/edit/config/CONTEXT_HISTORY', '{"value":5}', ['Content-Type: application/json', 'Origin: http://evil.example']);
        self::assertSame(403, $status);
    }

    // The four read-style routes decide their refusals before any database read: method, body size, shape and type.
    public function testHistoryNpcViewObserveAndNarratorTranscribeRefuseBadRequests(): void
    {
        foreach (['context/history', 'npc/view', 'dialogue/observe', 'narrator/transcribe'] as $route) {
            [$status, , $allow] = $this->call('GET', "/api/v1/$route");
            self::assertSame([405, 'POST'], [$status, $allow], $route);
        }
        foreach ([['context/history', 'history.read', 'npc.view.read'], ['npc/view', 'npc.view.read', 'history.read']] as [$route, $type, $wrongType]) {
            [$status, $body] = $this->call('POST', "/api/v1/$route", '{"type":"' . $wrongType . '"}');
            self::assertSame([400, 'invalid_request'], [$status, json_decode($body, true)['code'] ?? null], $route);
            [$status] = $this->call('POST', "/api/v1/$route", '[1]');
            self::assertSame(400, $status, $route);
            [$status] = $this->call('POST', "/api/v1/$route", '{"type":"' . $type . '","pad":"' . str_repeat('x', 2000) . '"}');
            self::assertSame(413, $status, "$route body limit");
        }
        // An ordinary context event is not observed dialogue.
        [$status, $body] = $this->call('POST', '/api/v1/dialogue/observe', '{"type":"context","payload":{}}');
        self::assertSame([422, 'route_type_mismatch'], [$status, json_decode($body, true)['code'] ?? null]);
    }

    public function testExtensionRoutesListRefuseAndNeverLeakDetails(): void
    {
        [$status, $body] = $this->call('GET', '/api/v1/extensions');
        self::assertSame(200, $status);
        $decoded = json_decode($body, true);
        self::assertTrue($decoded['ok'] ?? false);
        self::assertContains('talk-awareness', array_column($decoded['extensions'], 'id'));
        self::assertSame(['id', 'name', 'version', 'description', 'enabled', 'status', 'failures'], array_keys($decoded['extensions'][0]));

        [$status, , $allow] = $this->call('POST', '/api/v1/extensions', '');
        self::assertSame([405, 'GET, HEAD'], [$status, $allow]);
        [$status, , $allow] = $this->call('GET', '/api/v1/extensions/talk-awareness/enable');
        self::assertSame([405, 'POST'], [$status, $allow]);

        // Ids outside the registry (unknown, traversal-shaped, wrong case) are refused before any state is touched.
        foreach (['nope', 'Talk-Awareness', 'talk-awareness%2F..'] as $id) {
            [$status, $body] = $this->call('POST', "/api/v1/extensions/$id/enable", '');
            self::assertSame(404, $status, $id);
            self::assertStringNotContainsString('/', (string) (json_decode($body, true)['error'] ?? ''), $id);
        }
        [$status] = $this->call('POST', '/api/v1/extensions/talk-awareness/explode', '');
        self::assertSame(404, $status);
        // A cross-origin browser request is refused.
        [$status] = $this->call('POST', '/api/v1/extensions/talk-awareness/disable', '', ['Content-Type: application/json', 'Origin: http://evil.example']);
        self::assertSame(403, $status);
    }

    public function testPathInfoFormReachesTheSameRoute(): void
    {
        self::assertSame($this->call('GET', '/api/v1/health/live'), $this->call('GET', '/api/index.php/v1/health/live'));
    }

    public function testTtsRoutesAreGuardedAdaptersOverTheVoiceHandlers(): void
    {
        // Without the dashboard token each route answers the guard's refusal before any database or provider work.
        self::assertSame(403, $this->call('POST', '/api/v1/tts/voice-preview', json_encode(['npc_id' => 1]))[0]);
        self::assertSame($this->call('POST', '/api/v1/voice/samples.php', json_encode(['voice_id' => 'x'])), $this->call('POST', '/api/v1/tts/voice-samples', json_encode(['voice_id' => 'x'])));
        self::assertSame(403, $this->call('POST', '/api/v1/tts/voice-sample', json_encode(['voice_id' => 'x']))[0]);
        [$status, $body] = $this->call('POST', '/api/v1/tts/studio', '{}');
        self::assertSame(403, $status);
        self::assertSame('error', json_decode($body, true)['status'] ?? null);
        [$status, , $allow] = $this->call('GET', '/api/v1/tts/studio');
        self::assertSame([405, 'POST'], [$status, $allow]);
    }

    public function testRealScriptsUnderApiV1KeepWorking(): void
    {
        [$status, $body] = $this->call('POST', '/api/v1/voice/preview.php', json_encode(['npc_id' => 1, 'text' => 'Hello']));
        self::assertSame(403, $status);
        self::assertSame('csrf', json_decode($body, true)['code'] ?? null);
    }
}

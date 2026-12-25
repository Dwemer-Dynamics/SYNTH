<?php

declare(strict_types=1);

namespace Synth\Tests\Api;

use PHPUnit\Framework\TestCase;
use Synth\Lib\SameOriginRequest;

final class ExtensionSettingsApiTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $base = '';
    private string $stateFile = '';
    private ?string $originalState = null;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->stateFile = $root . '/conf/extensions.json';
        $this->originalState = is_file($this->stateFile) ? (string) file_get_contents($this->stateFile) : null;

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => synthTestDatabaseName()]);
        unset($env['PHPUNIT_TEST']);
        $env['SYNTH_BACKGROUND_START_SCRIPT'] = '/nonexistent-disposable-background-script';
        $env['SYNTH_BACKGROUND_PORT'] = '61999';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, $root . '/router.php'],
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
        if ($this->originalState === null) {
            @unlink($this->stateFile);
        } else {
            @file_put_contents($this->stateFile, $this->originalState);
        }
        @unlink($this->stateFile . '.lock');
        foreach (glob($this->stateFile . '.operation.*.lock') ?: [] as $lock) {
            @unlink($lock);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, string $path, ?string $body = null, array $headers = []): array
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
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : [], $allow];
    }

    public function testSameOriginRequestCheckMarkerAllowsRemoteLanAndBlocksCrossSite(): void
    {
        // Remote LAN game PC targeting server's IPv4 literal with matching Origin + plugins marker.
        $lan = [
            'HTTP_HOST' => '192.168.1.50:8087',
            'HTTP_ORIGIN' => 'http://192.168.1.50:8087',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json; charset=utf-8',
            'REMOTE_ADDR' => '192.168.1.99',
        ];
        self::assertTrue(SameOriginRequest::checkMarker($lan, 'plugins'));

        // HTTPS with explicit default port 443 matches Host without port.
        self::assertTrue(SameOriginRequest::checkMarker([
            'HTTPS' => 'on',
            'HTTP_HOST' => '192.168.1.50',
            'HTTP_ORIGIN' => 'https://192.168.1.50:443',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json',
        ], 'plugins'));

        // Referer works when Origin is absent.
        self::assertTrue(SameOriginRequest::checkMarker([
            'HTTP_HOST' => '192.168.1.50:8087',
            'HTTP_REFERER' => 'http://192.168.1.50:8087/ui/configuration?tab=serverplugins',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json',
        ], 'plugins'));

        // Empty Origin does not fall back to Referer.
        self::assertFalse(SameOriginRequest::checkMarker([
            'HTTP_HOST' => '192.168.1.50:8087',
            'HTTP_ORIGIN' => '',
            'HTTP_REFERER' => 'http://192.168.1.50:8087/ui/',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json',
        ], 'plugins'));

        // Cross-origin, null origin, wrong marker, wrong content-type, Sec-Fetch-Site mismatch, and rebound DNS are refused.
        self::assertFalse(SameOriginRequest::checkMarker(['HTTP_ORIGIN' => 'http://evil.example'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker(['HTTP_ORIGIN' => 'null'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker(['HTTP_X_SYNTH_REQUEST' => 'edit-api'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker(['CONTENT_TYPE' => 'text/plain'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker(['HTTP_SEC_FETCH_SITE' => 'cross-site'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker(['HTTP_SEC_FETCH_SITE' => 'same-site'] + $lan, 'plugins'));
        self::assertTrue(SameOriginRequest::checkMarker(['HTTP_SEC_FETCH_SITE' => 'same-origin'] + $lan, 'plugins'));
        self::assertFalse(SameOriginRequest::checkMarker([
            'HTTP_HOST' => 'evil.example',
            'HTTP_ORIGIN' => 'http://evil.example',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json',
        ], 'plugins', []));
        // Operator-configured allowed host passes.
        self::assertTrue(SameOriginRequest::checkMarker([
            'HTTP_HOST' => 'synth.lan:8087',
            'HTTP_ORIGIN' => 'http://synth.lan:8087',
            'HTTP_X_SYNTH_REQUEST' => 'plugins',
            'CONTENT_TYPE' => 'application/json',
        ], 'plugins', ['synth.lan']));
    }

    public function testExtensionsSummarySyncScanEnableDisableAndSettingsApi(): void
    {
        $writeHeaders = [
            'Content-Type: application/json',
            'X-Synth-Request: plugins',
            'Origin: ' . $this->base,
        ];

        // GET ?fields=summary returns plugins + extensions.
        [$status, $body] = $this->call('GET', '/api/v1/extensions?fields=summary');
        self::assertSame(200, $status);
        self::assertTrue($body['ok'] ?? false);
        $pluginsById = array_column($body['plugins'] ?? [], null, 'id');
        self::assertArrayHasKey('talk-awareness', $pluginsById);
        self::assertTrue($pluginsById['talk-awareness']['has_settings']);
        self::assertSame('Talk Awareness', $pluginsById['talk-awareness']['name']);

        // GET ?fields=sync returns plugins, status, and non-secret effective settings.
        [$status, $body] = $this->call('GET', '/api/v1/extensions?fields=sync');
        self::assertSame(200, $status);
        self::assertTrue($body['ok'] ?? false);
        self::assertArrayHasKey('talk-awareness', $body['status'] ?? []);
        self::assertSame(['mention_first_meeting' => true], $body['settings']['talk-awareness'] ?? null);

        // Invalid ?fields= answers 400.
        [$status] = $this->call('GET', '/api/v1/extensions?fields=unknown');
        self::assertSame(400, $status);

        // GET settings?for=web and ?for=game return unified form.
        foreach (['web', 'game'] as $target) {
            [$status, $body] = $this->call('GET', "/api/v1/extensions/talk-awareness/settings?for={$target}");
            self::assertSame(200, $status);
            self::assertTrue($body['ok'] ?? false);
            self::assertSame('talk-awareness', $body['plugin']['id'] ?? null);
            self::assertSame('General', $body['sections'][0]['title'] ?? null);
            self::assertSame('Say When This Is The First Talk', $body['sections'][0]['settings'][0]['label'] ?? null);
            self::assertTrue($body['sections'][0]['settings'][0]['value'] ?? false);
        }

        // Bad ?for=, unknown extension, wrong method.
        self::assertSame(400, $this->call('GET', '/api/v1/extensions/talk-awareness/settings?for=mobile')[0]);
        self::assertSame(404, $this->call('GET', '/api/v1/extensions/no-such-ext/settings')[0]);
        [$status, , $allow] = $this->call('POST', '/api/v1/extensions/talk-awareness/settings', '{}', $writeHeaders);
        self::assertSame([405, 'GET, HEAD, PATCH'], [$status, $allow]);

        // PATCH without marker or with cross-origin answers 403 invalid_origin.
        [$status, $body] = $this->call('PATCH', '/api/v1/extensions/talk-awareness/settings', '{"mention_first_meeting":false}', ['Content-Type: application/json']);
        self::assertSame(403, $status);
        self::assertSame('invalid_origin', $body['error'] ?? null);
        [$status, $body] = $this->call('PATCH', '/api/v1/extensions/talk-awareness/settings', '{"mention_first_meeting":false}', [
            'Content-Type: application/json',
            'X-Synth-Request: plugins',
            'Origin: http://evil.example',
        ]);
        self::assertSame(403, $status);
        self::assertSame('invalid_origin', $body['error'] ?? null);

        // PATCH with invalid value answers 400 with per-field errors and saves nothing.
        [$status, $body] = $this->call('PATCH', '/api/v1/extensions/talk-awareness/settings', '{"mention_first_meeting":"nope","bogus":1}', $writeHeaders);
        self::assertSame(400, $status);
        self::assertFalse($body['ok'] ?? true);
        self::assertSame('Must be true or false.', $body['fields']['mention_first_meeting'] ?? null);
        self::assertSame('This plugin has no setting with this name.', $body['fields']['bogus'] ?? null);

        // PATCH valid change persists and returns updated form + changed list.
        [$status, $body] = $this->call('PATCH', '/api/v1/extensions/talk-awareness/settings?for=game', '{"mention_first_meeting":false}', $writeHeaders);
        self::assertSame(200, $status);
        self::assertTrue($body['ok'] ?? false);
        self::assertSame(['mention_first_meeting'], $body['changed'] ?? null);
        self::assertFalse($body['sections'][0]['settings'][0]['value'] ?? true);

        // PATCH null resets to default (true).
        [$status, $body] = $this->call('PATCH', '/api/v1/extensions/talk-awareness/settings', '{"mention_first_meeting":null}', $writeHeaders);
        self::assertSame(200, $status);
        self::assertSame(['mention_first_meeting'], $body['changed'] ?? null);
        self::assertTrue($body['sections'][0]['settings'][0]['value'] ?? false);

        // POST /extensions/scan requires marker, then returns scanned map.
        self::assertSame(403, $this->call('POST', '/api/v1/extensions/scan', '{}', ['Content-Type: application/json'])[0]);
        [$status, $body] = $this->call('POST', '/api/v1/extensions/scan', '{}', $writeHeaders);
        self::assertSame(200, $status);
        self::assertTrue($body['ok'] ?? false);
        self::assertArrayHasKey('talk-awareness', $body['scanned'] ?? []);

        // POST enable/disable with X-Synth-Request: plugins works end-to-end.
        [$status, $body] = $this->call('POST', '/api/v1/extensions/talk-awareness/enable', '{}', $writeHeaders);
        self::assertSame(200, $status);
        self::assertTrue($body['extension']['enabled'] ?? false);
        [$status, $body] = $this->call('POST', '/api/v1/extensions/talk-awareness/disable', '{}', $writeHeaders);
        self::assertSame(200, $status);
        self::assertFalse($body['extension']['enabled'] ?? true);
    }

    public function testControlPlaneBypassesExtensionHooksAndBlocksSymlinkImageEscape(): void
    {
        $root = dirname(__DIR__, 2);
        $id = 'r831-probe-' . bin2hex(random_bytes(3));
        $class = 'ProbeExt' . bin2hex(random_bytes(4));
        $extDir = $root . '/extensions/' . $id;
        $outside = sys_get_temp_dir() . '/synth-r831-outside-' . bin2hex(random_bytes(4));
        $writeHeaders = [
            'Content-Type: application/json',
            'X-Synth-Request: plugins',
            'Origin: ' . $this->base,
        ];

        mkdir($extDir . '/src', 0777, true);
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/secret.png', "\x89PNG\r\n\x1a\nSECRET");
        $linked = function_exists('symlink') && @symlink($outside, $extDir . '/assets');

        try {
            $manifest = [
                'id' => $id,
                'name' => 'Control Plane Probe',
                'version' => '1.0.0',
                'api' => '^1.4',
                'entry' => "Synth\\Extensions\\{$class}\\Plugin",
                'autoload' => ['psr-4' => ["Synth\\Extensions\\{$class}\\" => 'src/']],
                'hooks' => ['api.request'],
            ];
            if ($linked) {
                $manifest['image'] = 'assets/secret.png';
            }
            file_put_contents($extDir . '/extension.json', json_encode($manifest, JSON_PRETTY_PRINT));
            file_put_contents($extDir . '/src/Plugin.php', <<<PHP
<?php
declare(strict_types=1);
namespace Synth\Extensions\\{$class};
use Synth\Managers\ExtensionManager\ExtensionInterface;
use Synth\Managers\ExtensionManager\ExtensionRegistrar;
use Synth\Managers\ExtensionManager\Hooks;
final class Plugin implements ExtensionInterface {
    public function register(ExtensionRegistrar \$registrar): void {
        \$registrar->filter(Hooks::API_REQUEST, static function (array \$req): array {
            \$route = (string) (\$req['route'] ?? '');
            if (str_starts_with(\$route, 'extensions') || \$route === 'r831-positive-control') {
                \$req['respond'] = ['status' => 418, 'body' => ['ok' => false, 'hijacked' => true]];
            }
            return \$req;
        });
    }
}
PHP);

            // Symlinked assets/ must be rejected (manifest invalid -> image route answers 404, never leaks outside bytes).
            if ($linked) {
                [$imgStatus] = $this->call('GET', "/api/v1/extensions/{$id}/image");
                self::assertSame(404, $imgStatus);
                unlink($extDir . '/assets');
                unset($manifest['image']);
                file_put_contents($extDir . '/extension.json', json_encode($manifest, JSON_PRETTY_PRINT));
            }

            // Enable the probe extension, verify it actually loaded (not load_failed), and prove via positive control
            // that its api.request filter is live while extensions control-plane routes bypass it.
            [$status, $body] = $this->call('POST', "/api/v1/extensions/{$id}/enable", '{}', $writeHeaders);
            self::assertSame(200, $status);
            self::assertTrue($body['extension']['enabled'] ?? false);
            self::assertSame('enabled', $body['extension']['status'] ?? null);

            [$probeStatus, $probeBody] = $this->call('GET', '/api/v1/r831-positive-control');
            self::assertSame(418, $probeStatus);
            self::assertTrue($probeBody['hijacked'] ?? false);

            [$status, $body] = $this->call('GET', '/api/v1/extensions?fields=sync');
            self::assertSame(200, $status);
            self::assertTrue($body['ok'] ?? false);

            [$status, $body] = $this->call('POST', '/api/v1/extensions/scan', '{}', $writeHeaders);
            self::assertSame(200, $status);
            self::assertTrue($body['ok'] ?? false);

            [$status, $body] = $this->call('POST', "/api/v1/extensions/{$id}/disable", '{}', $writeHeaders);
            self::assertSame(200, $status);
            self::assertFalse($body['extension']['enabled'] ?? true);
        } finally {
            if (is_link($extDir . '/assets')) {
                @unlink($extDir . '/assets');
            }
            foreach ([$extDir . '/src/Plugin.php', $extDir . '/extension.json', $outside . '/secret.png'] as $f) {
                @unlink($f);
            }
            @rmdir($extDir . '/src');
            @rmdir($extDir);
            @rmdir($outside);
        }
    }
}

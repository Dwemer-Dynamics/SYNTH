<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

use Synth\Managers\LocationManager\LocationStore;
use Synth\Managers\TtsStudio\VoiceSampleStore;
use Synth\Managers\TtsStudio\VoiceTypeManifest;

final class InitStatusAndVoiceTypesTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';
    /** @var list<string> */
    private array $tempDirs = [];
    /** @var list<string> */
    private array $createdVoiceFiles = [];
    private ?string $savedManifestBytes = null;
    private bool $hadOriginalManifest = false;

    public function setUp(): void
    {
        parent::setUp();
        $manifestPath = $this->engineVoiceDir() . DIRECTORY_SEPARATOR . VoiceTypeManifest::FILE_NAME;
        if (is_file($manifestPath)) {
            $this->hadOriginalManifest = true;
            $bytes = file_get_contents($manifestPath);
            $this->savedManifestBytes = is_string($bytes) ? $bytes : null;
            @unlink($manifestPath);
        } else {
            $this->hadOriginalManifest = false;
            $this->savedManifestBytes = null;
        }
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        foreach ($this->createdVoiceFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->createdVoiceFiles = [];

        $manifestPath = $this->engineVoiceDir() . DIRECTORY_SEPARATOR . VoiceTypeManifest::FILE_NAME;
        if ($this->hadOriginalManifest && $this->savedManifestBytes !== null) {
            file_put_contents($manifestPath, $this->savedManifestBytes);
        } elseif (is_file($manifestPath)) {
            @unlink($manifestPath);
        }

        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    public function testManifestNormalizesIdsAndRejectsPathTraversal(): void
    {
        self::assertSame('maleeventoned', VoiceTypeManifest::normalizeId('MaleEvenToned'));
        self::assertSame('robot_mrhandy-01', VoiceTypeManifest::normalizeId('  Robot_MrHandy-01  '));
        self::assertSame(
            ['maleeventoned', 'femaleboston'],
            VoiceTypeManifest::normalizeIds(['MaleEvenToned', 'femaleboston', 'maleeventoned'])
        );

        $invalid = [
            '',
            '   ',
            '../evil',
            '..\\evil',
            'sub/voice',
            'sub\\voice',
            '.hidden',
            'voice.wav',
            '-leading',
            "bad\0null",
            str_repeat('a', 129),
            123,
        ];
        foreach ($invalid as $bad) {
            self::assertNull(VoiceTypeManifest::normalizeId($bad), 'Expected invalid voice ID to be rejected');
            try {
                VoiceTypeManifest::normalizeIds([$bad]);
                self::fail('Expected InvalidArgumentException for invalid voice ID.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testManifestAtomicRecordMissingAndLoadOrderDrift(): void
    {
        $dir = $this->makeTempDir();
        $manifest = new VoiceTypeManifest($dir);

        self::assertSame([
            'needs_sync' => true,
            'reason' => 'never_exported',
            'total' => 0,
            'missing' => 0,
            'unavailable' => 0,
        ], $manifest->syncStatus(null));

        $this->writeMinimalWav($dir . DIRECTORY_SEPARATOR . 'maleeventoned.wav');
        self::assertSame(['femaleboston'], $manifest->missing(['MaleEvenToned', 'FemaleBoston']));

        $hashA = LocationStore::fingerprint(['Fallout4.esm']);
        $recorded = $manifest->record(['MaleEvenToned', 'FemaleBoston'], 0, $hashA);
        self::assertSame(['maleeventoned', 'femaleboston'], $recorded['voice_types']);
        self::assertSame(0, $recorded['unavailable']);
        self::assertSame($hashA, $recorded['load_order_hash']);
        self::assertNotEmpty($recorded['recorded_at']);

        // Hidden dotfiles must never appear in read-only VoiceSampleStore::listSamples().
        $listed = VoiceSampleStore::listSamples($dir);
        self::assertCount(1, $listed);
        self::assertSame('maleeventoned', $listed[0]['voice_id']);

        self::assertSame([
            'needs_sync' => true,
            'reason' => 'missing_samples',
            'total' => 2,
            'missing' => 1,
            'unavailable' => 0,
        ], $manifest->syncStatus($hashA));

        $manifest->record(['MaleEvenToned', 'FemaleBoston'], 1, $hashA);
        self::assertSame([
            'needs_sync' => false,
            'reason' => null,
            'total' => 2,
            'missing' => 1,
            'unavailable' => 1,
        ], $manifest->syncStatus($hashA));

        $hashB = LocationStore::fingerprint(['Fallout4.esm', 'DLCRobot.esm']);
        self::assertSame([
            'needs_sync' => true,
            'reason' => 'load_order_changed',
            'total' => 2,
            'missing' => 1,
            'unavailable' => 1,
        ], $manifest->syncStatus($hashB));

        self::assertSame([
            'needs_sync' => false,
            'reason' => null,
            'total' => 2,
            'missing' => 1,
            'unavailable' => 1,
        ], $manifest->syncStatus(null));

        $leftovers = glob($dir . DIRECTORY_SEPARATOR . '.voice-types.*.tmp') ?: [];
        self::assertSame([], $leftovers);
    }

    public function testInitStatusAndVoiceTypesHttpEndpoints(): void
    {
        $this->startLoopbackServer();

        [$status, $body, $headers] = $this->http('GET', '/api/v1/init-status');
        self::assertSame(200, $status, $body);
        self::assertSame('no-store', strtolower($headers['cache-control'] ?? ''));
        self::assertSame('nosniff', strtolower($headers['x-content-type-options'] ?? ''));
        $init = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertTrue($init['ok'] ?? false);
        self::assertTrue($init['needs_init'] ?? false);
        self::assertSame(['needs_sync' => true, 'reason' => 'empty'], $init['locations'] ?? null);
        self::assertSame([
            'supported' => false,
            'needs_sync' => false,
            'reason' => null,
            'curated_masters' => true,
        ], $init['factions'] ?? null);
        self::assertSame([
            'needs_sync' => true,
            'reason' => 'never_exported',
            'total' => 0,
            'missing' => 0,
            'unavailable' => 0,
        ], $init['voices'] ?? null);
        self::assertArrayNotHasKey('map_tiles', $init);

        [$headStatus, $headBody, $headHeaders] = $this->http('HEAD', '/api/v1/init-status');
        self::assertSame(200, $headStatus);
        self::assertSame('', $headBody);
        self::assertSame('no-store', strtolower($headHeaders['cache-control'] ?? ''));
        self::assertSame('nosniff', strtolower($headHeaders['x-content-type-options'] ?? ''));

        [$badQueryStatus] = $this->http('GET', '/api/v1/init-status?unexpected=1');
        self::assertSame(400, $badQueryStatus);
        [$wrongMethodStatus, , $wrongMethodHeaders] = $this->http('POST', '/api/v1/init-status', '{}');
        self::assertSame(405, $wrongMethodStatus);
        self::assertStringContainsString('GET', $wrongMethodHeaders['allow'] ?? '');

        [$fwdStatus] = $this->http('GET', '/api/v1/init-status', null, ['X-Forwarded-For: 203.0.113.9']);
        self::assertSame(403, $fwdStatus);
        [$fwdPostStatus] = $this->http(
            'POST',
            '/api/v1/tts/voice-types',
            json_encode(['voice_types' => ['a105_alpha']], JSON_THROW_ON_ERROR),
            ['Content-Type: application/json', 'X-Forwarded-For: 203.0.113.9']
        );
        self::assertSame(403, $fwdPostStatus);

        [$travStatus] = $this->http(
            'POST',
            '/api/v1/tts/voice-types',
            json_encode(['voice_types' => ['../escape']], JSON_THROW_ON_ERROR)
        );
        self::assertSame(400, $travStatus);

        $voiceDir = $this->engineVoiceDir();
        if (!is_dir($voiceDir)) {
            mkdir($voiceDir, 0775, true);
        }
        $alpha = $voiceDir . DIRECTORY_SEPARATOR . 'a105_test_voice_alpha.wav';
        $beta = $voiceDir . DIRECTORY_SEPARATOR . 'a105_test_voice_beta.wav';
        $this->writeMinimalWav($alpha);
        $this->createdVoiceFiles[] = $alpha;

        [$probeStatus, $probeBody, $probeHeaders] = $this->http(
            'POST',
            '/api/v1/tts/voice-types',
            json_encode([
                'voice_types' => ['A105_Test_Voice_Alpha', 'A105_Test_Voice_Beta'],
                'final' => false,
            ], JSON_THROW_ON_ERROR)
        );
        self::assertSame(200, $probeStatus, $probeBody);
        self::assertSame('no-store', strtolower($probeHeaders['cache-control'] ?? ''));
        self::assertSame('nosniff', strtolower($probeHeaders['x-content-type-options'] ?? ''));
        self::assertSame([
            'ok' => true,
            'missing' => ['a105_test_voice_beta'],
            'present' => 1,
            'total' => 2,
            'recorded' => false,
        ], json_decode($probeBody, true, 16, JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist($voiceDir . DIRECTORY_SEPARATOR . VoiceTypeManifest::FILE_NAME);

        $this->writeMinimalWav($beta);
        $this->createdVoiceFiles[] = $beta;
        $hash1 = $this->seedSyncedLocationsAndPlugins(['Fallout4.esm']);

        [$finalStatus, $finalBody] = $this->http(
            'POST',
            '/api/v1/tts/voice-types',
            json_encode([
                'voice_types' => ['a105_test_voice_alpha', 'a105_test_voice_beta'],
                'final' => true,
                'unavailable' => 0,
            ], JSON_THROW_ON_ERROR)
        );
        self::assertSame(200, $finalStatus, $finalBody);
        self::assertSame([
            'ok' => true,
            'missing' => [],
            'present' => 2,
            'total' => 2,
            'recorded' => true,
            'unavailable' => 0,
        ], json_decode($finalBody, true, 16, JSON_THROW_ON_ERROR));
        self::assertFileExists($voiceDir . DIRECTORY_SEPARATOR . VoiceTypeManifest::FILE_NAME);

        $stored = (new VoiceTypeManifest($voiceDir))->read();
        self::assertNotNull($stored);
        self::assertSame($hash1, $stored['load_order_hash']);

        [$doneStatus, $doneBody] = $this->http('GET', '/api/v1/init-status');
        self::assertSame(200, $doneStatus, $doneBody);
        $done = json_decode($doneBody, true, 16, JSON_THROW_ON_ERROR);
        self::assertFalse($done['needs_init']);
        self::assertSame(['needs_sync' => false, 'reason' => null], $done['locations']);
        self::assertSame([
            'supported' => false,
            'needs_sync' => false,
            'reason' => null,
            'curated_masters' => true,
        ], $done['factions']);
        self::assertSame([
            'needs_sync' => false,
            'reason' => null,
            'total' => 2,
            'missing' => 0,
            'unavailable' => 0,
        ], $done['voices']);
        self::assertArrayNotHasKey('map_tiles', $done);

        $this->replacePlugins(['Fallout4.esm', 'DLCRobot.esm']);
        [$driftStatus, $driftBody] = $this->http('GET', '/api/v1/init-status');
        self::assertSame(200, $driftStatus, $driftBody);
        $drift = json_decode($driftBody, true, 16, JSON_THROW_ON_ERROR);
        self::assertTrue($drift['needs_init']);
        self::assertSame(['needs_sync' => true, 'reason' => 'load_order_changed'], $drift['locations']);
        self::assertSame('load_order_changed', $drift['voices']['reason']);
        self::assertTrue($drift['voices']['needs_sync']);
    }

    /** @param list<string> $plugins */
    private function seedSyncedLocationsAndPlugins(array $plugins): string
    {
        $this->replacePlugins($plugins);
        $hash = LocationStore::fingerprint($plugins);
        $db = new sql();
        $db->execQuery(
            "INSERT INTO public.core_location (plugin, baseid, name, kind)
             VALUES ('fallout4.esm', 100, 'Sanctuary Hills', 'game')
             ON CONFLICT DO NOTHING"
        );
        $db->execQuery(
            "INSERT INTO public.core_location_catalog_state (id, export_id, load_order_fingerprint, game_locations, last_full_export_at)
             VALUES (1, 'a105-export-1', '" . $db->escape($hash) . "', 1, now())
             ON CONFLICT (id) DO UPDATE SET
               export_id = EXCLUDED.export_id,
               load_order_fingerprint = EXCLUDED.load_order_fingerprint,
               game_locations = EXCLUDED.game_locations,
               last_full_export_at = EXCLUDED.last_full_export_at"
        );
        $db->close();

        return $hash;
    }

    /** @param list<string> $plugins */
    private function replacePlugins(array $plugins): void
    {
        $db = new sql();
        $db->execQuery('DELETE FROM public.core_plugins');
        foreach ($plugins as $index => $plugin) {
            $prefix = sprintf('%02X', $index);
            $db->execQuery(
                "INSERT INTO public.core_plugins (plugin_name, is_light, compile_index, small_file_compile_index, partial_index, formid_prefix, updated_at)
                 VALUES ('" . $db->escape($plugin) . "', false, {$index}, 0, {$index}, '{$prefix}', CURRENT_TIMESTAMP)"
            );
        }
        $db->close();
    }

    private function engineVoiceDir(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'voices';
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth_vtm_' . bin2hex(random_bytes(6));
        mkdir($dir, 0775, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($path) && !is_link($path)) {
                    $this->removeDirectory($path);
                } else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    private function writeMinimalWav(string $path): void
    {
        $sampleData = pack('v', 1200);
        $dataSize = strlen($sampleData);
        $riffSize = 36 + $dataSize;
        $wav = 'RIFF'
            . pack('V', $riffSize)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            . 'data'
            . pack('V', $dataSize)
            . $sampleData;
        file_put_contents($path, $wav);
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

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function http(string $method, string $path, ?string $body = null, array $headers = ['Content-Type: application/json']): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $responseHeaders = [];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($line, 0, $colon)));
                    $responseHeaders[$name] = trim(substr($line, $colon + 1));
                }
                return strlen($line);
            },
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [$status, $raw, $responseHeaders];
    }
}

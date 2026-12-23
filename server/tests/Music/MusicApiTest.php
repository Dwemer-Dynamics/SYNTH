<?php

declare(strict_types=1);

namespace Synth\Tests\Music;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once __DIR__ . '/MusicProviderTest.php';

use DatabaseTestCase;
use Synth\Core\DbManager\Dao\MusicConnectorDao;
use Synth\Core\DbManager\Dao\SongDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Drivers\Tts\Drivers\AceStepMusicDriver;
use Synth\Managers\DialogueManager\SongLibrary;
use Synth\Managers\Music\SongRepertoire;

final class MusicApiTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';
    private string $cookieFile = '';
    private \sql $db;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new \sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::bootWith(EntityManagerFactory::forSharedSession($this->db));
        $this->cookieFile = sys_get_temp_dir() . '/synth-music-api-cookies-' . bin2hex(random_bytes(6));
    }

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        @unlink($this->cookieFile);
        Database::reset();
        $this->db->close();
        \Synth\Bootstrap::forget('db');
        parent::tearDown();
    }

    private function startLoopbackServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($socket, "Could not bind ephemeral port: {$errstr}");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->baseUrl = "http://127.0.0.1:{$port}";

        $serverRoot = dirname(__DIR__, 2);
        $env = synthTestDatabaseEnvironment([
            'SYNTH_DB_NAME' => self::$testDatabaseName,
        ]);
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $serverRoot, $serverRoot . '/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $serverRoot,
            $env
        );
        self::assertIsResource($this->server);
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            [$status] = $this->http('GET', '/api/v1/health/live');
            if ($status === 200) {
                return;
            }
            usleep(50000);
        }
        self::fail('Loopback PHP server did not become ready.');
    }

    /** @return array{0: int, 1: string, 2: string} [status, body, contentType] */
    private function http(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        return [$status, $raw, $contentType];
    }

    private function fetchDashboardCsrf(): string
    {
        [$status, $html] = $this->http('GET', '/ui/configuration?tab=npc', null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(200, $status);
        if (preg_match('/data-csrf="([a-f0-9]{64})"/i', $html, $m) === 1) {
            return $m[1];
        }
        self::fail('Could not extract CSRF token from dashboard HTML.');
    }

    public function testSongsApiListFilterAudioStreamFavouriteDeleteAndSecurityGuards(): void
    {
        $wav = MusicProviderTest::makeToneWav(4.0);
        $hash1 = hash('sha256', 'song-1');
        $hash2 = hash('sha256', 'song-2');
        $id1 = SongDao::shared()->save([
            'playthrough' => 'pt-songs-1',
            'npc' => 10,
            'performer' => 'Magnolia',
            'title' => 'Goodneighbor Nights',
            'lyrics' => "Line 1\nLine 2\nLine 3\nLine 4",
            'location' => 'The Third Rail',
            'provider' => 'suno',
            'model' => 'V6',
            'voice' => '',
            'hash' => $hash1,
            'repertoire' => hash('sha256', 'scope-1'),
            'gamets' => 100000,
        ], $wav, 4000);
        $id2 = SongDao::shared()->save([
            'playthrough' => 'pt-songs-2',
            'npc' => 11,
            'performer' => 'RedEye',
            'title' => 'Nuka-World Jam',
            'lyrics' => "Raider riff\nAcoustic hum\nDust on strings\nNuka rum",
            'location' => 'Nuka-Town USA',
            'provider' => 'ace',
            'model' => 'server-default',
            'voice' => '',
            'hash' => $hash2,
            'repertoire' => hash('sha256', 'scope-2'),
            'gamets' => null,
        ], $wav, 4000);

        $this->startLoopbackServer();

        // 1. GET list omits audio bytes and returns facets + human provider names + Fallout 4 game_date.
        [$status, $body] = $this->http('GET', '/api/v1/music/songs', null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(200, $status, $body);
        $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(2, $data['total']);
        self::assertSame(['Magnolia', 'RedEye'], $data['performers']);
        self::assertCount(2, $data['items']);
        self::assertArrayNotHasKey('audio', $data['items'][0]);
        self::assertSame('ACE-Step', $data['items'][0]['provider']);
        self::assertSame('ace', $data['items'][0]['driver']);
        self::assertNull($data['items'][0]['game_date']);
        self::assertSame('Suno', $data['items'][1]['provider']);
        self::assertIsString($data['items'][1]['game_date']);

        // 2. Search and performer filter.
        [$status, $body] = $this->http('GET', '/api/v1/music/songs?q=Goodneighbor&performer=Magnolia', null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(200, $status);
        $filtered = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(1, $filtered['total']);
        self::assertSame($id1, $filtered['items'][0]['id']);

        // 3. GET ?audio=<id> streams exact WAV bytes.
        [$status, $audioBody, $ctype] = $this->http('GET', "/api/v1/music/songs?audio={$id1}", null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(200, $status);
        self::assertStringContainsString('audio/wav', $ctype);
        self::assertSame($wav, $audioBody);

        [$status] = $this->http('GET', '/api/v1/music/songs?audio=999999', null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(404, $status);

        // 4. Security guards: cross-origin, missing X-Synth-Request, missing CSRF all return 403.
        $payload = json_encode(['id' => $id1, 'playthrough_id' => 'pt-songs-1', 'action' => 'favourite'], JSON_THROW_ON_ERROR);
        [$status] = $this->http('POST', '/api/v1/music/songs', $payload, ['Content-Type: application/json', 'Origin: http://evil.example', 'X-Synth-Request: music-songs']);
        self::assertSame(403, $status);
        [$status] = $this->http('POST', '/api/v1/music/songs', $payload, ['Content-Type: application/json', 'Sec-Fetch-Site: same-origin']);
        self::assertSame(403, $status);
        [$status] = $this->http('POST', '/api/v1/music/songs', $payload, ['Content-Type: application/json', 'Sec-Fetch-Site: same-origin', 'X-Synth-Request: music-songs']);
        self::assertSame(403, $status);

        // 5. Valid CSRF favourite -> unfavourite -> delete (with cache unlink).
        $csrf = $this->fetchDashboardCsrf();
        $headers = ['Content-Type: application/json', 'Sec-Fetch-Site: same-origin', 'X-Synth-Request: music-songs', "X-CSRF-Token: {$csrf}"];

        [$status, $body] = $this->http('POST', '/api/v1/music/songs', json_encode(['id' => $id1, 'playthrough_id' => 'pt-songs-1', 'action' => 'favourite'], JSON_THROW_ON_ERROR), $headers);
        self::assertSame(200, $status, $body);
        self::assertTrue(json_decode($body, true, 8, JSON_THROW_ON_ERROR)['changed']);

        [$status, $body] = $this->http('GET', '/api/v1/music/songs?favourites=1', null, ['Sec-Fetch-Site: same-origin']);
        self::assertSame(1, json_decode($body, true, 16, JSON_THROW_ON_ERROR)['total']);

        // Plant a playback cache file to confirm delete unlinks it, and clean up any directories we created.
        $soundcacheRoot = dirname(__DIR__, 2) . '/soundcache';
        $musicRoot = $soundcacheRoot . '/music';
        $cacheDir = $musicRoot . '/cache';
        $hadSoundcache = is_dir($soundcacheRoot);
        $hadMusicRoot = is_dir($musicRoot);
        $hadCacheDir = is_dir($cacheDir);
        if (!$hadCacheDir) {
            mkdir($cacheDir, 0700, true);
        }
        $cachedFile = $cacheDir . '/' . SongRepertoire::cacheFilename($hash2);
        try {
            file_put_contents($cachedFile, $wav);
            self::assertFileExists($cachedFile);

            [$status, $body] = $this->http('POST', '/api/v1/music/songs', json_encode(['id' => $id2, 'playthrough_id' => 'pt-songs-2', 'action' => 'delete'], JSON_THROW_ON_ERROR), $headers);
            self::assertSame(200, $status, $body);
            self::assertFileDoesNotExist($cachedFile, 'Deleting a song must unlink its cached playback WAV.');
        } finally {
            @unlink($cachedFile);
            if (!$hadCacheDir) {
                @rmdir($cacheDir);
            }
            if (!$hadMusicRoot) {
                @rmdir($musicRoot);
            }
            if (!$hadSoundcache) {
                @rmdir($soundcacheRoot);
            }
        }

        // Deleting again returns 404.
        [$status] = $this->http('POST', '/api/v1/music/songs', json_encode(['id' => $id2, 'playthrough_id' => 'pt-songs-2', 'action' => 'delete'], JSON_THROW_ON_ERROR), $headers);
        self::assertSame(404, $status);
    }

    public function testConnectorTestRouteGuardsValidationAndFailureEnvelope(): void
    {
        $this->startLoopbackServer();

        // GET is 405.
        [$status] = $this->http('GET', '/api/v1/music/connector-test');
        self::assertSame(405, $status);

        // Missing X-Synth-Request / cross-origin is 403.
        [$status] = $this->http('POST', '/api/v1/music/connector-test', '{"connector_id":1}', ['Content-Type: application/json', 'Origin: http://evil.example', 'X-Synth-Request: music-test']);
        self::assertSame(403, $status);

        $csrf = $this->fetchDashboardCsrf();
        $headers = ['Content-Type: application/json', 'Sec-Fetch-Site: same-origin', 'X-Synth-Request: music-test', "X-CSRF-Token: {$csrf}"];

        // Bad input -> 400.
        [$status] = $this->http('POST', '/api/v1/music/connector-test', '{"connector_id":0}', $headers);
        self::assertSame(400, $status);
        [$status] = $this->http('POST', '/api/v1/music/connector-test', '{"connector_id":1,"voice_id":"bad voice!"}', $headers);
        self::assertSame(400, $status);

        // Valid input for ElevenLabs preset with no key saved -> 422 clean JSON error (no network call, no secrets).
        $eleven = MusicConnectorDao::shared()->findByDriver('eleven');
        self::assertNotNull($eleven);
        [$status, $body] = $this->http('POST', '/api/v1/music/connector-test', json_encode(['connector_id' => $eleven->getId()], JSON_THROW_ON_ERROR), $headers);
        self::assertSame(422, $status, $body);
        $err = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Sample unavailable', (string) ($err['error'] ?? ''));
    }

    public function testCliPreviewAndExistingSongSubsystemCoexistence(): void
    {
        $serverRoot = dirname(__DIR__, 2);
        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => self::$testDatabaseName]);

        // CLI preview with invalid args exits 2 cleanly.
        $proc = proc_open([PHP_BINARY, $serverRoot . '/bin/music-preview.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $serverRoot, $env);
        self::assertIsResource($proc);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($proc));
        self::assertStringContainsString('--generate', $stderr);
        self::assertStringContainsString('--clone-authorised-wav', $stderr);

        // CLI preview with MUSIC_CONNECTOR_ID=0 exits 1 cleanly without live calls.
        $proc2 = proc_open([PHP_BINARY, $serverRoot . '/bin/music-preview.php', '--generate', 'Goodneighbor ballad'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2, $serverRoot, $env);
        self::assertIsResource($proc2);
        $stderr2 = (string) stream_get_contents($pipes2[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        self::assertSame(1, proc_close($proc2));
        self::assertStringContainsString('Preview unavailable', $stderr2);

        // Existing /song CLI & AceStepMusicDriver remain 100% intact.
        self::assertTrue(SongLibrary::requested(['payload' => ['text' => '/song list 1']]));
        self::assertFalse(SongLibrary::requested(['payload' => ['text' => 'Play a song for me']]));
        self::assertTrue(class_exists(AceStepMusicDriver::class));
    }
}

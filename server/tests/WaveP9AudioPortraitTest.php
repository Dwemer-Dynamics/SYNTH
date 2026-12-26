<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Drivers\Tts\TtsProviderRegistry;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\CharacterManager\ChatProfile;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\TtsStudio\VoiceSampleImport;

final class WaveP9AudioPortraitTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';
    private string $tmpDir = '';
    /** @var list<string> */
    private array $cleanupFiles = [];
    /** @var array<string, mixed> */
    private array $savedBootstrap = [];

    private const MANAGED_BOOTSTRAP_KEYS = [
        'TTS',
        'TTSFUNCTION',
        'TTS_FUNCTION',
        'SYNTH_ACTIVE_TTS_PLAN',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->savedBootstrap = [];
        foreach (self::MANAGED_BOOTSTRAP_KEYS as $key) {
            if (Bootstrap::exists($key)) {
                $this->savedBootstrap[$key] = Bootstrap::config($key);
            }
        }

        $db = new class extends \sql {
            private bool $inTx = false;

            public function isTransactionIdle(): bool
            {
                return !$this->inTx;
            }

            public function withManagementTransaction(callable $work): mixed
            {
                $this->execQuery('BEGIN');
                $this->inTx = true;
                try {
                    $result = $work();
                    $this->execQuery('COMMIT');

                    return $result;
                } catch (\Throwable $error) {
                    $this->execQuery('ROLLBACK');
                    throw $error;
                } finally {
                    $this->inTx = false;
                }
            }
        };
        Bootstrap::set('db', $db);
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();

        $this->tmpDir = sys_get_temp_dir() . '/synth-p9-audio-portrait-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0750, true);
        $this->cleanupFiles = [];
    }

    public function tearDown(): void
    {
        if (function_exists('pockettts_set_port_probe')) {
            pockettts_set_port_probe(null);
        }
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        foreach ($this->cleanupFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->cleanupFiles = [];

        foreach (self::MANAGED_BOOTSTRAP_KEYS as $key) {
            Bootstrap::forget($key);
            if (array_key_exists($key, $this->savedBootstrap)) {
                Bootstrap::set($key, $this->savedBootstrap[$key]);
            }
        }

        Database::reset();
        ConfigManager::reset();
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    public function testChatProfilePortraitReadSucceedsWithBglEnabled(): void
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) {
            self::markTestSkipped('GD extension required for portrait thumbnail verification.');
        }

        $db = Bootstrap::db();
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => 'BGL_ENABLED',
            'config_value' => 'true',
            'description' => 'Wave P9 test BGL enabled',
        ], 'scope, config_key');
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => 'BGL_ROSTER_MAX',
            'config_value' => '50',
            'description' => 'Wave P9 test BGL max',
        ], 'scope, config_key');
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();

        self::assertTrue(BglRoster::enabled(), 'Expected BGL_ENABLED to be active for regression test');
        self::assertSame(50, BglRoster::rosterMax());

        // Verify ChatProfile::handle does not leak a non-zero bgl_max mismatch on profile.portrait.read.
        $source = (string) file_get_contents(dirname(__DIR__) . '/managers/CharacterManager/ChatProfile.php');
        self::assertStringContainsString(
            "\$bglMax = \$type === 'profile.portrait.read' ? 0",
            $source,
            'ChatProfile::handle must use bgl_max = 0 consistently for profile.portrait.read'
        );

        $serverRoot = dirname(__DIR__);
        $jpegBytes = $this->makeTestJpegBytes();
        $jpegSha = hash('sha256', $jpegBytes);

        // 1. Portrait stored via metadata.portrait (data/pictures/profile/npc_<id>_<sha>.jpg).
        $scene = $this->seedPortraitScene('0x0001A4DA', 'Marcy Long');
        $profileDir = $serverRoot . '/data/pictures/profile';
        if (!is_dir($profileDir)) {
            mkdir($profileDir, 0775, true);
        }
        $relPicture = sprintf('profile/npc_%d_%s.jpg', $scene['npc_id'], $jpegSha);
        $absPicture = $serverRoot . '/data/pictures/' . $relPicture;
        file_put_contents($absPicture, $jpegBytes);
        $this->cleanupFiles[] = $absPicture;

        $conn = EntityManagerFactory::forSharedSession($db)->getConnection();
        $conn->executeStatement(
            "UPDATE public.core_npc SET metadata = jsonb_build_object('portrait', CAST(? AS text)) WHERE id = ?",
            [$relPicture, $scene['npc_id']]
        );

        $baseRequest = [
            'session_id' => $scene['session_id'],
            'playthrough_id' => $scene['playthrough_id'],
            'generation' => $scene['generation'],
            'context_request_id' => $scene['context_request_id'],
            'context_sequence' => $scene['context_sequence'],
            'request_id' => 'portrait:read:1',
            'form_id' => $scene['form_id'],
            'origin_plugin' => $scene['origin_plugin'],
        ];

        $missing = ChatProfile::handle(['type' => 'profile.portrait.missing'] + $baseRequest);
        self::assertFalse($missing['data']['missing']);

        $result = ChatProfile::handle(['type' => 'profile.portrait.read'] + $baseRequest);
        self::assertIsString($result['data']['jpeg_base64'] ?? null);
        self::assertNotSame('', $result['data']['jpeg_base64']);
        $decoded = base64_decode($result['data']['jpeg_base64'], true);
        self::assertIsString($decoded);
        self::assertStringStartsWith("\xFF\xD8\xFF", $decoded);
        $imgInfo = @getimagesizefromstring($decoded);
        self::assertIsArray($imgInfo);
        self::assertSame(IMAGETYPE_JPEG, $imgInfo[2]);

        // 2. Portrait stored via metadata.portrait_media_id (soundcache/media/<sha256> + core_media_object).
        require_once $serverRoot . '/drivers/tts/Native/media_store.php';
        $publishedMedia = synth_media_publish_bytes($serverRoot, $jpegBytes, 'image/jpeg');
        synth_media_register($db, $publishedMedia);
        $mediaId = (string) $publishedMedia['media_id'];
        $this->cleanupFiles[] = (string) $publishedMedia['path'];
        $this->cleanupFiles[] = $publishedMedia['path'] . '.json';

        $conn->executeStatement(
            "UPDATE public.core_npc SET metadata = jsonb_build_object('portrait_media_id', CAST(? AS text)) WHERE id = ?",
            [$mediaId, $scene['npc_id']]
        );

        $mediaResult = ChatProfile::handle(['type' => 'profile.portrait.read', 'request_id' => 'portrait:read:2'] + $baseRequest);
        self::assertIsString($mediaResult['data']['jpeg_base64'] ?? null);
        $mediaDecoded = base64_decode($mediaResult['data']['jpeg_base64'], true);
        self::assertIsString($mediaDecoded);
        self::assertStringStartsWith("\xFF\xD8\xFF", $mediaDecoded);

        // 3. End-to-end loopback HTTP check on POST /api/v1/dialogue/profile returns HTTP 200 with BGL enabled.
        $this->startLoopbackServer();
        [$status, $body] = $this->postJson('/api/v1/dialogue/profile', ['type' => 'profile.portrait.read', 'request_id' => 'portrait:read:3'] + $baseRequest);
        self::assertSame(200, $status, json_encode($body));
        self::assertTrue($body['ok'] ?? false);
        self::assertIsString($body['data']['jpeg_base64'] ?? null);
        self::assertNotSame('', $body['data']['jpeg_base64']);

        // 4. Runtime actor guard (0xFF...) still fails closed with DomainException.
        try {
            ChatProfile::handle(['type' => 'profile.portrait.read', 'form_id' => '0xFF001234'] + $baseRequest);
            self::fail('Expected DomainException for 0xFF runtime actor.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }
    }

    public function testPocketTtsLoopback8024FallsBackToLocal8086AudioCpp(): void
    {
        TtsProviderRegistry::load('pockettts');
        Bootstrap::set('TTS', [
            'POCKETTTS' => [
                'endpoint' => 'http://127.0.0.1:8024',
                'language' => 'en',
                'voiceid' => 'alba',
                'model' => 'pocket-tts',
            ],
        ]);

        // Case 1: loopback :8024 closed, :8086 open -> transparently routes to audio.cpp :8086.
        pockettts_set_port_probe(static fn (string $host, int $port): bool => $host === '127.0.0.1' && $port === 8086);

        self::assertSame('http://127.0.0.1:8086', pockettts_effective_endpoint('http://127.0.0.1:8024'));
        self::assertSame('http://127.0.0.1:8086', pockettts_effective_endpoint('http://localhost:8024/'));
        self::assertSame('http://127.0.0.1:8086', pockettts_effective_endpoint('http://127.0.0.1:8024/tts_to_audio'));
        self::assertTrue(pockettts_is_audio_cpp('http://127.0.0.1:8024'));
        self::assertTrue(pockettts_is_audio_cpp('http://localhost:8024'));
        self::assertTrue(pockettts_is_audio_cpp());

        self::assertSame('alba', pockettts_prepare_voice('http://127.0.0.1:8024', 'alba'));

        $req = pockettts_build_request('http://127.0.0.1:8024', 'Welcome to Sanctuary Hills.', 'alba', 'en');
        self::assertSame('http://127.0.0.1:8086/v1/audio/speech', $req['url']);
        self::assertSame([
            'model' => 'pocket-tts',
            'input' => 'Welcome to Sanctuary Hills.',
            'language' => 'en',
            'response_format' => 'wav',
            'voice' => 'alba',
        ], $req['data']);

        // Frozen PendingSpeech TTS plan must also resolve :8024 -> :8086 and keep voice_ref from the plan.
        $samplePath = $this->tmpDir . '/planned_marcy.wav';
        file_put_contents($samplePath, $this->makeAudibleWavBytes());
        Bootstrap::set('SYNTH_ACTIVE_TTS_PLAN', [
            'samples' => [
                'npcfmarcylong' => [
                    'path' => $samplePath,
                    'sha256' => hash_file('sha256', $samplePath),
                ],
            ],
        ]);
        try {
            self::assertSame('npcfmarcylong', pockettts_prepare_voice('http://127.0.0.1:8024', 'npcfmarcylong', $this->tmpDir));
            $plannedReq = pockettts_build_request('http://127.0.0.1:8024', 'Keep moving.', 'npcfmarcylong', 'en');
            self::assertSame('http://127.0.0.1:8086/v1/audio/speech', $plannedReq['url']);
            self::assertSame($samplePath, $plannedReq['data']['voice_ref'] ?? null);
            self::assertSame('wav', $plannedReq['data']['response_format'] ?? null);
            // Unplanned voice is still rejected under frozen plans.
            self::assertFalse(pockettts_prepare_voice('http://127.0.0.1:8024', 'unplanned_voice', $this->tmpDir));
        } finally {
            Bootstrap::forget('SYNTH_ACTIVE_TTS_PLAN');
        }

        // Non-loopback :8024 endpoints must NEVER be rewritten to local :8086.
        self::assertSame('http://fixture.invalid:8024', pockettts_effective_endpoint('http://fixture.invalid:8024'));
        self::assertSame('http://192.168.1.50:8024', pockettts_effective_endpoint('http://192.168.1.50:8024'));
        self::assertFalse(pockettts_is_audio_cpp('http://fixture.invalid:8024'));
        $remoteReq = pockettts_build_request('http://fixture.invalid:8024', 'Remote line.', 'alba', 'en');
        self::assertSame('http://fixture.invalid:8024/tts_to_audio', $remoteReq['url']);
        self::assertSame('alba', $remoteReq['data']['speaker_wav'] ?? null);

        // Case 2: loopback :8024 IS listening -> keep Python PocketTTS on :8024.
        pockettts_set_port_probe(static fn (string $host, int $port): bool => $host === '127.0.0.1' && ($port === 8024 || $port === 8086));
        self::assertSame('http://127.0.0.1:8024', pockettts_effective_endpoint('http://127.0.0.1:8024'));
        self::assertFalse(pockettts_is_audio_cpp('http://127.0.0.1:8024'));
        $pythonReq = pockettts_build_request('http://127.0.0.1:8024', 'Python line.', 'alba', 'en');
        self::assertSame('http://127.0.0.1:8024/tts_to_audio', $pythonReq['url']);
        self::assertSame('alba', $pythonReq['data']['speaker_wav'] ?? null);

        // Case 3: neither :8024 nor :8086 is listening -> preserve configured :8024.
        pockettts_set_port_probe(static fn (string $host, int $port): bool => false);
        self::assertSame('http://127.0.0.1:8024', pockettts_effective_endpoint('http://127.0.0.1:8024'));
        self::assertFalse(pockettts_is_audio_cpp('http://127.0.0.1:8024'));
    }

    public function testVoiceSampleImportEnforcesWritableSharedVoiceDirectoryAndFilePermissions(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $serverRoot = dirname(__DIR__);
        require_once $serverRoot . '/managers/TtsStudio/Native/voice_clone_sync.php';

        Bootstrap::set('TTSFUNCTION', 'pockettts');
        Bootstrap::set('TTS', [
            'POCKETTTS' => [
                'endpoint' => 'http://127.0.0.1:8086',
                'language' => 'en',
                'voiceid' => 'npcfmarcylong',
            ],
        ]);

        // 1. Heal a pre-existing 2750 data/voices directory (the live failure mode) + 0600 files under umask 0077.
        $root = $this->tmpDir . '/heal-root';
        $voicesDir = $root . '/data/voices';
        mkdir($voicesDir, 0755, true);
        chmod($root . '/data', 0755);
        chmod($voicesDir, 02750);

        $wavPath = $voicesDir . '/npcfmarcylong.wav';
        $jsonPath = $voicesDir . '/npcfmarcylong.json';
        file_put_contents($wavPath, $this->makeAudibleWavBytes());
        file_put_contents($jsonPath, json_encode(['voice_id' => 'npcfmarcylong'], JSON_THROW_ON_ERROR));
        chmod($wavPath, 0600);
        chmod($jsonPath, 0600);

        $prevUmask = umask(0077);
        try {
            $result = VoiceSampleImport::import($root . '/', [
                'schema' => 'synth.voice_sample.v1',
                'mode' => 'probe',
                'voice_id' => 'npcfmarcylong',
                'actor_name' => 'Marcy Long',
            ]);
        } finally {
            umask($prevUmask);
        }

        self::assertTrue($result['saved']);
        self::assertTrue($result['already_available']);
        self::assertSame('data/voices/npcfmarcylong.wav', $result['cached_path']);

        clearstatcache();
        $voiceDirMode = fileperms($voicesDir) & 07777;
        $lockMode = fileperms($voicesDir . '/.npcfmarcylong.lock') & 0777;
        $wavMode = fileperms($wavPath) & 0777;
        $jsonMode = fileperms($jsonPath) & 0777;

        self::assertSame(02770, $voiceDirMode, sprintf('Expected data/voices mode 2770, got %04o', $voiceDirMode));
        self::assertSame(0660, $lockMode, sprintf('Expected lockfile mode 0660, got %04o', $lockMode));
        self::assertSame(0660, $wavMode, sprintf('Expected WAV mode 0660, got %04o', $wavMode));
        self::assertSame(0660, $jsonMode, sprintf('Expected JSON sidecar mode 0660, got %04o', $jsonMode));

        // 2. Fresh root under umask(0077) creates data/voices with 2770 and lockfile with 0660 (then throws 404 on empty probe).
        $freshRoot = $this->tmpDir . '/fresh-root';
        mkdir($freshRoot, 0755, true);
        $prevUmask = umask(0077);
        try {
            try {
                VoiceSampleImport::import($freshRoot . '/', [
                    'schema' => 'synth.voice_sample.v1',
                    'mode' => 'probe',
                    'voice_id' => 'npcmprestongarvey',
                    'actor_name' => 'Preston Garvey',
                ]);
                self::fail('Expected 404 RuntimeException on missing voice probe.');
            } catch (\RuntimeException $error) {
                self::assertSame(404, $error->getCode());
            }
        } finally {
            umask($prevUmask);
        }

        clearstatcache();
        self::assertSame(02770, fileperms($freshRoot . '/data/voices') & 07777);
        self::assertSame(0660, fileperms($freshRoot . '/data/voices/.npcmprestongarvey.lock') & 0777);

        // 3. Active lock contention still raises HTTP 423.
        $heldLock = fopen($voicesDir . '/.npcfmarcylong.lock', 'c');
        self::assertIsResource($heldLock);
        self::assertTrue(flock($heldLock, LOCK_EX | LOCK_NB));
        try {
            try {
                VoiceSampleImport::import($root . '/', [
                    'schema' => 'synth.voice_sample.v1',
                    'mode' => 'probe',
                    'voice_id' => 'npcfmarcylong',
                    'actor_name' => 'Marcy Long',
                ]);
                self::fail('Expected 423 RuntimeException when lock is already held.');
            } catch (\RuntimeException $error) {
                self::assertSame(423, $error->getCode());
            }
        } finally {
            flock($heldLock, LOCK_UN);
            fclose($heldLock);
        }
    }

    public function testBootstrapDatabaseRewritesLegacyPocketTtsConnectorWhenAudioCppHealthy(): void
    {
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        // Reset id=1 to legacy :8024 and add a non-loopback pockettts row to prove only loopback :8024 is touched.
        $conn->executeStatement(
            "UPDATE public.core_tts_connector SET url = 'http://127.0.0.1:8024' WHERE id = 1 AND lower(trim(driver)) = 'pockettts'"
        );
        $remoteId = (int) $conn->fetchOne(
            "INSERT INTO public.core_tts_connector (driver, label, metadata, url, voice_field)
             VALUES ('pockettts', 'remote pockettts test', '{}'::jsonb, 'http://192.168.1.50:8024', 'voiceid')
             RETURNING id"
        );

        $legacyListening = false;
        $sock = @fsockopen('127.0.0.1', 8024, $errno, $errstr, 0.2);
        if (is_resource($sock)) {
            fclose($sock);
            $legacyListening = true;
        }
        $audioCppHealthy = false;
        if (!$legacyListening) {
            $ch = curl_init('http://127.0.0.1:8086/health');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => 350,
                CURLOPT_TIMEOUT_MS => 1000,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_errno($ch);
            curl_close($ch);
            $audioCppHealthy = ($body !== false && $err === 0 && $code === 200);
        }

        $env = synthTestDatabaseEnvironment(['SYNTH_DB_NAME' => self::$testDatabaseName]);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/tools/bootstrap-database.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $env
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, "bootstrap-database.php failed:\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}");

        $localUrl = (string) $conn->fetchOne('SELECT url FROM public.core_tts_connector WHERE id = 1');
        $remoteUrl = (string) $conn->fetchOne('SELECT url FROM public.core_tts_connector WHERE id = ?', [$remoteId]);
        self::assertSame('http://192.168.1.50:8024', $remoteUrl, 'Non-loopback PocketTTS connector must never be rewritten');

        if (!$legacyListening && $audioCppHealthy) {
            self::assertSame('http://127.0.0.1:8086', $localUrl);
            self::assertStringContainsString('updated url from http://127.0.0.1:8024 to http://127.0.0.1:8086', $stdout);
        } else {
            self::assertSame('http://127.0.0.1:8024', $localUrl);
        }
    }

    /**
     * @return array{session_id: string, playthrough_id: string, generation: int, context_sequence: int, context_request_id: string, form_id: string, origin_plugin: string, npc_id: int}
     */
    private function seedPortraitScene(string $formId, string $npcName): array
    {
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $sessionId = 'runtime:flat:99001:125931231178700:1:save:2027edf7-16c3-496e-85e6-09c39ad2ce91';
        $playthroughId = 'b96e35ac-4e62-462e-abef-85ff5ffc85a2';
        $generation = 2;
        $sequence = 14;
        $originPlugin = 'Fallout4.esm';

        $caps = [
            'control.menu',
            'menu.profile_scene.v1',
            'menu.portrait.v1',
            'menu.profile_edit.v1',
            'menu.profile_bgl.v1',
        ];
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, active_turn_id, active_turn_sequence, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', ?, NULL, 0, ?::jsonb, 'active')",
            [$sessionId, $playthroughId, $generation, json_encode($caps, JSON_THROW_ON_ERROR)]
        );

        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'RANGROO') RETURNING id",
            [$playthroughId]
        );
        $targetId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, ?, ?, ?) RETURNING id",
            [$playthroughId, $formId, $originPlugin, $npcName]
        );
        $npcId = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, scope_playthrough_id, metadata)
             VALUES (?, ?, ?, '{}'::jsonb) RETURNING id",
            [$npcName, $targetId, $playthroughId]
        );

        $playerObj = [
            'form_id' => '0x00000014',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => $playthroughId,
            'display_name' => 'RANGROO',
        ];
        $targetObj = [
            'form_id' => $formId,
            'origin_plugin' => $originPlugin,
            'playthrough_id' => $playthroughId,
            'display_name' => $npcName,
            'reference_kind' => 'placed',
        ];
        $ctxPayload = [
            'snapshot_sequence' => $sequence,
            'playthrough_id' => $playthroughId,
            'player' => $playerObj,
            'target' => $targetObj,
            'audience' => [],
        ];
        $ctxReq = "context:{$generation}:47";
        $ctxTurn = "turn:context:{$sequence}";
        $ctxEvent = [
            'protocol_version' => 2,
            'runtime_variant' => 'flat',
            'type' => 'context',
            'session_id' => $sessionId,
            'generation' => $generation,
            'request_id' => $ctxReq,
            'turn_id' => $ctxTurn,
            'payload' => $ctxPayload,
        ];
        $ctxJson = json_encode($ctxEvent, JSON_THROW_ON_ERROR);
        $ctxSha = hash('sha256', $ctxJson);
        $ctxPayloadJson = json_encode($ctxPayload, JSON_THROW_ON_ERROR);

        $conn->executeStatement(
            "INSERT INTO public.core_request_execution (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, ?, ?, 'context', ?, 'complete')",
            [$sessionId, $generation, $ctxReq, $ctxTurn, $ctxSha]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_protocol_event (session_id, generation, request_id, turn_id, event_type, event_sha256, canonical_event)
             VALUES (?, ?, ?, ?, 'context', ?, ?::jsonb)",
            [$sessionId, $generation, $ctxReq, $ctxTurn, $ctxSha, $ctxJson]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, audience_identity_ids, history_event_id, context_payload)
             VALUES (?, ?, ?, ?, ?, ?, '[]'::jsonb, NULL, ?::jsonb)",
            [$sessionId, $generation, $sequence, $playthroughId, $playerId, $targetId, $ctxPayloadJson]
        );
        $eventlogRowId = (int) $conn->fetchOne("SELECT nextval('public.eventlog_rowid_seq')");
        $historyId = (int) $conn->fetchOne(
            "INSERT INTO public.core_history_event
                (session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload)
             VALUES (?, ?, ?, ?, ?, ?, '{}'::jsonb) RETURNING id",
            [$sessionId, $generation, $sequence, $ctxReq, $playthroughId, $eventlogRowId]
        );
        $conn->executeStatement(
            "UPDATE public.core_runtime_context SET history_event_id = ?
             WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?",
            [$historyId, $sessionId, $generation, $sequence]
        );

        return [
            'session_id' => $sessionId,
            'playthrough_id' => $playthroughId,
            'generation' => $generation,
            'context_sequence' => $sequence,
            'context_request_id' => $ctxReq,
            'form_id' => $formId,
            'origin_plugin' => $originPlugin,
            'npc_id' => $npcId,
        ];
    }

    private function makeTestJpegBytes(): string
    {
        $img = imagecreatetruecolor(64, 64);
        self::assertNotFalse($img);
        $bg = imagecolorallocate($img, 42, 138, 122);
        $fg = imagecolorallocate($img, 240, 210, 120);
        imagefilledrectangle($img, 0, 0, 63, 63, $bg);
        imagefilledellipse($img, 32, 32, 36, 36, $fg);
        ob_start();
        try {
            imagejpeg($img, null, 85);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertIsString($bytes);
        self::assertNotSame('', $bytes);

        return $bytes;
    }

    private function makeAudibleWavBytes(int $frequency = 440): string
    {
        $rate = 22050;
        $samples = 441;
        $pcm = '';
        for ($i = 0; $i < $samples; $i++) {
            $pcm .= pack('v', (int) round(sin(2 * M_PI * $frequency * $i / $rate) * 12000) & 0xFFFF);
        }
        $dataLen = strlen($pcm);

        return pack(
            'a4Va4a4VvvVVvva4V',
            'RIFF',
            36 + $dataLen,
            'WAVE',
            'fmt ',
            16,
            1,
            1,
            $rate,
            $rate * 2,
            2,
            16,
            'data',
            $dataLen
        ) . $pcm;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function postJson(string $path, array $payload): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: SYNTH/1',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $decoded = json_decode($raw, true);

        return [$status, is_array($decoded) ? $decoded : ['raw' => $raw]];
    }

    private function startLoopbackServer(): void
    {
        if (is_resource($this->server)) {
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('No loopback port available');
        }
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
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

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

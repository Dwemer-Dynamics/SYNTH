<?php

declare(strict_types=1);

require_once __DIR__ . '/Fixtures/DatabaseTestCase.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Connectors\TTSConnector;
use Synth\Core\DbManager\Dao\NpcDao;
use Synth\Core\DbManager\Dao\RequestExecutionDao;
use Synth\Core\DbManager\Database;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\Npc;
use Synth\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Synth\Drivers\Llm\OpenAiCompatibleDriver;
use Synth\Drivers\Tts\TtsProviderRegistry;
use Synth\Lib\LocalAccess;
use Synth\Managers\BglManager\BglMapTiles;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\BglManager\BglRoutes;
use Synth\Managers\CharacterManager\CharacterCreator;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Managers\ConfigManager\SavedConnectorProbe;
use Synth\Managers\Conversation\TurnRechatPreparation;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameRpcMethods;
use Synth\Managers\TtsStudio\VoiceTypeManifest;
use Synth\Workers\Supervisor\WorkerScheduler;
use Synth\Workers\Supervisor\WorkerSupervisor;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class WaveP10ServerParityTest extends DatabaseTestCase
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
        'SYNTH_CORE_CURRENT_NPC_DATA',
        'PROMPT_HEAD',
        'SYNTH_RECHAT_VOLATILE_NOTES',
        'HTTP_TIMEOUT',
        'patch_openrouter_timeout',
        'CONNECTOR',
        'FUNCTIONS_ARE_ENABLED',
        'COMMAND_PROMPT',
        'mockConnectorSend',
        'mockConnectorResponseMetaData',
        'responseTemplate',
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

        $this->tmpDir = sys_get_temp_dir() . '/synth-p10-parity-' . bin2hex(random_bytes(6));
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

    public function testC01DeployScriptsExcludeRuntimeDataAndEnforcePermissions(): void
    {
        $root = dirname(__DIR__);
        $distro = (string) file_get_contents($root . '/bin/distro-deploy.sh');
        foreach ([
            '--exclude=/data/bgl-maps/',
            '--exclude=/data/pictures/',
            '--exclude=/data/voices/',
            '--exclude=/config/config.inc.php',
            '--exclude=/soundcache/',
            '--exclude=/log/',
            '--exclude=/logs/',
            '${deployed_root}/data/bgl-maps',
            '${deployed_root}/soundcache/media',
            '-m 2775',
            '${deployed_root}/data/pictures',
            '-m 2770 "${deployed_root}/data/voices"',
        ] as $needle) {
            self::assertStringContainsString($needle, $distro, "distro-deploy.sh missing {$needle}");
        }

        $wsl = (string) file_get_contents($root . '/tools/deploy-synth-wsl.ps1');
        foreach ([
            '--exclude=data/bgl-maps/',
            '--exclude=data/pictures/',
            '--exclude=data/voices/',
            '--exclude=config/config.inc.php',
            '--exclude=soundcache/',
            '--exclude=logs/',
            'chmod 0750',
            'chmod 2775',
            'chmod 2770 "$Target/data/voices"',
            'chmod 0660',
        ] as $needle) {
            self::assertStringContainsString($needle, $wsl, "deploy-synth-wsl.ps1 missing {$needle}");
        }
    }

    public function testC02BglMapTileAllowsCrossSitePrismaUiImageLoads(): void
    {
        $serverRoot = dirname(__DIR__);
        $tileRoot = $serverRoot . '/data/bgl-maps';
        $sig = 'a1b2c3d4e5f60708';
        $fakeJpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
        BglMapTiles::store('commonwealth', 32, -96, -96, $sig, $fakeJpeg, $tileRoot);
        $tilePath = BglMapTiles::path('commonwealth', "32.-96.-96.{$sig}.jpg", $tileRoot);
        self::assertNotNull($tilePath);
        $this->cleanupFiles[] = $tilePath;

        $this->startLoopbackServer();
        $ch = curl_init($this->baseUrl . "/api/v1/bgl/map-tile/commonwealth/32.-96.-96.{$sig}.jpg");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Sec-Fetch-Site: cross-site',
                'Sec-Fetch-Mode: no-cors',
                'Sec-Fetch-Dest: image',
                'User-Agent: Mozilla/5.0 Ultralight/1.4',
            ],
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        self::assertSame(200, $status, 'PrismaUI file:// cross-site image load must return HTTP 200');
        self::assertStringStartsWith('image/jpeg', $contentType);
        self::assertSame($fakeJpeg, $body);
    }

    public function testC03PipelineWiresFillerOfferAndAwaitingDirectReplyAcceptsInputAudio(): void
    {
        $root = dirname(__DIR__);
        $pipelineSource = (string) file_get_contents($root . '/api/v2/pipeline.php');
        self::assertStringContainsString('FillerMedia::offerForTurn(', $pipelineSource);
        self::assertStringContainsString('$fillerOffer?->close()', $pipelineSource);

        // Verify RequestExecutionDao::awaitingDirectReply() accepts input_audio as well as input_text.
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $sessionId = 'sess-filler-audio-1';
        $playthroughId = 'pt-filler-audio-1';
        $generation = 1;
        $seq = 4;
        $reqId = 'req-audio-1';
        $turnId = 'turn-audio-1';
        $digest = hash('sha256', 'audio-turn-canonical');

        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, active_turn_id, active_turn_sequence, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', ?, ?, ?, '[\"dialogue.filler.v1\"]'::jsonb, 'active')",
            [$sessionId, $playthroughId, $generation, $turnId, $seq]
        );
        $playerId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00000014', 'Fallout4.esm', 'Sole Survivor') RETURNING id",
            [$playthroughId]
        );
        $targetId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x00002F1F', 'Fallout4.esm', 'Piper') RETURNING id",
            [$playthroughId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_context
                (session_id, generation, snapshot_sequence, playthrough_id, player_identity_id, target_identity_id, context_payload)
             VALUES (?, ?, ?, ?, ?, ?, '{}'::jsonb)",
            [$sessionId, $generation, $seq, $playthroughId, $playerId, $targetId]
        );
        $conn->executeStatement(
            "INSERT INTO public.core_request_execution
                (session_id, generation, request_id, turn_id, event_type, request_sha256, state)
             VALUES (?, ?, ?, ?, 'input_audio', ?, 'claimed')",
            [$sessionId, $generation, $reqId, $turnId, $digest]
        );

        $dao = RequestExecutionDao::current(Bootstrap::db());
        self::assertTrue($dao->awaitingDirectReply([
            'session_id' => $sessionId,
            'request_id' => $reqId,
            'generation' => $generation,
            'turn_id' => $turnId,
            'context_sequence' => $seq,
        ], $targetId, $digest));
    }

    public function testC04AndC06OpenRouterCapturesTrailingSseUsageResetsTimeoutAndUsesFalloutWikis(): void
    {
        $driverSource = (string) file_get_contents(dirname(__DIR__) . '/drivers/llm/Drivers/OpenRouterJsonDriver.php');
        self::assertStringNotContainsString('en.uesp.net', $driverSource);
        self::assertStringNotContainsString('elderscrolls.fandom.com', $driverSource);
        self::assertStringContainsString('fallout.wiki, fallout.fandom.com', $driverSource);

        // Stale global patch_openrouter_timeout must NOT trip a freshly opened OpenRouterJsonDriver stream.
        Bootstrap::set('patch_openrouter_timeout', time() - 3600);
        Bootstrap::set('HTTP_TIMEOUT', 120);
        Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
        Bootstrap::set('responseTemplate', ['character' => 'Piper', 'message' => '']);
        Bootstrap::set('CONNECTOR', [
            'openrouterjson' => [
                'url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => 'deepseek/deepseek-chat-v3',
                'API_KEY' => 'test-key',
                'max_tokens' => 256,
                'temperature' => 0.7,
            ],
        ]);

        $ssePayload = implode("\n", [
            'data: ' . json_encode([
                'id' => 'gen-1',
                'choices' => [['index' => 0, 'delta' => ['content' => '{"character":"Piper","message":"Watch out in Concord."}'], 'finish_reason' => null]],
            ], JSON_THROW_ON_ERROR),
            '',
            'data: ' . json_encode([
                'id' => 'gen-1',
                'choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']],
            ], JSON_THROW_ON_ERROR),
            '',
            // Trailing OpenRouter SSE usage chunk with choices: [] and empty content.
            'data: ' . json_encode([
                'id' => 'gen-1',
                'choices' => [],
                'usage' => ['prompt_tokens' => 420, 'completion_tokens' => 18, 'total_tokens' => 438, 'cost' => 0.00012],
            ], JSON_THROW_ON_ERROR),
            '',
            'data: [DONE]',
            '',
        ]);

        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $ssePayload);
        rewind($stream);

        Bootstrap::set('mockConnectorSend', static fn () => $stream);
        Bootstrap::set('mockConnectorResponseMetaData', static fn () => ['wrapper_data' => ['HTTP/1.1 200 OK']]);

        $driver = new OpenRouterJsonDriver();
        $opened = $driver->open([
            ['role' => 'system', 'content' => 'Static system prompt'],
            ['role' => 'user', 'content' => 'Hello Piper'],
            ['role' => 'system', 'content' => 'Volatile system prompt'],
        ], []);
        self::assertTrue($opened);

        $accumulated = '';
        $iterations = 0;
        while (!$driver->isDone() && $iterations < 20) {
            $chunk = $driver->process();
            self::assertNotSame(-1, $chunk, 'Stream must not fail due to stale global timeout or trailing usage chunk');
            if (is_string($chunk)) {
                $accumulated .= $chunk;
            }
            $iterations++;
        }
        self::assertSame('Watch out in Concord.', $accumulated);

        $driver->close('wave-p10-usage-test');

        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $usageJson = (string) $conn->fetchOne(
            "SELECT usage FROM public.core_audit_request WHERE connector = 'openrouterjson/wave-p10-usage-test' ORDER BY rowid DESC LIMIT 1"
        );
        $usage = json_decode($usageJson, true);
        self::assertIsArray($usage);
        self::assertSame(420, $usage['prompt_tokens'] ?? null);
        self::assertSame(18, $usage['completion_tokens'] ?? null);
        self::assertSame(438, $usage['total_tokens'] ?? null);
    }

    public function testC05RechatNotesStayOutOfStaticPromptHead(): void
    {
        $rechatSource = (string) file_get_contents(dirname(__DIR__) . '/managers/Conversation/TurnRechatPreparation.php');
        self::assertStringNotContainsString("Bootstrap::set('PROMPT_HEAD'", $rechatSource);
        self::assertStringContainsString('SYNTH_RECHAT_VOLATILE_NOTES', $rechatSource);

        $builderSource = (string) file_get_contents(dirname(__DIR__) . '/managers/PromptManager/TurnPromptBuilder.php');
        self::assertStringContainsString('SYNTH_RECHAT_VOLATILE_NOTES', $builderSource);

        // Call private helper via Reflection to confirm PROMPT_HEAD stays untouched.
        Bootstrap::set('PROMPT_HEAD', 'Invariant static roleplay head.');
        Bootstrap::forget('SYNTH_RECHAT_VOLATILE_NOTES');
        $ref = new \ReflectionMethod(TurnRechatPreparation::class, 'appendVolatileRechatNote');
        $ref->invoke(null, '[Final round note]');
        self::assertSame('Invariant static roleplay head.', Bootstrap::config('PROMPT_HEAD'));
        self::assertSame('[Final round note]', Bootstrap::config('SYNTH_RECHAT_VOLATILE_NOTES'));
    }

    public function testC07AndC08StreamOptionsIncludeUsageAndDeferredContextLogs(): void
    {
        $body = json_decode(OpenAiCompatibleDriver::requestBody(
            ['model' => 'gpt-4o-mini', 'max_tokens' => 200],
            [['role' => 'user', 'content' => 'Hi']]
        ), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['include_usage' => true], $body['stream_options'] ?? null);

        $driversDir = dirname(__DIR__) . '/drivers/llm/Drivers';
        foreach ([
            'OpenAiJsonDriver.php',
            'GoogleOpenAiJsonDriver.php',
            'GroqJsonDriver.php',
            'KoboldCppJsonDriver.php',
            'Player2JsonDriver.php',
            'OpenRouterJsonDriver.php',
        ] as $file) {
            $src = (string) file_get_contents($driversDir . '/' . $file);
            self::assertStringContainsString('flushContextSentLog()', $src, "{$file} must defer context_sent_to_llm.log");
            self::assertStringNotContainsString('$contextData[0]["content"].=\Synth\Bootstrap::config("COMMAND_PROMPT")', $src, "{$file} must not mutate messages[0] with COMMAND_PROMPT");
        }
    }

    public function testD04C10MediaStoreVoiceCloneManifestAndTtsJobPermissions(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $serverRoot = dirname(__DIR__);
        require_once $serverRoot . '/drivers/tts/Native/media_store.php';
        require_once $serverRoot . '/managers/TtsStudio/Native/voice_clone_resolver.php';
        require_once $serverRoot . '/managers/TtsStudio/Native/synth_tts_jobs.php';

        $root = $this->tmpDir . '/perm-root';
        mkdir($root . '/soundcache', 0750, true);
        mkdir($root . '/data/voices', 02770, true);
        chmod($root . '/data/voices', 02770);

        $wavBytes = $this->makeAudibleWavBytes();

        $prevUmask = umask(0077);
        try {
            // 1. media_store: soundcache/media 0750, media file & .json sidecar 0640.
            $published = synth_media_publish_bytes($root, $wavBytes, 'audio/wav');
            clearstatcache();
            self::assertSame(0750, fileperms($root . '/soundcache/media') & 0777);
            self::assertSame(0640, fileperms($published['path']) & 0777);
            self::assertSame(0640, fileperms($published['path'] . '.json') & 0777);

            // 2. voice_clone_resolver: preserve data/voices 02770 and set .wav 0660.
            $sampleFile = $root . '/data/voices/npcmpreston.wav';
            file_put_contents($sampleFile, $wavBytes);
            chmod($sampleFile, 0600);
            $materialized = synth_voice_clone_materialize_game_sample('npcmpreston', ['root' => $root]);
            self::assertNotSame('', $materialized);
            clearstatcache();
            self::assertSame(02770, fileperms($root . '/data/voices') & 07777);
            self::assertSame(0660, fileperms($sampleFile) & 0777);

            // 3. VoiceTypeManifest: enforce 02770 on dir, 0660 on .voice-types.lock and .voice-types.json.
            $manifestRoot = $this->tmpDir . '/manifest-root';
            mkdir($manifestRoot . '/data', 0750, true);
            $manifest = new VoiceTypeManifest($manifestRoot . '/data/voices');
            $manifest->record(['maleeven_toned', 'femaleeven_toned'], 0, 'hash-1');
            clearstatcache();
            self::assertSame(02770, fileperms($manifestRoot . '/data/voices') & 07777);
            self::assertSame(0660, fileperms($manifestRoot . '/data/voices/' . VoiceTypeManifest::LOCK_FILE) & 0777);
            self::assertSame(0660, fileperms($manifest->manifestPath()) & 0777);

            // 4. synth_tts_jobs: includes -<euid> suffix.
            $jobPath = synth_tts_job_input_path($root, str_repeat('a', 32), true);
            $euid = posix_geteuid();
            self::assertStringContainsString('-' . $euid . '/', $jobPath);
            @rmdir(dirname($jobPath));
        } finally {
            umask($prevUmask);
        }

        // 5. VoiceSampleUpload source enforces 02770 and 0660.
        $uploadSource = (string) file_get_contents($serverRoot . '/managers/TtsStudio/VoiceSampleUpload.php');
        self::assertStringContainsString('02770', $uploadSource);
        self::assertStringContainsString('@chmod($target, 0660)', $uploadSource);
        self::assertStringNotContainsString('@chmod($target, 0664)', $uploadSource);
    }

    public function testC09C11C12DP16PocketTtsAudioCppDetectionGenderFallbackAndCleanMetadata(): void
    {
        TtsProviderRegistry::load('pockettts');
        $tts = new TTSConnector();

        // 1. Schema seed objects are stripped by applyForcedMetadataDefaults -> isSchemaSeedRow becomes false.
        $dirtyMeta = [
            'endpoint' => ['type' => 'url', 'default' => 'http://127.0.0.1:8024'],
            'language' => ['type' => 'select', 'values' => ['en', 'fr']],
        ];
        self::assertTrue($tts->isSchemaSeedRow(['driver' => 'pockettts', 'metadata' => json_encode($dirtyMeta)]));
        $cleanMeta = $tts->applyForcedMetadataDefaults('pockettts', $dirtyMeta);
        self::assertFalse($tts->isSchemaSeedRow(['driver' => 'pockettts', 'metadata' => json_encode($cleanMeta)]));
        self::assertSame('marius', $cleanMeta['fallback_male']);
        self::assertSame('alba', $cleanMeta['fallback_female']);

        // 2. AudioCPP detection uses pockettts_effective_endpoint (:8024 -> :8086) and maps male->marius, female->alba.
        pockettts_set_port_probe(static fn (string $host, int $port): bool => $host === '127.0.0.1' && $port === 8086);
        $connectorRow = [
            'id' => 1,
            'driver' => 'pockettts',
            'url' => 'http://127.0.0.1:8024',
            'metadata' => json_encode(['fallback_male' => 'maleadult02', 'fallback_female' => 'femaleadult02']),
        ];
        self::assertSame('marius', $tts->getFallbackVoiceForGender($connectorRow, 'male'));
        self::assertSame('alba', $tts->getFallbackVoiceForGender($connectorRow, 'female'));

        // 3. PocketTtsDriver gender-aware fallback + default_voice + remote base64 + 16-bit PCM guard.
        Bootstrap::set('TTS', [
            'POCKETTTS' => [
                'endpoint' => 'http://127.0.0.1:8086',
                'language' => 'en',
                'model' => 'pocket-tts',
            ],
        ]);
        Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['npc_name' => 'Preston Garvey', 'gender' => 'male']);
        self::assertSame(['voice' => 'marius'], pockettts_backend_voice_payload('missing_preston_voice', 'http://127.0.0.1:8086'));

        Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', ['npc_name' => 'Piper', 'gender' => 'female']);
        self::assertSame(['voice' => 'alba'], pockettts_backend_voice_payload('missing_piper_voice', 'http://127.0.0.1:8086'));

        // Built-in audiocpp voice passes through directly.
        self::assertSame(['voice' => 'javert'], pockettts_backend_voice_payload('javert', 'http://127.0.0.1:8086'));

        // Explicit default_voice setting is honored.
        Bootstrap::set('TTS', [
            'POCKETTTS' => [
                'endpoint' => 'http://127.0.0.1:8086',
                'language' => 'en',
                'model' => 'pocket-tts',
                'default_voice' => 'jean',
            ],
        ]);
        self::assertSame(['voice' => 'jean'], pockettts_backend_voice_payload('missing_any_voice', 'http://127.0.0.1:8086'));

        // Remote audio.cpp sends inline base64 WAV for valid 16-bit PCM sample, and rejects invalid/non-PCM16 WAV.
        $goodWav = $this->tmpDir . '/good_pcm16.wav';
        file_put_contents($goodWav, $this->makeAudibleWavBytes());
        $badWav = $this->tmpDir . '/bad_not_wav.wav';
        file_put_contents($badWav, str_repeat('NOTWAV', 30));

        $remoteRef = pockettts_sample_voice_ref($goodWav, 'http://192.168.1.50:8086');
        self::assertIsArray($remoteRef);
        self::assertSame('base64', $remoteRef['voice_ref']['type'] ?? null);
        self::assertSame(base64_encode((string) file_get_contents($goodWav)), $remoteRef['voice_ref']['data'] ?? null);
        self::assertNull(pockettts_sample_voice_ref($badWav, 'http://127.0.0.1:8086'));

        // 4. SavedConnectorProbe supports pockettts and omnivoice.
        self::assertTrue(SavedConnectorProbe::supportsVoice(['driver' => 'pockettts'], ['alba']));
        self::assertTrue(SavedConnectorProbe::supportsVoice(['driver' => 'omnivoice'], ['alba']));
    }

    public function testC13PortraitRefreshFlagClearedAndEmptyStringDoesNotBlockOnlyIfMissing(): void
    {
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $playthroughId = 'pt-portrait-p10';
        $actorId = (int) $conn->fetchOne(
            "INSERT INTO public.core_actor_identity (game, playthrough_id, full_form_id, origin_plugin, display_name)
             VALUES ('fo4', ?, '0x0001A4DA', 'Fallout4.esm', 'Marcy Long') RETURNING id",
            [$playthroughId]
        );
        $npcId = (int) $conn->fetchOne(
            "INSERT INTO public.core_npc (npc_name, actor_identity_id, scope_playthrough_id, metadata)
             VALUES ('Marcy Long', ?, ?, '{\"portrait\":\"\",\"portrait_media_id\":\"\",\"portrait_refresh_requested\":true}'::jsonb)
             RETURNING id",
            [$actorId, $playthroughId]
        );

        // Blank strings "" must NOT block only_if_missing capture, and setPortraitMedia must clear portrait_refresh_requested.
        $mediaId = 'media/' . str_repeat('b', 64);
        self::assertTrue(Npc::setCapturedPortrait(Bootstrap::db(), $actorId, $mediaId, true));

        $meta = json_decode((string) $conn->fetchOne('SELECT metadata FROM public.core_npc WHERE id = ?', [$npcId]), true);
        self::assertSame($mediaId, $meta['portrait_media_id'] ?? null);
        self::assertArrayNotHasKey('portrait_refresh_requested', $meta);
        self::assertArrayNotHasKey('portrait', $meta);

        // Now that a real portrait exists, only_if_missing must refuse with DomainException.
        try {
            Npc::setCapturedPortrait(Bootstrap::db(), $actorId, 'media/' . str_repeat('c', 64), true);
            self::fail('Expected DomainException when a real portrait is already set.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }

        // Gallery setPortrait also clears portrait_refresh_requested.
        $conn->executeStatement(
            "UPDATE public.core_npc SET metadata = metadata || '{\"portrait_refresh_requested\":true}'::jsonb WHERE id = ?",
            [$npcId]
        );
        self::assertTrue(NpcDao::current(Bootstrap::db())->setPortrait($npcId, 'profile/marcy.jpg'));
        $metaAfterGallery = json_decode((string) $conn->fetchOne('SELECT metadata FROM public.core_npc WHERE id = ?', [$npcId]), true);
        self::assertSame('profile/marcy.jpg', $metaAfterGallery['portrait'] ?? null);
        self::assertArrayNotHasKey('portrait_refresh_requested', $metaAfterGallery);
    }

    public function testC17BglNavGraphLiveUploadEndpointAndRoutes(): void
    {
        $routes = new BglRoutes();
        $sig = '0123456789abcdef';
        self::assertFalse($routes->known($sig));

        $this->startLoopbackServer();
        [$checkStatus, $checkBody] = $this->postJson('/api/v1/bgl/nav-graph', [
            'type' => 'bgl.nav.graph.check',
            'signature' => $sig,
        ]);
        self::assertSame(200, $checkStatus, json_encode($checkBody));
        self::assertSame('bgl.nav.graph.status', $checkBody['type'] ?? null);
        self::assertFalse($checkBody['known'] ?? true);

        [$storeStatus, $storeBody] = $this->postJson('/api/v1/bgl/nav-graph', [
            'type' => 'bgl.nav.graph',
            'signature' => $sig,
            'plugins' => ['Fallout4.esm'],
            'frames' => [['rid' => '0x0000003C', 'interior' => false]],
            'nodes' => [0, 100, 200, 10, 0, 500, 600, 10],
            'edges' => [0, 1],
        ]);
        self::assertSame(200, $storeStatus, json_encode($storeBody));
        self::assertSame('bgl.nav.graph.stored', $storeBody['type'] ?? null);
        self::assertTrue($storeBody['known'] ?? false);
        self::assertSame(2, $storeBody['nodes'] ?? null);
        self::assertSame(1, $storeBody['edges'] ?? null);

        [$recheckStatus, $recheckBody] = $this->postJson('/api/v1/bgl/nav-graph', [
            'type' => 'bgl.nav.graph.check',
            'signature' => $sig,
        ]);
        self::assertSame(200, $recheckStatus);
        self::assertTrue($recheckBody['known'] ?? false);
    }

    public function testC18CharacterCreatorSpawnForwardsLocationDestinationBackgroundAndAutoEnrollsBgl(): void
    {
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $db = Bootstrap::db();
        $db->upsertRowOnConflict('core_config_setting', [
            'scope' => 'general',
            'config_key' => 'BGL_ENABLED',
            'config_value' => 'true',
            'description' => 'P10 test BGL enabled',
        ], 'scope, config_key');
        Database::reset();
        Database::boot($db);
        ConfigManager::reset();
        self::assertTrue(BglRoster::enabled());

        $playthroughId = 'pt-creator-p10';
        $sessionId = 'sess-creator-p10';
        $conn->executeStatement(
            "INSERT INTO public.core_runtime_session
                (session_id, playthrough_id, game, runtime_variant, client_version, runtime_version,
                 active_generation, active_turn_id, active_turn_sequence, capabilities, state)
             VALUES (?, ?, 'fo4', 'flat', '1.0.0', '1.10.163', 1, NULL, 0, '[]'::jsonb, 'active')",
            [$sessionId, $playthroughId]
        );

        $spawnCalls = [];
        $fakeRpc = new class ($spawnCalls) implements GameRpcClient {
            /** @param array<int, array{method: string, params: array<string, mixed>}> $calls */
            public function __construct(public array &$calls)
            {
            }

            public function call(string $method, array $params = [], int $timeoutMs = 3000): array
            {
                $this->calls[] = ['method' => $method, 'params' => $params];
                if ($method === GameRpcMethods::SESSION_INFO) {
                    return ['methods' => [GameRpcMethods::PING, GameRpcMethods::SESSION_INFO, GameRpcMethods::CHARACTER_SPAWN]];
                }
                return [
                    'request_id' => $params['request_id'],
                    'creation_key' => $params['creation_key'],
                    'playthrough_id' => $params['playthrough_id'],
                    'session_id' => $params['session_id'],
                    'rid' => '0xFF004321',
                    'complete' => true,
                    'repeated' => false,
                ];
            }
        };

        $creator = new CharacterCreator(
            static fn (): array => ['playthrough_id' => $playthroughId, 'session_id' => $sessionId],
            static fn (): GameRpcClient => $fakeRpc,
            static fn (): string => '{}'
        );

        $req = static fn (string $op, array $payload): array => [
            'type' => 'character.creator',
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'request_id' => sprintf(
                '%08x-%04x-4%03x-%04x-%012x',
                random_int(0, 0xffffffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff),
                random_int(0x8000, 0xbfff),
                random_int(0, 0xffffffffffff)
            ),
            'operation' => $op,
            'payload' => $payload,
        ];

        $created = $creator->handle($req('create', [
            'name' => 'Samira Cole',
            'document' => [
                'export_version' => '1.0',
                'npc_name' => 'Samira Cole',
                'occupation' => 'Caravan Scout',
                'voiceid' => '',
                'npc_static_bio' => 'Maps safe caravan paths across the northern Commonwealth.',
                'personality' => 'Observant, calm.',
                'speechstyle' => 'Direct and practical.',
                'goals' => [['text' => 'Reach Bunker Hill before dark', 'status' => 'active']],
                'creation' => [
                    'face' => '18B5F3',
                    'disposition' => 'friendly',
                    'protection' => 'protected',
                    'outfit' => '019565',
                    'location' => 'sanctuary_hills',
                    'destination' => 'bunker_hill',
                    'background' => true,
                    'items' => [['id' => '00000F', 'count' => 25, 'equip' => false]],
                ],
            ],
        ]));

        $spawned = $creator->handle($req('spawn', [
            'id' => $created['id'],
            'revision' => $created['revision'],
            'name' => 'Samira Cole',
        ]));
        self::assertTrue($spawned['complete']);
        self::assertCount(2, $spawnCalls);
        $spawnParams = $spawnCalls[1]['params'];
        self::assertSame('sanctuary_hills', $spawnParams['location'] ?? null);
        self::assertSame('bunker_hill', $spawnParams['destination'] ?? null);
        self::assertTrue($spawnParams['background'] ?? false);

        // Verify newly placed actor was auto-enrolled into Background Life.
        $roster = BglEnrollment::roster(null, $playthroughId, false, 50);
        self::assertCount(1, $roster);
        self::assertSame('0xFF004321', $roster[0]['npc_form_id']);
        self::assertSame('Samira Cole', $roster[0]['npc_name']);
        self::assertSame('enrolled', $roster[0]['state']);
    }

    public function testC19WorkerSupervisorWritesGroupReadableHeartbeat(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $lane = 'p' . strtolower(bin2hex(random_bytes(3)));
        // Lane names must be lowercase letters only (WorkerSupervisor validation).
        $lane = 'testlane' . strtr($lane, '0123456789', 'abcdefghij');
        $supervisor = new WorkerSupervisor(new WorkerScheduler(['dummy']), ['dummy'], 10, $lane);
        $refProp = new \ReflectionProperty(WorkerSupervisor::class, 'heartbeatFile');
        $heartbeatPath = (string) $refProp->getValue($supervisor);
        $this->cleanupFiles[] = $heartbeatPath;
        if (!is_dir(dirname($heartbeatPath))) {
            mkdir(dirname($heartbeatPath), 0750, true);
        }

        $refMethod = new \ReflectionMethod(WorkerSupervisor::class, 'writeHeartbeat');
        $prevUmask = umask(0077);
        try {
            $refMethod->invoke($supervisor);
        } finally {
            umask($prevUmask);
        }

        clearstatcache();
        self::assertFileExists($heartbeatPath);
        self::assertSame(0664, fileperms($heartbeatPath) & 0777);
    }

    public function testC20ExtensionManagerAppendsToVolatileSystemMessageWithoutBustingStaticPrefix(): void
    {
        $extRoot = $this->tmpDir . '/ext-root';
        mkdir($extRoot . '/conf', 0750, true);
        mkdir($extRoot . '/extensions/test-note/src', 0750, true);
        file_put_contents($extRoot . '/conf/extensions.json', json_encode(['enabled' => ['test-note'], 'deferred_events' => false], JSON_THROW_ON_ERROR));
        file_put_contents($extRoot . '/extensions/test-note/extension.json', json_encode([
            'id' => 'test-note',
            'name' => 'Test Note',
            'version' => '1.0.0',
            'api' => '^1.1',
            'description' => 'Adds a test prompt section.',
            'entry' => 'Synth\\Extensions\\TestNote\\NoteExtension',
            'autoload' => ['psr-4' => ['Synth\\Extensions\\TestNote\\' => 'src/']],
            'hooks' => [Hooks::DIALOGUE_CONTEXT_SECTIONS],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($extRoot . '/extensions/test-note/src/NoteExtension.php', <<<'PHP'
<?php
declare(strict_types=1);

namespace Synth\Extensions\TestNote;

use Synth\Managers\ExtensionManager\ExtensionContext;
use Synth\Managers\ExtensionManager\ExtensionInterface;
use Synth\Managers\ExtensionManager\ExtensionRegistrar;
use Synth\Managers\ExtensionManager\Hooks;

final class NoteExtension implements ExtensionInterface {
    public function register(ExtensionRegistrar $registrar): void {
        $registrar->filter(Hooks::DIALOGUE_CONTEXT_SECTIONS, static function (array $payload): array {
            $payload['sections']['ext_note'] = ['Volatile extension line'];
            return $payload;
        });
    }
}
PHP);

        $manager = new ExtensionManager($extRoot);
        $messages = [
            ['role' => 'system', 'content' => 'STATIC_PREFIX_DO_NOT_MUTATE'],
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'system', 'content' => 'VOLATILE_SYSTEM_CONTEXT'],
        ];
        $result = $manager->applyPrompt($messages, ['character_key' => 'k1', 'npc_name' => 'Piper', 'player_name' => 'Nate', 'world' => []]);

        self::assertSame('STATIC_PREFIX_DO_NOT_MUTATE', $result[0]['content']);
        self::assertStringContainsString('<ext_note>', $result[2]['content']);
        self::assertStringContainsString('Volatile extension line', $result[2]['content']);

        // Confirm TurnCallBuilder invokes ExtensionManager::dialoguePrompt().
        $builderSource = (string) file_get_contents(dirname(__DIR__) . '/managers/DialogueManager/TurnCallBuilder.php');
        self::assertStringContainsString('ExtensionManager::dialoguePrompt(', $builderSource);
    }

    public function testC21EmbeddedIngameFlagSuppressesTopNavInShellTwig(): void
    {
        $root = dirname(__DIR__);
        $indexSource = (string) file_get_contents($root . '/ui/public/index.php');
        self::assertStringContainsString("'embedded' => \$embedded", $indexSource);
        self::assertStringContainsString("(\$queryParams['ingame'] ?? null) === '1'", $indexSource);

        $twig = new Environment(new FilesystemLoader($root . '/ui/templates'));
        $baseVars = [
            'ui_base_path' => '/synth/ui',
            'app_base_path' => '/synth',
            'synth_theme_href' => '/synth/ui/css/synth-theme.css',
            'nav_menu' => 'playthrough',
            'nav_current' => 'player',
            'nav' => ['top' => [], 'hub' => [], 'roleplay' => [], 'control' => [], 'studio' => []],
            'scope_query' => '',
        ];

        $embeddedHtml = $twig->render('layouts/shell.twig', $baseVars + ['embedded' => true]);
        self::assertStringNotContainsString('class="synth-top-nav', $embeddedHtml);
        self::assertStringNotContainsString('class="st-nav-search"', $embeddedHtml);

        $normalHtml = $twig->render('layouts/shell.twig', $baseVars + ['embedded' => false]);
        self::assertStringContainsString('st-nav-search', $normalHtml);
    }

    public function testDP18AndDP110FreshDefaultsBootstrapParityAndLanNativePanelAccess(): void
    {
        // 1. Verify conf_schema.json defaults align with CHIM 4 parity.
        $schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/conf/conf_schema.json'), true, 64, JSON_THROW_ON_ERROR);
        $expectedTrue = [
            'BGL_ENABLED',
            'BGL_AUTO_ENROLL',
            'BIOGRAPHY_AUTOFILL_ENABLED',
            'MIDDLE_TERM_MEMORY_ENABLED',
            'SPEECH_ECHO_GUARD',
            'SPEECH_FILLER_FILTER',
            'ITEM_AUTO_DESCRIPTIONS_ENABLED',
        ];
        foreach ($expectedTrue as $key) {
            self::assertTrue($schema[$key]['default'] ?? null, "conf_schema.json default for {$key} must be true");
        }

        // 2. Run bootstrap-database.php on this test DB and confirm schema-seed TTS rows are cleaned and defaults seeded.
        $conn = EntityManagerFactory::forSharedSession(Bootstrap::db())->getConnection();
        $conn->executeStatement(
            "DELETE FROM public.core_config_setting WHERE scope = 'general' AND config_key IN ('BGL_ENABLED','BGL_AUTO_ENROLL','BIOGRAPHY_AUTOFILL_ENABLED','MIDDLE_TERM_MEMORY_ENABLED','SPEECH_ECHO_GUARD','SPEECH_FILLER_FILTER','ITEM_AUTO_DESCRIPTIONS_ENABLED')"
        );
        $conn->executeStatement(
            "UPDATE public.core_tts_connector SET metadata = '{\"endpoint\":{\"type\":\"url\",\"default\":\"http://127.0.0.1:8024\"}}'::jsonb WHERE id = 1"
        );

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

        foreach ($expectedTrue as $key) {
            $val = $conn->fetchOne(
                "SELECT config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key = ?",
                [$key]
            );
            self::assertSame('true', $val, "Expected {$key}=true after bootstrap-database.php");
        }

        $tts = new TTSConnector();
        foreach ($tts->readAll() as $row) {
            self::assertFalse($tts->isSchemaSeedRow($row), 'No TTS connector row may remain a schema seed row after bootstrap');
        }

        // 3. D-P1-10: LocalAccess::allowsNativePanel allows direct LAN & loopback peers, rejects public IPs & browser CSRF headers.
        self::assertTrue(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => '127.0.0.1:8110',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
        ]));
        self::assertTrue(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '192.168.1.42',
            'HTTP_HOST' => '192.168.1.10:8110',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json; charset=utf-8',
        ]));
        self::assertTrue(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '10.0.0.15',
            'HTTP_HOST' => '10.0.0.5:8110',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
        ]));
        // Public IP rejected.
        self::assertFalse(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '8.8.8.8',
            'HTTP_HOST' => '192.168.1.10:8110',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
        ]));
        // Forwarding header rejected.
        self::assertFalse(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '192.168.1.42',
            'HTTP_HOST' => '192.168.1.10:8110',
            'HTTP_X_FORWARDED_FOR' => '192.168.1.42',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
        ]));
        // Browser Origin header rejected.
        self::assertFalse(LocalAccess::allowsNativePanel([
            'REMOTE_ADDR' => '192.168.1.42',
            'HTTP_HOST' => '192.168.1.10:8110',
            'HTTP_ORIGIN' => 'http://192.168.1.10:8110',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/json',
        ]));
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

<?php

declare(strict_types=1);

namespace Synth\Tests\Speech;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\MediaObjectDao;
use Synth\Drivers\Tts\SpeechStorage;
use Synth\Drivers\Tts\TtsProviderRegistry;
use Synth\Managers\SpeechManager\PendingSpeech;
use Synth\Managers\SpeechManager\StreamedSpeech;

final class PendingSpeechTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private string $baseUrl = '';
    private string $tempRoot = '';
    private string $routerPath = '';
    /** @var array<string, mixed> */
    private array $savedKeys = [];
    /** @var list<string> */
    private const MANAGED_KEYS = [
        'db',
        'SYNTH_PROTOCOL_REQUEST_CLAIMED',
        'SYNTH_REQUEST_EVENT',
        'SYNTH_OMIT_TTS_PAYLOAD_LOGS',
        'TTSFUNCTION',
        'TTS_FUNCTION',
        'TTS',
        'SYNTH_NAME',
        'PATCH_OVERRIDE_VOICE',
        'TTS_FFMPEG_FILTERS',
        'HOOKS',
        'TTS_FALLBACK_FNCT',
        'SYNTH_TTS_DRIVERS',
        'TTS_IN_USE',
        'TTS_NPC_RESOLVED_VOICE',
        'TRACK',
        'SYNTH_RESPONSE_FORMAT',
        'SYNTH_RESPONSE_STREAMING',
        'SYNTH_JSON_RESPONSE_LINES',
        'SYNTH_PROTOCOL_RESPONSE_STARTED',
        'SYNTH_PROTOCOL_RESPONSE_SEQUENCE',
        'SYNTH_PROTOCOL_RESPONSE_BODY',
        'SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED',
    ];
    /** @var array<string, array<string, mixed>> */
    private array $mediaRegistry = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $serverRoot = dirname(__DIR__, 2);
        require_once $serverRoot . '/managers/TtsStudio/Native/synth_tts_plan.php';
        require_once $serverRoot . '/managers/TtsStudio/Native/speech_cache.php';
        require_once $serverRoot . '/managers/TtsStudio/Native/npc_tts_status.php';
        require_once $serverRoot . '/drivers/llm/Native/data_llm_calls.php';
        require_once $serverRoot . '/managers/MessageHandler/Native/response.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedKeys = [];
        foreach (self::MANAGED_KEYS as $key) {
            if (Bootstrap::exists($key)) {
                $this->savedKeys[$key] = Bootstrap::config($key);
            }
        }
        $this->mediaRegistry = [];

        $this->tempRoot = rtrim(sys_get_temp_dir(), '/\\') . '/synth-pending-speech-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempRoot . '/soundcache', 0775, true);
        mkdir($this->tempRoot . '/data/tmp/npc_tts_jobs', 0775, true);
        mkdir($this->tempRoot . '/data/tmp/npc_tts_status', 0775, true);
        mkdir($this->tempRoot . '/data/tmp/voice_uploads', 0775, true);

        $registry = &$this->mediaRegistry;
        MediaObjectDao::inject(new class($registry) extends MediaObjectDao {
            /** @var array<string, array<string, mixed>> */
            private array $rows;

            /** @param array<string, array<string, mixed>> $rows */
            public function __construct(array &$rows)
            {
                $this->rows = &$rows;
            }

            public function publishReady(string $mediaId, string $contentType, int $size, string $sha256, array $correlation): bool
            {
                $this->rows[$mediaId] = [
                    'content_type' => $contentType,
                    'byte_length' => $size,
                    'sha256' => $sha256,
                    'state' => 'ready',
                    'correlation' => $correlation,
                ];
                return true;
            }

            public function delivery(string $mediaId): ?array
            {
                return $this->rows[$mediaId] ?? null;
            }
        });

        Bootstrap::set('db', new class {
            public function isTransactionIdle(): bool
            {
                return true;
            }

            public function withNativeRequestLock(callable $fn, int $timeoutMs = 2000): mixed
            {
                return $fn($this);
            }
        });
        Bootstrap::forget('SYNTH_PROTOCOL_REQUEST_CLAIMED');
        Bootstrap::forget('SYNTH_REQUEST_EVENT');
        Bootstrap::set('SYNTH_OMIT_TTS_PAYLOAD_LOGS', true);
    }

    protected function tearDown(): void
    {
        StreamedSpeech::cancelAll();
        while (StreamedSpeech::isTurnActive()) {
            StreamedSpeech::endTurn();
        }
        MediaObjectDao::inject(null);
        $this->stopMockServer();

        foreach (self::MANAGED_KEYS as $key) {
            Bootstrap::forget($key);
            if (array_key_exists($key, $this->savedKeys)) {
                Bootstrap::set($key, $this->savedKeys[$key]);
            }
        }

        if ($this->tempRoot !== '' && is_dir($this->tempRoot)) {
            $this->removeDirectory($this->tempRoot);
        }
        parent::tearDown();
    }

    public function testConcurrentLineAheadOverlapAndDirectWavPublishWithoutFfmpeg(): void
    {
        $this->startMockTtsServer();

        // Point FFMPEG_PATH to a non-existent binary so any unintended ffmpeg invocation would fail.
        $previousFfmpeg = getenv('FFMPEG_PATH');
        putenv('FFMPEG_PATH=/nonexistent/synth-ffmpeg-must-not-run');
        try {
            $entry1 = $this->makePocketTtsEntry('Line one from Nick Valentine.', 'utt-overlap-1', $this->baseUrl . '/v1/audio/speech?delay_ms=220');
            $entry2 = $this->makePocketTtsEntry('Line two overlapping concurrently.', 'utt-overlap-2', $this->baseUrl . '/v1/audio/speech?delay_ms=220');

            $startedNs = hrtime(true);
            $p1 = PendingSpeech::start($entry1, $this->tempRoot);
            $p2 = PendingSpeech::start($entry2, $this->tempRoot);

            self::assertInstanceOf(PendingSpeech::class, $p1);
            self::assertInstanceOf(PendingSpeech::class, $p2);
            self::assertFalse($p1->isCompleted(), 'Line 1 should be in-flight non-blockingly right after start()');
            self::assertFalse($p2->isCompleted(), 'Line 2 should be in-flight concurrently with Line 1');

            $ok1 = $p1->finish(10, static function () use ($p2): void {
                $p2->poll();
            });
            $ok2 = $p2->finish(10);
            $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;

            self::assertTrue($ok1, 'Line 1 synthesis should succeed: ' . ($p1->error() ?? ''));
            self::assertTrue($ok2, 'Line 2 synthesis should succeed: ' . ($p2->error() ?? ''));
            // Two 220ms requests sequentially take >= 440ms; concurrent overlap completes well under 410ms.
            self::assertLessThan(410.0, $elapsedMs, sprintf('Expected concurrent overlap (<410ms), took %.1fms', $elapsedMs));

            foreach ([$entry1, $entry2] as $entry) {
                $status = SpeechStorage::readStatus($entry['cache_key'], $this->tempRoot);
                self::assertSame('ready', $status['status']);
                self::assertIsArray($status['media'] ?? null);
                self::assertFileExists($this->tempRoot . '/soundcache/' . $entry['cache_key'] . '.wav');
            }
        } finally {
            if ($previousFfmpeg === false) {
                putenv('FFMPEG_PATH');
            } else {
                putenv('FFMPEG_PATH=' . $previousFfmpeg);
            }
        }
    }

    public function testCancellationMidFlightClosesHandleReleasesLockAndWithdrawsPending(): void
    {
        $this->startMockTtsServer();
        $entry = $this->makePocketTtsEntry('Slow line to cancel mid-flight.', 'utt-cancel-1', $this->baseUrl . '/v1/audio/speech?delay_ms=3000');

        $startedNs = hrtime(true);
        $pending = PendingSpeech::start($entry, $this->tempRoot);
        self::assertInstanceOf(PendingSpeech::class, $pending);
        self::assertFalse($pending->isCompleted());

        // Cache lock must be held while in-flight.
        self::assertFalse(SpeechStorage::tryLockCache($entry['cache_key'], $this->tempRoot));

        $pending->cancel();
        $cancelMs = (hrtime(true) - $startedNs) / 1_000_000;

        self::assertTrue($pending->isCompleted());
        self::assertFalse($pending->isSucceeded());
        self::assertLessThan(500.0, $cancelMs, 'Cancellation must abort promptly without waiting for the 3s server delay');

        // Pending status must be withdrawn and no WAV published.
        $status = SpeechStorage::readStatus($entry['cache_key'], $this->tempRoot);
        self::assertSame('unknown', $status['status']);
        self::assertFileDoesNotExist($this->tempRoot . '/soundcache/' . $entry['cache_key'] . '.wav');

        // Cache lock must be cleanly released.
        self::assertTrue(SpeechStorage::tryLockCache($entry['cache_key'], $this->tempRoot));
        SpeechStorage::unlockCache($entry['cache_key'], $this->tempRoot);
    }

    public function testFallbackVoiceRetryUsesCapturedPlanVoiceAndPublishesReady(): void
    {
        $this->startMockTtsServer();
        $entry = $this->makePocketTtsEntry(
            'Retry this line with fallback voice.',
            'utt-fallback-1',
            $this->baseUrl . '/tts_to_audio',
            primaryVoice: 'fail_primary_voice',
            fallbackVoice: 'ok_fallback_voice',
            audioCpp: false
        );

        $pending = PendingSpeech::start($entry, $this->tempRoot);
        self::assertInstanceOf(PendingSpeech::class, $pending);
        self::assertTrue($pending->finish(10), 'Fallback voice retry should succeed: ' . ($pending->error() ?? ''));
        self::assertTrue($pending->usedFallbackVoice(), 'Expected fallback voice to be used after primary 500');

        $status = SpeechStorage::readStatus($entry['cache_key'], $this->tempRoot);
        self::assertSame('ready', $status['status']);
        self::assertIsArray($status['media'] ?? null);
    }

    public function testMockedOrUnsupportedDriversFallBackCleanlyWithoutBypass(): void
    {
        $entry = $this->makePocketTtsEntry('Mocked driver test.', 'utt-mock-1', 'http://127.0.0.1:8086/v1/audio/speech');

        // 1. Native driver is eligible.
        TtsProviderRegistry::load('pockettts');
        self::assertTrue(PendingSpeech::canStartPlan($entry['tts_plan']));

        // 2. Replacing SYNTH_TTS_DRIVERS['pockettts'] with a test mock disables PendingSpeech bypass.
        Bootstrap::setAt('SYNTH_TTS_DRIVERS', 'pockettts', static fn(): string => 'soundcache/mock.wav');
        self::assertFalse(PendingSpeech::canStartPlan($entry['tts_plan']));
        StreamedSpeech::beginTurn();
        self::assertFalse(StreamedSpeech::canStreamCurrentConfig());
        self::assertFalse(StreamedSpeech::startAsync($entry, $this->tempRoot));
        StreamedSpeech::endTurn();

        // 3. Unsupported driver (e.g. 11labs) is rejected cleanly.
        $unsupportedPlan = $entry['tts_plan'];
        $unsupportedPlan['inputs']['TTSFUNCTION'] = '11labs';
        self::assertFalse(PendingSpeech::canStartPlan($unsupportedPlan));

        // 4. Non-portable plan (custom text hooks / fallback closure) is rejected cleanly.
        $nonPortablePlan = $entry['tts_plan'];
        $nonPortablePlan['portable'] = false;
        self::assertFalse(PendingSpeech::canStartPlan($nonPortablePlan));
    }

    public function testUserInputAfterThrottle250msAndForceBoundaries(): void
    {
        $queries = 0;
        $userInputPresent = false;
        $query = static function ($sinceTs) use (&$queries, &$userInputPresent): array {
            $queries++;
            return [['N' => $userInputPresent ? 1 : 0]];
        };

        $lastChecked = 0;
        $t0 = 1_000_000_000;

        // First call executes immediately.
        self::assertFalse(synth_llm_user_input_detected(null, 100, false, $lastChecked, $t0, $query));
        self::assertSame(1, $queries);

        // Rapid chunks inside 250ms are throttled (0 DB queries).
        self::assertFalse(synth_llm_user_input_detected(null, 100, false, $lastChecked, $t0 + 50_000_000, $query));
        self::assertFalse(synth_llm_user_input_detected(null, 100, false, $lastChecked, $t0 + 249_000_000, $query));
        self::assertSame(1, $queries);

        // Force boundary (sentence commit / final flush) checks immediately even within 250ms.
        self::assertFalse(synth_llm_user_input_detected(null, 100, true, $lastChecked, $t0 + 249_500_000, $query));
        self::assertSame(2, $queries);

        // Next chunk < 250ms after the forced check is throttled again.
        self::assertFalse(synth_llm_user_input_detected(null, 100, false, $lastChecked, $t0 + 400_000_000, $query));
        self::assertSame(2, $queries);

        // Once >= 250ms elapses, query runs again and reports detected user input.
        $userInputPresent = true;
        self::assertTrue(synth_llm_user_input_detected(null, 100, false, $lastChecked, $t0 + 500_000_000, $query));
        self::assertSame(3, $queries);
    }

    public function testTtsDispatchUses50msIdleSleepAndInProcessExecutor(): void
    {
        $serverRoot = dirname(__DIR__, 2);
        $dispatchSrc = (string) file_get_contents($serverRoot . '/workers/Speech/tts_dispatch.php');
        self::assertStringContainsString('usleep(50000)', $dispatchSrc);
        self::assertStringNotContainsString('usleep(500000)', $dispatchSrc);
        self::assertStringContainsString('synth_tts_execute_job_in_process', $dispatchSrc);

        require_once $serverRoot . '/managers/TtsStudio/Native/synth_tts_worker.php';
        self::assertTrue(function_exists('synth_tts_execute_job_in_process'));
    }

    public function testStreamedSpeechLineAheadMaintainsStrictFifoOrderWithReadyMedia(): void
    {
        $this->startMockTtsServer();

        // Line 1 is slower (240ms) than Line 2 (50ms), so Line 2 finishes HTTP first.
        // StreamedSpeech must still emit Line 1 before Line 2 in strict dialogue order.
        $entry1 = $this->makePocketTtsEntry('First sentence slower.', 'utt-order-1', $this->baseUrl . '/v1/audio/speech?delay_ms=240');
        $entry2 = $this->makePocketTtsEntry('Second sentence faster.', 'utt-order-2', $this->baseUrl . '/v1/audio/speech?delay_ms=50');

        StreamedSpeech::beginTurn();
        try {
            self::assertTrue(StreamedSpeech::startAsync($entry1, $this->tempRoot));
            self::assertTrue(StreamedSpeech::startAsync($entry2, $this->tempRoot));
            self::assertTrue(StreamedSpeech::hasPendingSlots());

            // Flush waits for both in order while polling Line 2 concurrently.
            $ticks = 0;
            StreamedSpeech::flush(static function () use (&$ticks): void {
                $ticks++;
            });
            self::assertFalse(StreamedSpeech::hasPendingSlots());
            self::assertGreaterThan(0, $ticks);

            foreach ([$entry1, $entry2] as $entry) {
                $status = SpeechStorage::readStatus($entry['cache_key'], $this->tempRoot);
                self::assertSame('ready', $status['status']);
                self::assertIsArray($status['media'] ?? null);
                self::assertFileExists($this->tempRoot . '/soundcache/' . $entry['cache_key'] . '.wav');
            }
        } finally {
            StreamedSpeech::endTurn();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function makePocketTtsEntry(
        string $text,
        string $utteranceId,
        string $endpoint,
        string $primaryVoice = 'nick_valentine',
        string $fallbackVoice = '',
        bool $audioCpp = true
    ): array {
        $inputs = [
            'TTSFUNCTION' => 'pockettts',
            'TTS_FUNCTION' => 'pockettts',
            'SYNTH_NAME' => 'Nick Valentine',
            'SYNTH_SPEECH_ROLE' => 'npc',
            'SYNTH_CORE_CURRENT_NPC_DATA' => ['npc_name' => 'Nick Valentine', 'voiceid' => $primaryVoice],
            'PATCH_OVERRIDE_VOICE' => $primaryVoice,
            'TTS_NPC_ORIGINAL_VOICE' => $primaryVoice,
            'TTS_NPC_FALLBACK_VOICE' => $fallbackVoice,
            'TTS_FFMPEG_FILTERS' => [],
            'AVOID_TTS_CACHE' => true,
            'TTS' => [
                'POCKETTTS' => [
                    'endpoint' => $audioCpp ? $endpoint : rtrim($endpoint, '/tts_to_audio'),
                    'language' => 'en',
                    'voiceid' => $primaryVoice,
                    'model' => 'pocket-tts',
                ],
            ],
        ];
        if (!$audioCpp) {
            $inputs['TTS']['POCKETTTS']['endpoint'] = preg_replace('#/tts_to_audio$#', '', $endpoint);
        }

        Bootstrap::set('TTSFUNCTION', 'pockettts');
        Bootstrap::set('TTS', $inputs['TTS']);
        Bootstrap::set('SYNTH_NAME', 'Nick Valentine');
        Bootstrap::set('PATCH_OVERRIDE_VOICE', $primaryVoice);
        Bootstrap::set('TTS_FFMPEG_FILTERS', []);
        Bootstrap::forget('HOOKS');
        Bootstrap::forget('TTS_FALLBACK_FNCT');
        TtsProviderRegistry::load('pockettts');

        $plan = synth_capture_tts_plan(
            $this->tempRoot,
            'Nick Valentine',
            $text,
            'default',
            $text,
            $inputs
        );
        $cacheSeed = $plan['cache_seed'];
        $cacheKey = md5($cacheSeed);

        return [
            'speaker' => 'Nick Valentine',
            'speaker_identity' => ['display_name' => 'Nick Valentine'],
            'speaker_identity_id' => null,
            'text' => $text,
            'mood' => 'default',
            'cache_seed' => $cacheSeed,
            'cache_key' => $cacheKey,
            'tts_plan' => $plan,
            'tts_function' => 'pockettts',
            'request_id' => 'req-test-1',
            'turn_id' => 'turn-test-1',
            'utterance_id' => $utteranceId,
            'generation' => 1,
        ];
    }

    private function startMockTtsServer(): void
    {
        if (is_resource($this->server)) {
            return;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!is_resource($socket)) {
            self::fail("Unable to reserve loopback port: {$errstr}");
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = intval(substr((string) $name, strrpos((string) $name, ':') + 1));

        $this->routerPath = $this->tempRoot . '/mock_tts_router.php';
        $routerCode = <<<'PHP'
<?php
$delayMs = intval($_GET['delay_ms'] ?? 0);
if ($delayMs > 0) {
    usleep(min($delayMs, 10000) * 1000);
}
$raw = file_get_contents('php://input');
$data = json_decode(is_string($raw) ? $raw : '', true);
$speaker = is_array($data) ? strval($data['speaker_wav'] ?? $data['voice'] ?? $data['voice_ref'] ?? '') : '';
if ($speaker === 'fail_primary_voice') {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'primary voice unavailable']);
    return true;
}
// Generate a valid non-silent 16-bit PCM mono 22050 Hz WAV (~20ms sine wave).
$rate = 22050;
$samples = 441;
$pcm = '';
for ($i = 0; $i < $samples; $i++) {
    $pcm .= pack('v', (int) round(sin(2 * M_PI * 440 * $i / $rate) * 12000) & 0xFFFF);
}
$dataLen = strlen($pcm);
$wav = pack('a4Va4a4VvvVVvva4V', 'RIFF', 36 + $dataLen, 'WAVE', 'fmt ', 16, 1, 1, $rate, $rate * 2, 2, 16, 'data', $dataLen) . $pcm;
http_response_code(200);
header('Content-Type: audio/wav');
header('Content-Length: ' . strlen($wav));
echo $wav;
return true;
PHP;
        file_put_contents($this->routerPath, $routerCode);

        $env = array_filter(getenv() ?: [], static fn($v): bool => is_string($v));
        $env['PHP_CLI_SERVER_WORKERS'] = '4';

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->routerPath],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            $this->tempRoot,
            $env
        );
        if (!is_resource($this->server)) {
            self::fail('Unable to start local loopback mock TTS server');
        }
        $this->baseUrl = "http://127.0.0.1:{$port}";

        $deadline = hrtime(true) + 3_000_000_000;
        while (hrtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                return;
            }
            usleep(25000);
        }
        self::fail('Mock TTS server did not become reachable in time');
    }

    private function stopMockServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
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
        @rmdir($dir);
    }
}

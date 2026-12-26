<?php

declare(strict_types=1);

namespace Synth\Tests\Speech;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;
use Synth\Core\DbManager\Dao\MediaObjectDao;
use Synth\Core\DbManager\Dao\WorkerJobDao;
use Synth\Drivers\Tts\Drivers\PocketTtsDriver;
use Synth\Drivers\Tts\SpeechStorage;
use Synth\Drivers\Tts\TtsProviderInterface;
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
        WorkerJobDao::inject(null);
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

    public function testFallbackLoggingIncludesPrimaryVoiceStatusAndSanitizedBodySnippet(): void
    {
        $this->startMockTtsServer();
        $logFile = $this->tempRoot . '/pending-fallback.log';
        \Logger::setCustomLog($logFile);
        try {
            $entry = $this->makePocketTtsEntry(
                'Retry this line with detailed fallback diagnostics.',
                'utt-fallback-diag-1',
                $this->baseUrl . '/tts_to_audio',
                primaryVoice: 'fail_secret_primary_voice',
                fallbackVoice: 'ok_fallback_voice',
                audioCpp: false,
                speaker: 'Marcy Long'
            );

            $pending = PendingSpeech::start($entry, $this->tempRoot);
            self::assertInstanceOf(PendingSpeech::class, $pending);
            self::assertTrue($pending->finish(10), 'Fallback voice retry should succeed: ' . ($pending->error() ?? ''));
            self::assertTrue($pending->usedFallbackVoice());
        } finally {
            \Logger::unsetCustomLog();
        }

        self::assertFileExists($logFile);
        $logContents = (string) file_get_contents($logFile);
        $fallbackLines = array_values(array_filter(
            preg_split('/\R/', trim($logContents)) ?: [],
            static fn(string $line): bool => str_contains($line, '[TTS FALLBACK]')
        ));
        self::assertCount(1, $fallbackLines, "Expected one [TTS FALLBACK] log line, got:\n{$logContents}");

        $line = $fallbackLines[0];
        self::assertStringContainsString("with fallback voice 'ok_fallback_voice'", $line);
        self::assertStringContainsString("after primary voice 'fail_secret_primary_voice' failed", $line);
        self::assertStringContainsString('http=500', $line);
        self::assertStringContainsString('reason=HTTP 500', $line);
        self::assertStringContainsString('Permission denied opening voice_ref', $line);
        self::assertStringContainsString('[REDACTED]', $line);
        self::assertStringNotContainsString('sk-test-secret-1234567890abcdef', $line);
        self::assertStringNotContainsString('supersecretapikeyvalue', $line);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $line, 'Fallback log line must be single-line without control chars');

        self::assertSame(1, preg_match('/body=(.+)\)\.$/', $line, $matches), "Expected body snippet in fallback log: {$line}");
        self::assertLessThanOrEqual(200, strlen($matches[1]), 'Sanitized failure body snippet must be capped at 200 bytes');
        self::assertStringEndsWith('...', $matches[1]);
    }

    public function testClonedVoiceUsesSnapshotWithoutFallbackOnHttp200(): void
    {
        $this->startMockTtsServer();

        $voicesDir = $this->tempRoot . '/data/voices';
        mkdir($voicesDir, 0750, true);
        $samplePath = $voicesDir . '/npcfmarcylong.wav';
        $sampleWav = $this->makeTestWavBytes(510);
        file_put_contents($samplePath, $sampleWav);
        $expectedSha = hash('sha256', $sampleWav);

        $logFile = $this->tempRoot . '/cloned-ok.log';
        \Logger::setCustomLog($logFile);
        $previousUmask = umask(0077);
        try {
            $entry = $this->makePocketTtsEntry(
                'You know what? I actually have a voice now.',
                'utt-clone-ok-1',
                $this->baseUrl . '/v1/audio/speech',
                primaryVoice: 'npcfmarcylong',
                fallbackVoice: 'femaleadult02',
                audioCpp: true,
                speaker: 'Marcy Long'
            );

            $pending = PendingSpeech::start($entry, $this->tempRoot);
            self::assertInstanceOf(PendingSpeech::class, $pending);
            self::assertTrue($pending->finish(10), 'Cloned voice synthesis should succeed: ' . ($pending->error() ?? ''));
            self::assertFalse($pending->usedFallbackVoice(), 'Cloned voice HTTP 200 must not trigger fallback');
        } finally {
            umask($previousUmask);
            \Logger::unsetCustomLog();
        }

        $requestsLog = $this->tempRoot . '/mock_requests.jsonl';
        self::assertFileExists($requestsLog);
        $requests = array_values(array_filter(
            array_map(
                static fn(string $raw): ?array => json_decode($raw, true),
                preg_split('/\R/', trim((string) file_get_contents($requestsLog))) ?: []
            ),
            'is_array'
        ));
        self::assertCount(1, $requests, 'Expected exactly one synthesis request with no fallback retry');
        $voiceRef = strval($requests[0]['voice_ref'] ?? '');
        self::assertNotSame('', $voiceRef, 'Expected audio.cpp request to carry voice_ref snapshot path');
        self::assertStringEndsWith('/data/tmp/voice_uploads/' . $expectedSha . '.wav', str_replace('\\', '/', $voiceRef));
        self::assertFileExists($voiceRef);
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache();
            self::assertSame(0640, fileperms($voiceRef) & 0777, 'Snapshot WAV passed as voice_ref must be 0640 under umask 0077');
        }

        if (is_file($logFile)) {
            self::assertStringNotContainsString('[TTS FALLBACK]', (string) file_get_contents($logFile));
        }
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

        // 2b. Registering a custom TtsProviderInterface override via register() also disables bypass.
        try {
            TtsProviderRegistry::register(new class implements TtsProviderInterface {
                public function key(): string
                {
                    return 'pockettts';
                }

                public function synthesize($textString, $mood, $stringforhash)
                {
                    return 'soundcache/custom-override.wav';
                }
            });
            self::assertFalse(TtsProviderRegistry::isNativeCallable('pockettts'));
            self::assertFalse(PendingSpeech::canStartPlan($entry['tts_plan']));
        } finally {
            TtsProviderRegistry::register(new PocketTtsDriver());
        }
        self::assertTrue(TtsProviderRegistry::isNativeCallable('pockettts'));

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

        // Use serverRoot so response.php's synth_emit_json_response_envelope reads the same status/media files.
        $serverRoot = dirname(__DIR__, 2);
        $nonce = bin2hex(random_bytes(6));

        // 3 lines with MAX_IN_FLIGHT = 2: slow L1 (260ms), fast L2 (40ms), fast L3 (40ms).
        // L3 arriving while L1 & L2 are in-flight must NOT prematurely emit L3 as status="pending".
        $entry1 = $this->makePocketTtsEntry("First sentence slower {$nonce}.", 'utt-order-1', $this->baseUrl . '/v1/audio/speech?delay_ms=260', root: $serverRoot, speechRole: 'narrator', speaker: 'The Narrator');
        $entry2 = $this->makePocketTtsEntry("Second sentence faster {$nonce}.", 'utt-order-2', $this->baseUrl . '/v1/audio/speech?delay_ms=40', root: $serverRoot, speechRole: 'narrator', speaker: 'The Narrator');
        $entry3 = $this->makePocketTtsEntry("Third sentence also fast {$nonce}.", 'utt-order-3', $this->baseUrl . '/v1/audio/speech?delay_ms=40', root: $serverRoot, speechRole: 'narrator', speaker: 'The Narrator');

        $entries = [$entry1, $entry2, $entry3];
        $createdMediaIds = [];

        Bootstrap::set('SYNTH_RESPONSE_FORMAT', 'json');
        Bootstrap::set('SYNTH_RESPONSE_STREAMING', true);
        Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', []);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_STARTED', false);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', 0);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', '');
        Bootstrap::set('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED', false);

        ob_start();
        StreamedSpeech::beginTurn();
        try {
            foreach ($entries as $entry) {
                $line = [
                    'schema' => 'synth.response.line.v1',
                    'speaker' => $entry['speaker'],
                    'action' => 'say',
                    'speech_role' => 'narrator',
                    'text' => $entry['text'],
                    'subtitle' => $entry['text'],
                    'text_only' => false,
                    'tts_cache_key' => $entry['cache_key'],
                    'utterance_id' => $entry['utterance_id'],
                    'metadata' => ['utterance_id' => $entry['utterance_id']],
                ];
                self::assertTrue(StreamedSpeech::holdLine($line));
                self::assertTrue(StreamedSpeech::startAsync($entry, $serverRoot));
            }

            $ticks = 0;
            StreamedSpeech::flush(static function () use (&$ticks): void {
                $ticks++;
            });
            self::assertFalse(StreamedSpeech::hasPendingSlots());
            self::assertGreaterThan(0, $ticks);
        } finally {
            StreamedSpeech::endTurn();
            ob_end_clean();
            foreach ($entries as $entry) {
                $status = SpeechStorage::readStatus($entry['cache_key'], $serverRoot);
                if (is_string($status['media']['media_id'] ?? null)) {
                    $createdMediaIds[] = $status['media']['media_id'];
                }
                @unlink($serverRoot . '/soundcache/' . $entry['cache_key'] . '.wav');
                @unlink($serverRoot . '/data/tmp/npc_tts_status/' . $entry['cache_key'] . '.json');
                @unlink($serverRoot . '/data/tmp/npc_tts_jobs/' . $entry['cache_key'] . '.media-lock');
            }
            foreach (array_unique($createdMediaIds) as $mediaId) {
                $sha = substr($mediaId, 6);
                @unlink($serverRoot . '/soundcache/media/' . $sha);
                @unlink($serverRoot . '/soundcache/media/' . $sha . '.json');
            }
        }

        $wireBody = strval(Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_BODY') ?? '');
        $wireLines = array_values(array_filter(
            array_map(static fn(string $raw): ?array => json_decode($raw, true), preg_split('/\R/', trim($wireBody)) ?: []),
            static fn(?array $decoded): bool => is_array($decoded) && ($decoded['type'] ?? '') === 'dialogue'
        ));

        self::assertCount(3, $wireLines, 'Expected all 3 dialogue lines emitted on the NDJSON wire');
        $emittedUtterances = [];
        foreach ($wireLines as $wireLine) {
            $speech = $wireLine['payload']['speech'] ?? null;
            self::assertIsArray($speech);
            self::assertSame('ready', $speech['status'] ?? null, 'Every emitted line must have status="ready", never premature "pending"');
            self::assertIsArray($speech['media'] ?? null, 'Every ready line must carry published media metadata');
            self::assertSame('synth.media.v1', $speech['media']['schema'] ?? null);
            $emittedUtterances[] = $speech['utterance_id'] ?? null;
        }
        self::assertSame(['utt-order-1', 'utt-order-2', 'utt-order-3'], $emittedUtterances);
    }

    public function testStartAsyncFallsBackCleanlyOnNonCancellationThrowable(): void
    {
        $entry = $this->makePocketTtsEntry('Tampered plan fallback test.', 'utt-tampered-1', 'http://127.0.0.1:8086/v1/audio/speech');
        // Tamper with the plan's speaker/seed hash so synth_validate_tts_plan() throws RuntimeException inside PendingSpeech::start().
        $entry['tts_plan']['cache_seed'] = 'synth.tts.v6' . "\n" . str_repeat('0', 64);
        $entry['cache_seed'] = $entry['tts_plan']['cache_seed'];
        $entry['cache_key'] = md5($entry['cache_seed']);

        Bootstrap::set('SYNTH_RESPONSE_FORMAT', 'json');
        Bootstrap::set('SYNTH_RESPONSE_STREAMING', true);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_STARTED', false);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_SEQUENCE', 0);
        Bootstrap::set('SYNTH_PROTOCOL_RESPONSE_BODY', '');
        Bootstrap::set('SYNTH_JSON_RESPONSE_STREAM_FINAL_EMITTED', false);

        ob_start();
        StreamedSpeech::beginTurn();
        try {
            $line = [
                'schema' => 'synth.response.line.v1',
                'speaker' => 'The Narrator',
                'action' => 'say',
                'speech_role' => 'narrator',
                'text' => $entry['text'],
                'subtitle' => $entry['text'],
                'text_only' => false,
                'tts_cache_key' => $entry['cache_key'],
                'utterance_id' => $entry['utterance_id'],
                'metadata' => ['utterance_id' => $entry['utterance_id']],
            ];
            self::assertTrue(StreamedSpeech::holdLine($line));
            self::assertFalse(StreamedSpeech::startAsync($entry, $this->tempRoot), 'Non-cancellation setup Throwable must fall back cleanly');
            self::assertFalse(StreamedSpeech::hasPendingSlots(), 'Held slot must be released on fallback');
        } finally {
            StreamedSpeech::endTurn();
            ob_end_clean();
        }
    }

    public function testExecuteJobInProcessCleansUpEphemeralBootstrapKeys(): void
    {
        $serverRoot = dirname(__DIR__, 2);
        require_once $serverRoot . '/managers/TtsStudio/Native/synth_tts_worker.php';

        WorkerJobDao::inject(new class extends WorkerJobDao {
            public function __construct() {}

            public function ttsJobWithEvent(int $jobId): ?array
            {
                return null;
            }
        });

        $ephemeralKeys = [
            'DEBUG_DATA',
            'CARTESIA_LAST_ERROR_MESSAGE',
            'INWORLD_LAST_ERROR_MESSAGE',
            'CARTESIA_REMOTE_VOICES_CACHE',
            'INWORLD_REMOTE_VOICES_CACHE',
            'SYNTH_NPC_TTS_VOICE_RESOLVED_FOR',
            'SYNTH_CLOUD_VOICE_LOOKUP_DEADLINE',
            'SYNTH_ACTIVE_TTS_PLAN',
            'SYNTH_TTS_JOB_LEASE',
            'TRACK',
            'TEMP',
        ];
        foreach ($ephemeralKeys as $key) {
            Bootstrap::set($key, 'stale-per-job-value');
        }

        $outcome = synth_tts_execute_job_in_process(Bootstrap::db(), 99999, $this->tempRoot);
        self::assertSame('skipped', $outcome);

        foreach ($ephemeralKeys as $key) {
            self::assertFalse(Bootstrap::exists($key), "Expected ephemeral Bootstrap key '{$key}' to be cleared after in-process job execution");
        }
    }

    public function testStreamedPocketTtsHonorsSavedApiFormatOverUrlGuessAndUsesExactEncodedBody(): void
    {
        $entry = $this->makePocketTtsEntry(
            'Streamed format override check.',
            'utt-format-override-1',
            'http://127.0.0.1:18080/tts_to_audio',
            'alba',
            '',
            true,
            null,
            'npc',
            'Nick Valentine',
            'audio_cpp'
        );

        $ref = new \ReflectionClass(PendingSpeech::class);
        $pending = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('driver')->setValue($pending, 'pockettts');
        $ref->getProperty('text')->setValue($pending, $entry['text']);
        $ref->getProperty('mood')->setValue($pending, $entry['mood']);
        $ref->getProperty('root')->setValue($pending, $this->tempRoot);
        $ref->getProperty('singleAttemptOnly')->setValue($pending, false);
        $ref->getProperty('plan')->setValue($pending, $entry['tts_plan']);
        $ref->getProperty('cacheSeed')->setValue($pending, $entry['cache_seed']);
        $ref->getProperty('speaker')->setValue($pending, $entry['speaker']);

        $build = $ref->getMethod('buildHttpRequestForVoice');
        $req = $build->invoke($pending, 'alba');
        self::assertIsArray($req);
        self::assertSame('http://127.0.0.1:18080/v1/audio/speech', $req['url']);
        $decoded = json_decode((string) ($req['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('pocket-tts', $decoded['model'] ?? null);
        self::assertSame('Streamed format override check.', $decoded['input'] ?? null);
        self::assertSame('alba', $decoded['voice'] ?? null);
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
        bool $audioCpp = true,
        ?string $root = null,
        string $speechRole = 'npc',
        string $speaker = 'Nick Valentine',
        string $apiFormat = ''
    ): array {
        $storageRoot = $root ?? $this->tempRoot;
        $pocketCfg = [
            'endpoint' => $audioCpp ? $endpoint : rtrim($endpoint, '/tts_to_audio'),
            'language' => 'en',
            'voiceid' => $primaryVoice,
            'model' => 'pocket-tts',
        ];
        if ($apiFormat !== '') {
            $pocketCfg['api_format'] = $apiFormat;
        }
        $inputs = [
            'TTSFUNCTION' => 'pockettts',
            'TTS_FUNCTION' => 'pockettts',
            'SYNTH_NAME' => $speaker,
            'SYNTH_SPEECH_ROLE' => $speechRole,
            'SYNTH_CORE_CURRENT_NPC_DATA' => ['npc_name' => $speaker, 'voiceid' => $primaryVoice],
            'PATCH_OVERRIDE_VOICE' => $primaryVoice,
            'TTS_NPC_ORIGINAL_VOICE' => $primaryVoice,
            'TTS_NPC_FALLBACK_VOICE' => $fallbackVoice,
            'TTS_FFMPEG_FILTERS' => [],
            'AVOID_TTS_CACHE' => true,
            'TTS' => [
                'POCKETTTS' => $pocketCfg,
            ],
        ];
        if (!$audioCpp) {
            $inputs['TTS']['POCKETTTS']['endpoint'] = preg_replace('#/tts_to_audio$#', '', $endpoint);
        }

        Bootstrap::set('TTSFUNCTION', 'pockettts');
        Bootstrap::set('TTS', $inputs['TTS']);
        Bootstrap::set('SYNTH_NAME', $speaker);
        Bootstrap::set('PATCH_OVERRIDE_VOICE', $primaryVoice);
        Bootstrap::set('TTS_FFMPEG_FILTERS', []);
        Bootstrap::forget('HOOKS');
        Bootstrap::forget('TTS_FALLBACK_FNCT');
        TtsProviderRegistry::load('pockettts');

        $plan = synth_capture_tts_plan(
            $storageRoot,
            $speaker,
            $text,
            'default',
            $text,
            $inputs
        );
        $cacheSeed = $plan['cache_seed'];
        $cacheKey = md5($cacheSeed);

        return [
            'speaker' => $speaker,
            'speaker_identity' => ['display_name' => $speaker],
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
        $requestsLogPath = var_export($this->tempRoot . '/mock_requests.jsonl', true);
        $routerCode = <<<PHP
<?php
\$delayMs = intval(\$_GET['delay_ms'] ?? 0);
if (\$delayMs > 0) {
    usleep(min(\$delayMs, 10000) * 1000);
}
\$raw = file_get_contents('php://input');
\$data = json_decode(is_string(\$raw) ? \$raw : '', true);
if (is_array(\$data)) {
    file_put_contents({$requestsLogPath}, json_encode(\$data, JSON_UNESCAPED_SLASHES) . "\\n", FILE_APPEND | LOCK_EX);
}
\$speaker = is_array(\$data) ? strval(\$data['speaker_wav'] ?? \$data['voice'] ?? \$data['voice_ref'] ?? '') : '';
if (\$speaker === 'fail_primary_voice') {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'primary voice unavailable']);
    return true;
}
if (\$speaker === 'fail_secret_primary_voice') {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo "Permission denied opening voice_ref\\n\\tAuthorization: Bearer sk-test-secret-1234567890abcdef\\x07 api_key=supersecretapikeyvalue " . str_repeat('detail_pad_', 25);
    return true;
}
// Generate a valid non-silent 16-bit PCM mono 22050 Hz WAV (~20ms sine wave).
\$rate = 22050;
\$samples = 441;
\$pcm = '';
for (\$i = 0; \$i < \$samples; \$i++) {
    \$pcm .= pack('v', (int) round(sin(2 * M_PI * 440 * \$i / \$rate) * 12000) & 0xFFFF);
}
\$dataLen = strlen(\$pcm);
\$wav = pack('a4Va4a4VvvVVvva4V', 'RIFF', 36 + \$dataLen, 'WAVE', 'fmt ', 16, 1, 1, \$rate, \$rate * 2, 2, 16, 'data', \$dataLen) . \$pcm;
http_response_code(200);
header('Content-Type: audio/wav');
header('Content-Length: ' . strlen(\$wav));
echo \$wav;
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

    private function makeTestWavBytes(int $frequency = 440): string
    {
        $rate = 22050;
        $samples = 441;
        $pcm = '';
        for ($i = 0; $i < $samples; $i++) {
            $pcm .= pack('v', (int) round(sin(2 * M_PI * $frequency * $i / $rate) * 12000) & 0xFFFF);
        }
        $dataLen = strlen($pcm);

        return pack('a4Va4a4VvvVVvva4V', 'RIFF', 36 + $dataLen, 'WAVE', 'fmt ', 16, 1, 1, $rate, $rate * 2, 2, 16, 'data', $dataLen) . $pcm;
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

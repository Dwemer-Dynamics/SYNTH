<?php

declare(strict_types=1);

namespace Synth\Tests\TtsStudio;

use PHPUnit\Framework\TestCase;

final class VoiceCloneSnapshotPermissionsTest extends TestCase
{
    private string $tempRoot = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $serverRoot = dirname(__DIR__, 2);
        require_once $serverRoot . '/drivers/tts/Native/media_store.php';
        require_once $serverRoot . '/managers/TtsStudio/Native/voice_clone_resolver.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempRoot = rtrim(sys_get_temp_dir(), '/\\') . '/synth-voice-perms-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempRoot, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->tempRoot !== '' && is_dir($this->tempRoot)) {
            $this->removeDirectory($this->tempRoot);
        }
        parent::tearDown();
    }

    public function testFreshSnapshotGetsGroupReadablePermissionsUnderApacheUmask0077(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $sample = $this->tempRoot . '/source_sample.wav';
        $wavBytes = $this->makeAudibleWavBytes();
        file_put_contents($sample, $wavBytes);
        $expectedHash = hash('sha256', $wavBytes);

        $previousUmask = umask(0077);
        try {
            $snapshot = synth_voice_clone_snapshot($sample, $this->tempRoot);
        } finally {
            umask($previousUmask);
        }

        self::assertIsArray($snapshot);
        self::assertSame($expectedHash, $snapshot['sha256']);
        self::assertFileExists($snapshot['path']);

        clearstatcache();
        $dataPerms = fileperms($this->tempRoot . '/data');
        $tmpPerms = fileperms($this->tempRoot . '/data/tmp');
        $uploadsPerms = fileperms($this->tempRoot . '/data/tmp/voice_uploads');
        $snapshotPerms = fileperms($snapshot['path']);

        self::assertIsInt($dataPerms);
        self::assertIsInt($tmpPerms);
        self::assertIsInt($uploadsPerms);
        self::assertIsInt($snapshotPerms);

        self::assertSame(0750, $dataPerms & 0777, 'Fresh data/ dir should be group-traversable (0750) under umask 0077');
        self::assertSame(0750, $tmpPerms & 0777, 'data/tmp dir must be 0750 under umask 0077');
        self::assertSame(0750, $uploadsPerms & 0777, 'data/tmp/voice_uploads dir must be 0750 under umask 0077');
        self::assertSame(0640, $snapshotPerms & 0777, 'Voice clone snapshot WAV must be 0640 under umask 0077');
    }

    public function testPreExisting0600SnapshotAnd0700DirectoriesAreHealedUnderUmask0077(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $sample = $this->tempRoot . '/existing_sample.wav';
        $wavBytes = $this->makeAudibleWavBytes(520);
        file_put_contents($sample, $wavBytes);
        $expectedHash = hash('sha256', $wavBytes);

        $tmpDir = $this->tempRoot . '/data/tmp';
        $uploadsDir = $tmpDir . '/voice_uploads';
        mkdir($uploadsDir, 0700, true);
        chmod($this->tempRoot . '/data', 0755);
        chmod($tmpDir, 0700);
        chmod($uploadsDir, 0700);

        $staleSnapshot = $uploadsDir . '/' . $expectedHash . '.wav';
        file_put_contents($staleSnapshot, $wavBytes);
        chmod($staleSnapshot, 0600);

        clearstatcache();
        self::assertSame(0700, fileperms($tmpDir) & 0777);
        self::assertSame(0700, fileperms($uploadsDir) & 0777);
        self::assertSame(0600, fileperms($staleSnapshot) & 0777);

        $previousUmask = umask(0077);
        try {
            $snapshot = synth_voice_clone_snapshot($sample, $this->tempRoot);
        } finally {
            umask($previousUmask);
        }

        self::assertIsArray($snapshot);
        self::assertSame($expectedHash, $snapshot['sha256']);
        self::assertSame(realpath($staleSnapshot), $snapshot['path']);

        clearstatcache();
        self::assertSame(0755, fileperms($this->tempRoot . '/data') & 0777, 'Existing 0755 data/ permissions should be preserved');
        self::assertSame(0750, fileperms($tmpDir) & 0777, 'Stale 0700 data/tmp must be healed to 0750');
        self::assertSame(0750, fileperms($uploadsDir) & 0777, 'Stale 0700 data/tmp/voice_uploads must be healed to 0750');
        self::assertSame(0640, fileperms($staleSnapshot) & 0777, 'Stale 0600 snapshot WAV must be healed to 0640');
    }

    public function testMediaPublishFileEnforcesAndHealsExplicitModeUnderUmask0077(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        $wavBytes = $this->makeAudibleWavBytes(660);
        $target = $this->tempRoot . '/explicit.wav';
        $defaultTarget = $this->tempRoot . '/default.wav';

        $previousUmask = umask(0077);
        try {
            synth_media_publish_file($target, $wavBytes, 0640);
            clearstatcache();
            self::assertSame(0640, fileperms($target) & 0777);

            chmod($target, 0600);
            clearstatcache();
            self::assertSame(0600, fileperms($target) & 0777);

            synth_media_publish_file($target, $wavBytes, 0640);
            clearstatcache();
            self::assertSame(0640, fileperms($target) & 0777);

            synth_media_publish_file($defaultTarget, $wavBytes);
            self::assertSame($wavBytes, file_get_contents($defaultTarget));
        } finally {
            umask($previousUmask);
        }
    }

    public function testMediaStoreVoiceManifestAndJobInputPathEnforceExpectedModesAndEuidIsolation(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file mode assertions require Linux/WSL.');
        }

        require_once dirname(__DIR__, 2) . '/managers/TtsStudio/Native/synth_tts_jobs.php';

        $wavBytes = $this->makeAudibleWavBytes(480);
        $previousUmask = umask(0077);
        try {
            $published = synth_media_publish_bytes($this->tempRoot, $wavBytes, 'audio/wav');
            clearstatcache();
            self::assertSame(0750, fileperms($this->tempRoot . '/soundcache/media') & 0777);
            self::assertSame(0640, fileperms($published['path']) & 0777);
            self::assertSame(0640, fileperms($published['path'] . '.json') & 0777);

            $voiceDir = $this->tempRoot . '/data/voices';
            $manifest = new \Synth\Managers\TtsStudio\VoiceTypeManifest($voiceDir);
            $manifest->record(['maleadult01', 'femaleadult01'], 0, 'hash-test-1');
            clearstatcache();
            self::assertSame(02770, fileperms($voiceDir) & 02777);
            self::assertSame(0660, fileperms($manifest->manifestPath()) & 0777);
            self::assertSame(0660, fileperms($voiceDir . '/' . \Synth\Managers\TtsStudio\VoiceTypeManifest::LOCK_FILE) & 0777);

            $jobPath = synth_tts_job_input_path($this->tempRoot, str_repeat('a', 32), true);
            $expectedSuffix = function_exists('posix_geteuid') ? '-' . posix_geteuid() : '';
            self::assertStringContainsString($expectedSuffix . '/', $jobPath);
            @rmdir(dirname($jobPath));
        } finally {
            umask($previousUmask);
        }
    }

    public function testPocketTtsPerConnectorModeEnvelopeBudgetAndExplicitSampleErrors(): void
    {
        \Synth\Drivers\Tts\TtsProviderRegistry::load('pockettts');

        $prevTts = \Synth\Bootstrap::config('TTS');
        try {
            // Process-level api_format must not override explicit per-connector endpoint checks.
            \Synth\Bootstrap::set('TTS', ['POCKETTTS' => ['api_format' => 'legacy', 'endpoint' => 'http://127.0.0.1:8024']]);
            self::assertTrue(pockettts_is_audio_cpp('http://127.0.0.1:8086'));
            self::assertFalse(pockettts_is_audio_cpp('http://127.0.0.1:8086', 'legacy'));
            self::assertTrue(pockettts_is_audio_cpp('http://127.0.0.1:8024', 'audio_cpp'));

            // Invalid explicit sample must throw rather than silently falling back.
            $badWav = $this->tempRoot . '/corrupt.wav';
            file_put_contents($badWav, 'not-a-wave-file');
            try {
                pockettts_sample_voice_ref($badWav, 'http://127.0.0.1:8086', [], 'corrupt');
                self::fail('Expected invalid WAV sample to throw.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('not a valid WAV file', $error->getMessage());
            }

            // Remote inline sample must budget the encoded JSON envelope (1 MiB minus envelope * 3/4).
            $validWav = $this->tempRoot . '/valid.wav';
            file_put_contents($validWav, $this->makeAudibleWavBytes(440));
            $hugeBody = ['model' => 'pocket-tts', 'input' => str_repeat('x', 1048500), 'language' => 'en', 'response_format' => 'wav'];
            try {
                pockettts_sample_voice_ref($validWav, 'http://10.0.0.5:8086', $hugeBody, 'valid');
                self::fail('Expected sample exceeding envelope budget to throw.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('too long for the remote audio.cpp request limit', $error->getMessage());
            }

            // Route suffix stripping works regardless of which known suffix is present on the configured endpoint.
            $audioCppReq = pockettts_build_request('http://127.0.0.1:8086/tts_to_audio', 'Hello.', 'alba', 'en', 'audio_cpp');
            self::assertSame('http://127.0.0.1:8086/v1/audio/speech', $audioCppReq['url']);
            self::assertIsString($audioCppReq['body'] ?? null);

            $legacyReq = pockettts_build_request('http://127.0.0.1:8086/v1/audio/speech', 'Hello.', 'alba', 'en', 'legacy');
            self::assertSame('http://127.0.0.1:8086/tts_to_audio', $legacyReq['url']);
            self::assertIsString($legacyReq['body'] ?? null);

            // Schema-shaped entries are stripped while existing scalar connector metadata values (including voicelogic) stay intact.
            $connector = new \Synth\Core\DbManager\Connectors\TTSConnector();
            $cleaned = $connector->repairSchemaSeedMetadata('pockettts', [
                'endpoint' => ['type' => 'url', 'description' => 'schema'],
                'language' => 'fr',
                'voicelogic' => 'custom_logic',
                'custom_scalar' => 'keep-me',
            ]);
            self::assertArrayNotHasKey('endpoint', $cleaned);
            self::assertSame('fr', $cleaned['language']);
            self::assertSame('custom_logic', $cleaned['voicelogic']);
            self::assertSame('keep-me', $cleaned['custom_scalar']);
            self::assertSame('maleadult02', $cleaned['fallback_male']);
            self::assertSame('femaleadult02', $cleaned['fallback_female']);

            // TranscriptGuard reads conf_schema.json defaults when unset while honoring an explicit saved false.
            $prevFiller = \Synth\Bootstrap::config('SPEECH_FILLER_FILTER');
            $prevEcho = \Synth\Bootstrap::config('SPEECH_ECHO_GUARD');
            try {
                \Synth\Bootstrap::forget('SPEECH_FILLER_FILTER');
                \Synth\Bootstrap::forget('SPEECH_ECHO_GUARD');
                self::assertTrue(\Synth\Drivers\Stt\TranscriptGuard::drops('...', null, ''));

                \Synth\Bootstrap::set('SPEECH_FILLER_FILTER', false);
                \Synth\Bootstrap::set('SPEECH_ECHO_GUARD', false);
                self::assertFalse(\Synth\Drivers\Stt\TranscriptGuard::drops('...', null, ''));
            } finally {
                if ($prevFiller === null) {
                    \Synth\Bootstrap::forget('SPEECH_FILLER_FILTER');
                } else {
                    \Synth\Bootstrap::set('SPEECH_FILLER_FILTER', $prevFiller);
                }
                if ($prevEcho === null) {
                    \Synth\Bootstrap::forget('SPEECH_ECHO_GUARD');
                } else {
                    \Synth\Bootstrap::set('SPEECH_ECHO_GUARD', $prevEcho);
                }
            }
        } finally {
            if ($prevTts === null) {
                \Synth\Bootstrap::forget('TTS');
            } else {
                \Synth\Bootstrap::set('TTS', $prevTts);
            }
        }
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

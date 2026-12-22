<?php

declare(strict_types=1);

namespace Synth\Tests\Music;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Synth\Managers\Music\MusicKeyResolver;
use Synth\Managers\Music\MusicProvider;
use ZipArchive;

final class MusicProviderTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/synth-music-provider-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
        MusicKeyResolver::setRowsProvider(null);
        MusicProvider::resetTestSeams();
    }

    protected function tearDown(): void
    {
        MusicKeyResolver::setRowsProvider(null);
        MusicProvider::resetTestSeams();
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    /** Build a valid non-silent 24 kHz mono 16-bit PCM WAV of $seconds duration. */
    public static function makeToneWav(float $seconds = 4.0): string
    {
        $samples = (int) round(24000 * $seconds);
        $pcm = '';
        for ($i = 0; $i < $samples; ++$i) {
            $sample = (int) round(12000 * sin(2 * M_PI * 440.0 * $i / 24000.0));
            $pcm .= pack('v', $sample & 0xFFFF);
        }
        $size = strlen($pcm);

        return 'RIFF' . pack('V', 36 + $size) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', $size) . $pcm;
    }

    public function testKeyResolverRulesAndFailClosedAmbiguity(): void
    {
        // ACE-Step NEVER looks up a key even if the rows provider throws.
        MusicKeyResolver::setRowsProvider(static function (): array {
            throw new RuntimeException('Key store must not be queried for ACE-Step.');
        });
        self::assertSame('', MusicKeyResolver::resolve('ace'));
        self::assertSame('No key needed', MusicKeyResolver::keyStatus(['driver' => 'ace', 'conversion' => 'off']));

        // Shared provider matching + custom_openai origin pinning + local fallback.
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'ElevenLabs', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'el_shared'],
            ['store' => 'shared', 'label' => 'Suno Custom', 'provider' => 'custom_openai', 'origin' => 'https://apibox.erweima.ai', 'secret' => 'suno_custom'],
            ['store' => 'shared', 'label' => 'Wrong Custom', 'provider' => 'custom_openai', 'origin' => 'https://evil.example:443', 'secret' => 'evil_key'],
            ['store' => 'local', 'label' => 'fal.ai', 'provider' => '', 'origin' => '', 'secret' => 'fal_local'],
        ]);

        self::assertSame('el_shared', MusicKeyResolver::resolve('eleven'));
        self::assertSame('suno_custom', MusicKeyResolver::resolve('suno'));
        self::assertSame('fal_local', MusicKeyResolver::resolve('minimax'));
        self::assertSame('Global key linked', MusicKeyResolver::keyStatus(['driver' => 'eleven', 'conversion' => 'off']));
        self::assertSame('Global key linked', MusicKeyResolver::keyStatus(['driver' => 'suno', 'conversion' => 'eleven']));
        self::assertSame('No key needed', MusicKeyResolver::keyStatus(['driver' => 'ace', 'conversion' => 'eleven']));

        // Ambiguous (>1) keys fail closed.
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'E1', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'el_1'],
            ['store' => 'shared', 'label' => 'E2', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'el_2'],
        ]);
        self::assertSame('No key saved', MusicKeyResolver::keyStatus(['driver' => 'eleven', 'conversion' => 'off']));
        self::assertSame('Check ElevenLabs key', MusicKeyResolver::keyStatus(['driver' => 'ace', 'conversion' => 'eleven']));
        $this->expectException(RuntimeException::class);
        MusicKeyResolver::resolve('eleven');
    }

    public function testAllFourProvidersOfflineGeneration(): void
    {
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'ElevenLabs', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'k_el'],
            ['store' => 'shared', 'label' => 'Suno', 'provider' => 'sunoapi', 'origin' => 'https://apibox.erweima.ai:443', 'secret' => 'k_suno'],
            ['store' => 'shared', 'label' => 'fal', 'provider' => 'fal', 'origin' => 'https://fal.run:443', 'secret' => 'k_fal'],
        ]);

        $noSleep = static function (int $s): void {};
        $publicDns = static fn (string $host): string => '93.184.216.34';
        $neverCancel = static fn (): bool => false;

        // 1. ElevenLabs
        $elCalls = [];
        $el = new MusicProvider('eleven', '', $neverCancel, '', null, static function (string $url, ?array $body, array $headers) use (&$elCalls): string {
            $elCalls[] = [$url, $body, $headers];
            return 'FAKE_MP3_ELEVEN';
        }, null, $publicDns, $noSleep);
        self::assertSame('FAKE_MP3_ELEVEN', $el->generate("Line1\nLine2\nLine3\nLine4", ['model' => 'music_v2_5', 'duration' => 30, 'style' => 'jazz lounge']));
        self::assertStringContainsString('api.elevenlabs.io/v1/music', $elCalls[0][0]);
        self::assertContains('xi-api-key: k_el', $elCalls[0][2]);
        self::assertSame(30000, $elCalls[0][1]['composition_plan']['chunks'][0]['duration_ms']);

        // 2. Suno (submit -> PENDING -> SUCCESS -> pinned HTTPS download with zero API headers)
        $sunoCalls = [];
        $sunoStep = 0;
        $suno = new MusicProvider('suno', '', $neverCancel, '', null, static function (string $url, ?array $body, array $headers, array $resolve) use (&$sunoCalls, &$sunoStep): string {
            $sunoCalls[] = [$url, $body, $headers, $resolve];
            ++$sunoStep;
            if ($sunoStep === 1) {
                return json_encode(['data' => ['taskId' => 'task-42']], JSON_THROW_ON_ERROR);
            }
            if ($sunoStep === 2) {
                return json_encode(['data' => ['status' => 'PENDING']], JSON_THROW_ON_ERROR);
            }
            if ($sunoStep === 3) {
                return json_encode(['data' => ['status' => 'SUCCESS', 'response' => ['sunoData' => [['audio_url' => 'https://cdn.example.org/song.mp3']]]]], JSON_THROW_ON_ERROR);
            }
            return 'FAKE_MP3_SUNO';
        }, null, $publicDns, $noSleep);
        self::assertSame('FAKE_MP3_SUNO', $suno->generate("A\nB\nC\nD", ['model' => 'V6', 'duration' => 30, 'style' => 'wasteland blues']));
        self::assertCount(4, $sunoCalls);
        self::assertContains('Authorization: Bearer k_suno', $sunoCalls[0][2]);
        self::assertSame([], $sunoCalls[3][2], 'Media download must never forward API headers.');
        self::assertSame(['cdn.example.org:443:93.184.216.34'], $sunoCalls[3][3]);

        // 3. MiniMax via fal.ai
        $mmCalls = [];
        $mm = new MusicProvider('minimax', '', $neverCancel, '', null, static function (string $url, ?array $body, array $headers, array $resolve) use (&$mmCalls): string {
            $mmCalls[] = [$url, $body, $headers, $resolve];
            if (count($mmCalls) === 1) {
                return json_encode(['audio' => ['url' => 'https://media.fal.example/out.mp3']], JSON_THROW_ON_ERROR);
            }
            return 'FAKE_MP3_MINIMAX';
        }, null, $publicDns, $noSleep);
        self::assertSame('FAKE_MP3_MINIMAX', $mm->generate("A\nB\nC\nD", ['model' => 'v2.6', 'duration' => null, 'style' => 'folk']));
        self::assertContains('Authorization: Key k_fal', $mmCalls[0][2]);
        self::assertSame([], $mmCalls[1][2]);
        self::assertSame(['media.fal.example:443:93.184.216.34'], $mmCalls[1][3]);

        // 4. ACE-Step (zero API headers at every step)
        $aceCalls = [];
        $aceStep = 0;
        $ace = new MusicProvider('ace', 'http://127.0.0.1:8026', $neverCancel, '', null, static function (string $url, ?array $body, array $headers) use (&$aceCalls, &$aceStep): string {
            $aceCalls[] = [$url, $body, $headers];
            ++$aceStep;
            if ($aceStep === 1) {
                return json_encode(['data' => ['task_id' => 'ace-9']], JSON_THROW_ON_ERROR);
            }
            if ($aceStep === 2) {
                return json_encode(['data' => [['status' => 0]]], JSON_THROW_ON_ERROR);
            }
            if ($aceStep === 3) {
                return json_encode(['data' => [['status' => 1, 'result' => json_encode([['file' => '/v1/audio?path=track.mp3']])]]], JSON_THROW_ON_ERROR);
            }
            return 'FAKE_MP3_ACE';
        }, null, $publicDns, $noSleep);
        self::assertSame('FAKE_MP3_ACE', $ace->generate("A\nB\nC\nD", ['model' => 'server-default', 'duration' => 30, 'style' => 'acoustic']));
        self::assertCount(4, $aceCalls);
        foreach ($aceCalls as $call) {
            self::assertSame([], $call[2], 'ACE-Step must never send auth headers.');
        }
    }

    public function testSsrfDownloadRejectsPrivateIpsAndNonHttps(): void
    {
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'fal', 'provider' => 'fal', 'origin' => 'https://fal.run:443', 'secret' => 'k_fal'],
        ]);

        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '192.168.1.10'] as $privateIp) {
            $provider = new MusicProvider('minimax', '', static fn (): bool => false, '', null, static function () : string {
                return json_encode(['audio' => ['url' => 'https://internal.example/song.mp3']], JSON_THROW_ON_ERROR);
            }, null, static fn (string $host): string => $privateIp);
            try {
                $provider->generate("A\nB\nC\nD", ['model' => 'v2.6', 'duration' => null, 'style' => 'jazz']);
                self::fail("Private IP {$privateIp} must be refused.");
            } catch (RuntimeException $e) {
                self::assertSame('Invalid music host.', $e->getMessage());
            }
        }

        // Plain HTTP download link rejected.
        $httpProvider = new MusicProvider('minimax', '', static fn (): bool => false, '', null, static function (): string {
            return json_encode(['audio' => ['url' => 'http://cdn.example.org/song.mp3']], JSON_THROW_ON_ERROR);
        }, null, static fn (string $host): string => '93.184.216.34');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid music link.');
        $httpProvider->generate("A\nB\nC\nD", ['model' => 'v2.6', 'duration' => null, 'style' => 'jazz']);
    }

    public function testElevenLabsTwoStemConversionHappyPathAndFailClosed(): void
    {
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'ElevenLabs', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'k_el'],
        ]);

        $originalWav = self::makeToneWav(4.0);
        $originalDataBytes = strlen($originalWav) - 44;
        $remixedWav = self::makeToneWav(4.2); // within 48,000 bytes (1s) delta

        // Build a real in-memory 2-stem ZIP archive.
        $zipFile = $this->tempDir . '/stems.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('stems/vocals.mp3', 'VOCAL_STEM_BYTES');
        $zip->addFromString('stems/instrumental.mp3', 'INST_STEM_BYTES');
        $zip->close();
        $zipBytes = (string) file_get_contents($zipFile);

        $mixPath = $this->tempDir . '/mix.wav';
        file_put_contents($mixPath, $originalWav);

        $seenUrls = [];
        $provider = new MusicProvider(
            'ace',
            'http://127.0.0.1:8026',
            static fn (): bool => false,
            'voice_magnolia_01',
            null,
            static function (string $url, ?array $body, array $headers) use (&$seenUrls, $zipBytes): string {
                $seenUrls[] = [$url, $body, $headers];
                if (str_contains($url, 'stem-separation')) {
                    return $zipBytes;
                }
                if (str_contains($url, 'voice-changer/voice_magnolia_01')) {
                    self::assertSame('eleven_voice_changer_v2', $body['model_id'] ?? null);
                    self::assertSame('singing', $body['voice_changer_mode'] ?? null);
                    return 'CONVERTED_SINGER_MP3';
                }
                throw new RuntimeException('Unexpected URL: ' . $url);
            },
            static function (array $args) use ($remixedWav): int {
                $out = end($args);
                file_put_contents($out, $remixedWav);
                return 0;
            }
        );

        $provider->convertSinging($mixPath, $this->tempDir, $originalDataBytes);
        self::assertCount(2, $seenUrls);
        self::assertSame($remixedWav, file_get_contents($mixPath), 'Converted mix must replace original WAV.');

        // Fail-closed: Voice Changer failure MUST throw AND unlink unconverted mix!
        $failMix = $this->tempDir . '/fail-mix.wav';
        file_put_contents($failMix, $originalWav);
        $failing = new MusicProvider(
            'ace',
            'http://127.0.0.1:8026',
            static fn (): bool => false,
            'voice_magnolia_01',
            null,
            static function (string $url) use ($zipBytes): string {
                if (str_contains($url, 'stem-separation')) {
                    return $zipBytes;
                }
                throw new RuntimeException('Voice changer unavailable.');
            }
        );
        try {
            $failing->convertSinging($failMix, $this->tempDir, $originalDataBytes);
            self::fail('Failed conversion must throw fail-closed.');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($failMix, 'Original unconverted mix must be removed on conversion failure.');
        }

        // Fail-closed: Duration delta > 48,000 bytes (>1s) must be rejected and remove mix.
        $deltaMix = $this->tempDir . '/delta-mix.wav';
        file_put_contents($deltaMix, $originalWav);
        $tooLongWav = self::makeToneWav(6.5);
        $deltaProvider = new MusicProvider(
            'ace',
            'http://127.0.0.1:8026',
            static fn (): bool => false,
            'voice_magnolia_01',
            null,
            static fn (string $url): string => str_contains($url, 'stem-separation') ? $zipBytes : 'SINGER_MP3',
            static function (array $args) use ($tooLongWav): int {
                file_put_contents(end($args), $tooLongWav);
                return 0;
            }
        );
        try {
            $deltaProvider->convertSinging($deltaMix, $this->tempDir, $originalDataBytes);
            self::fail('Remixed audio exceeding 1s delta must fail closed.');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid singing mix.', $e->getMessage());
            self::assertFileDoesNotExist($deltaMix);
        }
    }

    public function testCloneAuthorisedWavEnforcesCliAndValidWav(): void
    {
        MusicKeyResolver::setRowsProvider(static fn (): array => [
            ['store' => 'shared', 'label' => 'ElevenLabs', 'provider' => 'elevenlabs', 'origin' => 'https://api.elevenlabs.io:443', 'secret' => 'k_el'],
        ]);

        $wavPath = $this->tempDir . '/sample.wav';
        file_put_contents($wavPath, self::makeToneWav(3.5));

        // Non-CLI SAPI refused.
        $web = new MusicProvider('eleven', '', static fn (): bool => false, '', null, static fn (): string => '{}', null, null, null, 180.0, 'fpm-fcgi');
        try {
            $web->cloneAuthorisedWav('Magnolia', $wavPath);
            self::fail('cloneAuthorisedWav must refuse non-CLI SAPI.');
        } catch (RuntimeException $e) {
            self::assertSame('Invalid voice sample.', $e->getMessage());
        }

        // CLI SAPI succeeds and returns voice_id.
        $cli = new MusicProvider('eleven', '', static fn (): bool => false, '', null, static fn (): string => json_encode([
            'voice_id' => 'voice_cloned_99',
            'requires_verification' => false,
        ], JSON_THROW_ON_ERROR), null, null, null, 180.0, 'cli');
        $result = $cli->cloneAuthorisedWav('Magnolia', $wavPath);
        self::assertSame('voice_cloned_99', $result['voice_id']);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

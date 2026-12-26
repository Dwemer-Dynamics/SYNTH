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

<?php

declare(strict_types=1);

namespace Synth\Tests\Lib;

use PHPUnit\Framework\TestCase;
use Synth\Lib\ServerBuild;

final class ServerBuildTest extends TestCase
{
    public function testReleaseConstantsAndVersionFilesMatch(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertSame('1.0.0', ServerBuild::PRODUCT_VERSION);
        $this->assertSame('2026-12-24', ServerBuild::RELEASE_DATE);
        $this->assertSame('2026122401', ServerBuild::BUILD);
        $this->assertSame('1.0.0', ServerBuild::version($root));
        $this->assertSame('2026122401', ServerBuild::build($root));
    }

    public function testVersionAndBuildFallBackWhenFilesAreMissing(): void
    {
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth-missing-version-' . bin2hex(random_bytes(6));

        $this->assertSame('1.0.0', ServerBuild::version($missing));
        $this->assertSame('2026122401', ServerBuild::build($missing));
    }

    public function testFormatPluginVersionNormalizesFourPartVersions(): void
    {
        $this->assertSame('N/A', ServerBuild::formatPluginVersion(null));
        $this->assertSame('N/A', ServerBuild::formatPluginVersion(''));
        $this->assertSame('N/A', ServerBuild::formatPluginVersion('   '));
        $this->assertSame('1.0.0', ServerBuild::formatPluginVersion('1.0.0'));
        $this->assertSame('1.0.0', ServerBuild::formatPluginVersion('1.0.0.0'));
        $this->assertSame('1.0.0.2', ServerBuild::formatPluginVersion('1.0.0.2'));
    }

    public function testServerVersionEndpointReportsReleaseVersion(): void
    {
        $script = dirname(__DIR__, 2) . '/ui/tools/server_version.php';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $child = proc_open(
            [PHP_BINARY, $script],
            [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']],
            $pipes
        );
        $this->assertIsResource($child);
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $exit = proc_close($child);

        $this->assertSame(0, $exit);
        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['serverVersion' => '1.0.0'], $decoded);
    }

    public function testHealthLiveEndpointReportsReleaseVersion(): void
    {
        $health = dirname(__DIR__, 2) . '/health.php';
        $code = '$_GET=["check"=>"live"]; require ' . var_export($health, true) . ';';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $child = proc_open(
            [PHP_BINARY, '-r', $code],
            [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']],
            $pipes
        );
        $this->assertIsResource($child);
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $exit = proc_close($child);

        $this->assertSame(0, $exit);
        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ok', $decoded['status']);
        $this->assertSame('1.0.0', $decoded['version']);
    }
}

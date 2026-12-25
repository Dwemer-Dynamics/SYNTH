<?php

declare(strict_types=1);

namespace Synth\Tests\ConfigManager;

use PHPUnit\Framework\TestCase;
use Synth\Bootstrap;

final class BootstrapConfigFileTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/synth-cfg-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/conf', 0755, true);
        mkdir($this->tmpDir . '/config', 0755, true);
        file_put_contents(
            $this->tmpDir . '/conf/conf.sample.php',
            "<?php\n\$SYNTH_DB_NAME='synth';\n\$SYNTH_DB_USER='dwemer';\n\$SYNTH_DB_PASSWORD='dwemer';\n\$FEATURES=['MISC'=>['A'=>true]];\n"
        );
    }

    protected function tearDown(): void
    {
        foreach ([$this->tmpDir . '/conf/conf.php', $this->tmpDir . '/conf/conf.sample.php', $this->tmpDir . '/config/config.inc.php'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir($this->tmpDir . '/conf');
        @rmdir($this->tmpDir . '/config');
        @rmdir($this->tmpDir);
    }

    public function testReadConfigurationAppliesConfigIncPhpWithoutLegacyConfPhp(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/config.inc.php',
            "<?php\nreturn ['database' => 'synth_fresh', 'username' => 'synth_role', 'password' => 'secret123', 'port' => 5439];\n"
        );

        $config = Bootstrap::readConfiguration($this->tmpDir);
        self::assertSame('synth_fresh', $config['SYNTH_DB_NAME'] ?? null);
        self::assertSame('synth_role', $config['SYNTH_DB_USER'] ?? null);
        self::assertSame('secret123', $config['SYNTH_DB_PASSWORD'] ?? null);
        self::assertSame('5439', $config['SYNTH_DB_PORT'] ?? null);
        self::assertTrue($config['FEATURES']['MISC']['A'] ?? false);
    }

    public function testLegacyConfPhpPreservesSampleArraysAndOverridesWhenPresent(): void
    {
        file_put_contents(
            $this->tmpDir . '/config/config.inc.php',
            "<?php\nreturn ['database' => 'synth_fresh'];\n"
        );
        file_put_contents(
            $this->tmpDir . '/conf/conf.php',
            "<?php\n\$SYNTH_DB_NAME='synth_legacy';\n\$FEATURES['MISC']['B']=true;\n"
        );

        $config = Bootstrap::readConfiguration($this->tmpDir);
        self::assertSame('synth_legacy', $config['SYNTH_DB_NAME'] ?? null);
        self::assertTrue($config['FEATURES']['MISC']['A'] ?? false);
        self::assertTrue($config['FEATURES']['MISC']['B'] ?? false);
    }
}

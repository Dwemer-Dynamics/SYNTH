<?php

declare(strict_types=1);

namespace Synth\Tests\ServerStatus;

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\ConfigManager;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';
require_once dirname(__DIR__, 2) . '/managers/ServerStatus/Native/automatic_backup.php';

/**
 * P1-3 regression: AutomaticBackup uses shell-free PgTools::execute() with PGPASSWORD in child env,
 * zero shell_exec / /tmp/.pgpass writes, excludes public.core_api_badge data, and creates 0600 files.
 */
final class AutomaticBackupSecurityTest extends \DatabaseTestCase
{
    public function testAutomaticBackupSourceHasZeroShellExecOrTmpPgpass(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/managers/ServerStatus/Native/automatic_backup.php'
        );
        self::assertStringNotContainsString('shell_exec', $source);
        self::assertStringNotContainsString('/tmp/.pgpass', $source);
        self::assertStringContainsString('PgTools::execute', $source);
    }

    public function testBuildPgDumpCommandContainsNoPasswordAndExcludesApiBadgeData(): void
    {
        $secret = 'super-secret-password-999';
        $cmd = \AutomaticBackup::buildPgDumpCommand([
            'host' => '127.0.0.1',
            'port' => '55531',
            'dbname' => 'testdb',
            'username' => 'dwemer',
            'password' => $secret,
        ], '/tmp/example_backup.sql');

        self::assertContains('--no-password', $cmd);
        self::assertContains('--exclude-table-data=public.core_api_badge', $cmd);
        self::assertContains('--file=/tmp/example_backup.sql', $cmd);
        foreach ($cmd as $arg) {
            self::assertStringNotContainsString($secret, $arg);
        }
    }

    public function testCreateBackupProducesPrivateDumpWithoutCreatingTmpPgpass(): void
    {
        $db = new \sql();
        Bootstrap::set('db', $db);
        Database::boot($db);
        ConfigManager::shared()->set('meta', 'AUTOMATIC_DATABASE_BACKUPS', 'true');

        $tmpDir = sys_get_temp_dir() . '/synth_autobkp_' . bin2hex(random_bytes(4));
        @unlink('/tmp/.pgpass');
        try {
            $backup = new \AutomaticBackup($tmpDir);
            self::assertTrue($backup->createBackup());
            self::assertFileDoesNotExist('/tmp/.pgpass');

            $files = $backup->getBackups();
            self::assertCount(1, $files);
            $dumpPath = $files[0]['filepath'];
            self::assertFileExists($dumpPath);
            self::assertGreaterThan(0, filesize($dumpPath));
            self::assertSame(0600, fileperms($dumpPath) & 0777);

            // Path traversal refusal in deleteBackup()
            self::assertFalse($backup->deleteBackup('../auto_backup_escape.sql'));
            self::assertFalse($backup->deleteBackup('auto_backup_not_sql.txt'));
            self::assertTrue($backup->deleteBackup($files[0]['filename']));
            self::assertFileDoesNotExist($dumpPath);
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }
}

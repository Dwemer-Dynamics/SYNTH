<?php

/**
 * Makes a database backup from the command line, for cron (the Database page's Scheduled Backups).
 *
 *   php bin/db-backup.php --scheduled
 *
 * The backup is of kind "scheduled", made and verified like Back Up Now, request logs included, and only the newest
 * seven scheduled backups are kept; manual and uploaded backups are never pruned. See
 * examples/services/synth-db-backup.cron. Output is JSON on stdout. Exit code: 0 done, 1 failed, 2 usage error.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (array_slice($argv, 1) !== ['--scheduled']) {
    fwrite(STDERR, "usage: php bin/db-backup.php --scheduled\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';
require_once $root . '/lib/runtime_bootstrap.php';

use Synth\Managers\DatabaseBackups\BackupStore;
use Synth\Managers\DatabaseBackups\DatabaseBackups;

try {
    synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['run_db_updates' => false]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    $settings = synthDbConnectionSettings('synth');
    $backups = new DatabaseBackups(['host' => (string) $settings['host'], 'port' => (string) $settings['port'],
        'dbname' => (string) $settings['dbname'], 'username' => (string) $settings['username'],
        'password' => (string) $settings['password']], BackupStore::fromSettings(), $root . DIRECTORY_SEPARATOR);
    $backup = $backups->scheduled();
    echo json_encode(['ok' => true, 'backup' => $backup['id']], JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
} catch (\Throwable $error) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $error->getMessage()], JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}

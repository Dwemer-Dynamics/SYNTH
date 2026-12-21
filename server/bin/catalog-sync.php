<?php

/**
 * Installs and checks the shipped catalog packs from the command line.
 *
 *   php bin/catalog-sync.php status
 *   php bin/catalog-sync.php verify
 *   php bin/catalog-sync.php import [--force] [--fill-empty-profiles] [--dry-run]
 *
 * "status" lists each pack's shipped and installed version and whether it is current, and whether the core catalog
 * tables are ready. "verify" checks every pack's data files without the database. "import" imports each pack whose
 * content changed since its last import, one transaction per pack; --force imports every pack, --fill-empty-profiles
 * also fills empty fields of unlocked NPC profiles from the content packs, and --dry-run only reports what would
 * import. tools/bootstrap-database.php runs the same import on every install, update and restore. Every command
 * prints one JSON line and exits with 0 on success and 1 on failure or when the catalog is not ready.
 */
declare(strict_types=1);

use Synth\Managers\CatalogSync\CatalogSync;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const USAGE = 'Usage: php bin/catalog-sync.php status | verify | import [--force] [--fill-empty-profiles] [--dry-run]';

$root = dirname(__DIR__);
$command = $argv[1] ?? 'status';
$options = array_slice($argv, 2);
require_once $root . '/lib/autoload.php';
// Prints one result line as JSON.
$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};
// Connects without running migrations or loading settings and connectors.
$connect = static function () use ($root): object {
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['throw_db_connection_errors' => true, 'run_db_updates' => false, 'load_general_settings' => false,
        'load_stt_connector' => false, 'load_tts_connector' => false, 'load_narrator' => false]);

    return \Synth\Bootstrap::db() ?? throw new RuntimeException('No database connection was created.');
};

try {
    if (array_diff($options, ['--force', '--fill-empty-profiles', '--dry-run']) !== [] || ($command !== 'import' && $options !== [])) {
        throw new InvalidArgumentException(USAGE);
    }
    $ready = true;
    switch ($command) {
        case 'status':
            $status = CatalogSync::status($connect(), $root);
            $ready = $status['readiness']['ready'];
            $print($status);
            break;
        case 'verify':
            $print(['result' => 'valid', 'packs' => CatalogSync::verify($root)]);
            break;
        case 'import':
            $report = CatalogSync::sync($connect(), $root, in_array('--force', $options, true),
                in_array('--fill-empty-profiles', $options, true), in_array('--dry-run', $options, true));
            $ready = $report['readiness']['ready'] || in_array('--dry-run', $options, true);
            $print($report);
            break;
        default:
            throw new InvalidArgumentException(USAGE);
    }
    if (!$ready) {
        fwrite(STDERR, CatalogSync::NOT_READY_MESSAGE . "\n");
        exit(1);
    }
} catch (Throwable $error) {
    // Message only: a default CLI trace can print call arguments.
    $print(['error' => $error->getMessage()]);
    exit(1);
}

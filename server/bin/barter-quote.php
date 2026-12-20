<?php

// Show one visible barter lot for a known, enrolled vendor in the bound flat session.
declare(strict_types=1);

use Synth\Managers\BglManager\BglTracker;
use Synth\Managers\GameRpc\NotifyGameRpcClient;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 5) {
    fwrite(STDERR, "Usage: php bin/barter-quote.php SESSION PLAYTHROUGH VENDOR_REF ORIGIN_PLUGIN\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';
require_once $root . '/lib/runtime_bootstrap.php';
synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['run_db_updates' => false]);
$line = BglTracker::barter(new NotifyGameRpcClient($argv[1]), $argv[1], $argv[2], $argv[3], $argv[4]);
if ($line === null) {
    fwrite(STDERR, "No verified quantity offer available.\n");
    exit(1);
}
echo $line, PHP_EOL;

<?php

/**
 * Reads the Background Life navigation graph of a Fallout 4 load order from its plugin files (managers/BglManager/BglRoutes,
 * managers/Fallout4/NavmeshReader) and, with --store, stores it as the graph routes use.
 *
 *   php bin/bgl-nav-graph.php [--store] <Data folder> <plugin> [<plugin> ...]
 *
 * List the plugins in load order, masters first, for example `Fallout4.esm DLCRobot.esm`. The files are only read. It prints
 * one JSON report: the read's status (`ok`, or why it failed: manifest, io, malformed, unsupported, limit or incomplete),
 * the graph's counts and its signature. A failed read stores nothing. Exit code: 0 read (and stored), 1 failed, 2 usage error.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$store = false;
$arguments = array_slice($argv, 1);
if (($arguments[0] ?? null) === '--store') {
    $store = true;
    array_shift($arguments);
}
if (count($arguments) < 2 || !is_dir($arguments[0])) {
    fwrite(STDERR, "usage: php bin/bgl-nav-graph.php [--store] <Data folder> <plugin> [<plugin> ...]\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/lib/autoload.php';
require_once $root . '/lib/runtime_bootstrap.php';
// The reader holds one top-level record group of one plugin at a time; Fallout4.esm needs about 450 MB.
ini_set('memory_limit', '1536M');

try {
    if ($store) {
        synthRuntimeBootstrap($root . DIRECTORY_SEPARATOR, ['run_db_updates' => false]);
    }
    $folder = rtrim($arguments[0], '/\\'). DIRECTORY_SEPARATOR;
    $result = \Synth\Managers\BglManager\BglRoutes::import(array_map(static fn (string $plugin): string => $folder . $plugin,
        array_slice($arguments, 1)), $store);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit($result['status'] === 'ok' ? 0 : 1);
} catch (\Throwable $error) {
    fwrite(STDERR, 'bgl-nav-graph failed: ' . get_class($error) . "\n");
    exit(1);
}

#!/usr/bin/env php
<?php

/**
 * Copies a Background Life map's terrain tiles from a local folder into SYNTH's server storage.
 *
 *   php bin/bgl-map-import.php [--map <id>] <folder>
 *
 * --map is a map id from GET /api/v1/bgl/maps (default: commonwealth).
 * Tiles are stored under data/bgl-maps/<map-id>/terrain/ (ignored by Git).
 * Prints one JSON line with import counts and total stored tiles.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use Synth\Managers\BglManager\BglMapTiles;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$args = array_slice($argv, 1);
$mapId = BglMapTiles::DEFAULT_MAP;
if (($args[0] ?? null) === '--map' && count($args) === 3) {
    $mapId = $args[1];
    $args = [$args[2]];
}
if (count($args) !== 1) {
    fwrite(STDERR, "Usage: php bin/bgl-map-import.php [--map <id>] <folder>\n");
    exit(2);
}

try {
    $counts = BglMapTiles::import(rtrim($args[0], '/\\'), $mapId);
    echo json_encode([
        'map' => $mapId,
        'imported' => $counts,
        'stored' => count(BglMapTiles::list($mapId)),
    ], JSON_THROW_ON_ERROR), "\n";
} catch (\InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

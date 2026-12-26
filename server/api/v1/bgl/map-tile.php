<?php

/**
 * Serves one terrain tile of a Background Life map: GET /api/v1/bgl/map-tile/<map-id>/<level>.<x>.<y>.<sig16>.jpg.
 *
 * Tiles are pictures built from the player's own local game files and stored under data/bgl-maps/<map-id>/terrain/.
 * Served only to local/allowed management browsers with strict path and filename validation.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';

use Synth\Lib\LocalAccess;
use Synth\Managers\BglManager\BglMapTiles;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    // Match CHIM 4: guard with LocalAccess::allows() only so PrismaUI file:// <img src> loads return HTTP 200.
    if (PHP_SAPI !== 'cli' && !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no parameters.', 'unknown_parameter');
        return;
    }
    $tail = substr($route, strlen('bgl/map-tile/'));
    $parts = array_map('rawurldecode', explode('/', $tail));
    $path = match (count($parts)) {
        1 => BglMapTiles::path(BglMapTiles::DEFAULT_MAP, $parts[0]),
        2 => BglMapTiles::path($parts[0], $parts[1]),
        default => null,
    };
    if ($path === null) {
        synthApiRefuse(404, 'Tile not found.', 'not_found');
        return;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: private, max-age=604800, immutable');
    header('X-Content-Type-Options: nosniff');
    if ($method === 'GET') {
        readfile($path);
    }
})((string) $route, (string) $method);

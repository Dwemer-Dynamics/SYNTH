<?php

/**
 * Stores terrain tiles for a Background Life map: POST /api/v1/bgl/map-tiles.
 *
 * Accepts {"type": "bgl.map.tiles", "map": "<map-id>" (or "worldspace": {"plugin", "baseid"|"editor_id"}),
 * "tiles": [{"level", "x", "y", "sig", "jpeg"}]}. Enforces local-access / CSRF rules, strict body size limit,
 * base64 JPEG validation, and per-map tile limits.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\BglManager\BglMapRegistry;
use Synth\Managers\BglManager\BglMapTiles;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $allowedHosts = synthManagementConfiguredHosts();
    $peerAllowed = LocalAccess::allows($_SERVER, $allowedHosts)
        || (LocalAccess::isDirectPrivateOrLoopbackClient($_SERVER) && LocalAccess::hostAllowed($_SERVER, $allowedHosts));
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', true) !== null || !$peerAllowed)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no parameters.', 'unknown_parameter');
        return;
    }

    $maxBody = BglMapTiles::UPLOAD_MAX_BYTES;
    $refusal = RequestBody::refusalStatus($_SERVER, $maxBody);
    if ($refusal !== null) {
        synthApiRefuse($refusal, $refusal === 411 ? 'Content-Length is required.' : 'The request body is too large.',
            $refusal === 411 ? 'length_required' : 'too_large');
        return;
    }
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json.', 'bad_body');
        return;
    }

    try {
        RequestBody::limit($maxBody);
        $raw = RequestBody::read();
        if (!is_string($raw) || $raw === '') {
            synthApiRefuse(400, 'The request body is missing.', 'bad_body');
            return;
        }
        $input = json_decode($raw, true, 5, JSON_THROW_ON_ERROR);
        if (!is_array($input) || ($input['type'] ?? null) !== 'bgl.map.tiles'
            || !is_array($input['tiles'] ?? null) || !array_is_list($input['tiles'])
            || count($input['tiles']) > BglMapTiles::UPLOAD_TILES) {
            synthApiRefuse(400, 'The request must carry type "bgl.map.tiles" and at most ' . BglMapTiles::UPLOAD_TILES . ' tiles.', 'bad_body');
            return;
        }

        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $registry = new BglMapRegistry();
        $map = null;
        if (is_string($input['map'] ?? null) && preg_match(BglMapRegistry::ID, $input['map']) === 1) {
            $map = $registry->find($input['map']);
        } elseif (is_array($input['worldspace'] ?? null)) {
            $ws = $input['worldspace'];
            $plugin = is_string($ws['plugin'] ?? null) ? $ws['plugin'] : '';
            $baseid = $ws['baseid'] ?? null;
            $editorId = is_string($ws['editor_id'] ?? null) ? $ws['editor_id'] : null;
            $map = $registry->findByWorldspace($plugin, is_string($baseid) || is_int($baseid) ? $baseid : null, $editorId);
        }
        if ($map === null) {
            synthApiRefuse(404, 'Unknown map.', 'unknown_map');
            return;
        }

        $counts = ['stored' => 0, 'unchanged' => 0, 'refused' => 0];
        $maxBase64 = intdiv(BglMapTiles::MAX_BYTES * 4, 3) + 4;
        foreach ($input['tiles'] as $tile) {
            $bytes = is_array($tile) && is_string($tile['jpeg'] ?? null) && strlen($tile['jpeg']) <= $maxBase64
                ? base64_decode($tile['jpeg'], true) : false;
            $outcome = $bytes === false
                || !is_int($tile['level'] ?? null)
                || !is_int($tile['x'] ?? null)
                || !is_int($tile['y'] ?? null)
                || !is_string($tile['sig'] ?? null)
                ? 'refused'
                : BglMapTiles::store($map['id'], $tile['level'], $tile['x'], $tile['y'], $tile['sig'], $bytes);
            $counts[$outcome]++;
        }

        synthApiSend(200, ['ok' => true, 'type' => 'bgl.map.tiles.stored', 'map' => $map['id']] + $counts);
    } catch (\JsonException) {
        synthApiRefuse(400, 'The request body must be valid JSON.', 'bad_body');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'bgl', 'map-tiles upload failed: ' . get_class($error));
        synthApiRefuse(503, 'Service unavailable', 'unavailable');
    }
})();

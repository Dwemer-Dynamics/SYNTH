<?php

/**
 * Receives the navmesh graph of the player's load order for Background Life walking routes:
 * POST /api/v1/bgl/nav-graph.
 *
 * Accepts two JSON forms (carrying X-Synth-Request: bgl-nav-graph from a direct loopback client):
 *
 * - {"type": "bgl.nav.graph.check", "signature": "<16 lowercase hex>"}:
 *   200  {"type": "bgl.nav.graph.status", "signature": "...", "known": bool}
 * - {"type": "bgl.nav.graph", "signature": "<16 lowercase hex>", "plugins": [...],
 *    "frames": [{"plugin", "local", "interior"}], "nodes": [...], "edges": [...], "doors"?: [...]}:
 *   200  {"type": "bgl.nav.graph.stored", "signature": "...", "known": true, "nodes": N, "edges": M}
 *
 *   400  malformed payload or invalid IDs
 *   403  missing/invalid X-Synth-Request header, cross-origin, or non-loopback peer
 *   411  missing Content-Length
 *   413  body exceeds BglRoutes::MAX_BODY_BYTES
 *   415  non-JSON Content-Type
 *   503  server/database failure
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\BglManager\BglRoutes;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    if (PHP_SAPI !== 'cli' && (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    if (($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? null) !== 'bgl-nav-graph') {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no parameters.', 'unknown_parameter');
        return;
    }

    $refusal = RequestBody::refusalStatus($_SERVER, BglRoutes::MAX_BODY_BYTES);
    if ($refusal !== null) {
        synthApiRefuse(
            $refusal,
            $refusal === 411 ? 'Content-Length is required.' : 'The request body is too large.',
            $refusal === 411 ? 'length_required' : 'too_large'
        );
        return;
    }

    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json.', 'bad_body');
        return;
    }

    try {
        RequestBody::limit(BglRoutes::MAX_BODY_BYTES);
        $raw = RequestBody::read();
        if (!is_string($raw) || $raw === '') {
            throw new InvalidArgumentException('The request body is missing.');
        }
        if (strlen($raw) > BglRoutes::MAX_BODY_BYTES) {
            synthApiRefuse(413, 'The request body is too large.', 'too_large');
            return;
        }
        $input = json_decode($raw, true, 5, JSON_THROW_ON_ERROR);
        $type = is_array($input) ? ($input['type'] ?? null) : null;
        if (!is_array($input) || !in_array($type, ['bgl.nav.graph.check', 'bgl.nav.graph'], true)
            || !is_string($input['signature'] ?? null)) {
            throw new InvalidArgumentException('The request must be {"type": "bgl.nav.graph.check" or "bgl.nav.graph", "signature", ...}.');
        }

        if ($type === 'bgl.nav.graph.check') {
            if (array_diff_key($input, ['type' => 1, 'signature' => 1]) !== []) {
                throw new InvalidArgumentException('Unexpected fields in nav-graph check payload.');
            }
            if (preg_match(BglRoutes::SIGNATURE, $input['signature']) !== 1) {
                throw new InvalidArgumentException('signature must be 16 lowercase hexadecimal digits.');
            }
            synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
            Database::boot(\Synth\Bootstrap::db());
            $known = BglRoutes::known($input['signature']);
            synthApiSend(200, [
                'type' => 'bgl.nav.graph.status',
                'signature' => $input['signature'],
                'known' => $known,
            ]);
            return;
        }

        // Validate payload structure and IDs before touching the database.
        $validated = BglRoutes::validateUpload($input);
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $counts = BglRoutes::storeValidatedUpload($validated);
        synthApiSend(200, [
            'type' => 'bgl.nav.graph.stored',
            'signature' => $input['signature'],
            'known' => true,
        ] + $counts);
    } catch (JsonException|InvalidArgumentException $exception) {
        synthApiRefuse(400, $exception->getMessage(), 'bad_body');
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', 'nav-graph request failed: ' . get_class($exception));
        synthApiRefuse(503, 'Service unavailable', 'unavailable');
    }
})();

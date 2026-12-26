<?php

/**
 * Receives the live navmesh graph of the player's load order for Background Life walking routes (CHIM 4 parity).
 *
 * POST /api/v1/bgl/nav-graph:
 * - {"type": "bgl.nav.graph.check", "signature"} -> {"type": "bgl.nav.graph.status", "signature", "known": bool}
 * - {"type": "bgl.nav.graph", "signature", "plugins", "frames", "nodes", "edges"}
 *     -> {"type": "bgl.nav.graph.stored", "signature", "known": true, "nodes": N, "edges": N}
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';

use Synth\Bootstrap;
use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\BglManager\BglRoutes;

(static function (): void {
    if (PHP_SAPI !== 'cli' && !LocalAccess::allowsNativePanel($_SERVER)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    try {
        RequestBody::limit(BglRoutes::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if ($body === false || $body === '') {
            throw new InvalidArgumentException('The request body is missing.');
        }
        if (strlen($body) > BglRoutes::MAX_BODY_BYTES) {
            synthApiRefuse(413, 'The request body is too large.', 'too_large');
            return;
        }
        $input = json_decode($body, true, 5, JSON_THROW_ON_ERROR);
        $type = is_array($input) ? ($input['type'] ?? null) : null;
        if (!in_array($type, ['bgl.nav.graph.check', 'bgl.nav.graph'], true) || !is_string($input['signature'] ?? null)) {
            throw new InvalidArgumentException('The request must be {"type": "bgl.nav.graph.check" or "bgl.nav.graph", "signature", ...}.');
        }

        $db = Bootstrap::boot(dirname(__DIR__, 3))->db;
        Database::boot($db);
        $routes = new BglRoutes();
        if ($type === 'bgl.nav.graph.check') {
            synthApiSend(200, [
                'type' => 'bgl.nav.graph.status',
                'signature' => $input['signature'],
                'known' => $routes->known($input['signature']),
            ]);
            return;
        }
        $counts = $routes->storeUpload($input);
        synthApiSend(200, [
            'type' => 'bgl.nav.graph.stored',
            'signature' => $input['signature'],
            'known' => true,
        ] + $counts);
    } catch (JsonException|InvalidArgumentException $exception) {
        synthApiRefuse(400, $exception->getMessage(), 'invalid_request');
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
        synthApiRefuse(503, 'Service unavailable', 'unavailable');
    }
})();

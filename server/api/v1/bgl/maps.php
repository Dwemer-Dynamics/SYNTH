<?php

/**
 * Lists the Background Life maps SYNTH can draw.
 *
 * GET /api/v1/bgl/maps — no query parameters. Returns shipped Fallout 4 manifests, user/mod manifests in
 * data/bgl-maps/, and automatic maps for any other catalog worldspace with placed locations, each with its
 * stored terrain tile count.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Managers\BglManager\BglMapRegistry;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This read takes no parameters.', 'unknown_parameter');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $maps = BglMapRegistry::withTileCounts((new BglMapRegistry())->maps());
        synthApiSend(200, ['ok' => true, 'type' => 'bgl.maps', 'maps' => $maps]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'bgl', 'maps list failed: ' . get_class($error));
        synthApiRefuse(503, 'Service unavailable', 'unavailable');
    }
})();

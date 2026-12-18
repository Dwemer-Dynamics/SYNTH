<?php

/** Settings search needs saved connector names without loading provider settings. */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\EntityCatalog;
use Synth\Managers\ConfigManager\ConnectorCatalog;

if (!isset($route, $method) || $route !== 'connectors/catalog' || !in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function (string $method): void {
    ini_set('display_errors', '0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    // PHP collapses repeated scalar keys. Require the single canonical query on the wire too.
    $kind = $_GET['kind'] ?? null;
    if (!in_array($kind, EntityCatalog::CONNECTORS, true) || count($_GET) !== 1
        || ($_SERVER['QUERY_STRING'] ?? '') !== 'kind=' . $kind) {
        synthApiRefuse(400, 'Expected one connector kind.', 'bad_kind');
        return;
    }
    if (($_SERVER['CONTENT_LENGTH'] ?? '0') !== '0' || isset($_SERVER['HTTP_TRANSFER_ENCODING'])) {
        synthApiRefuse(400, 'This route takes no body.', 'bad_body');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
            'throw_db_connection_errors' => true,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $catalog = ConnectorCatalog::read($kind);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'editing', 'Connector catalog failed: ' . get_class($error));
        synthApiRefuse(503, 'The connector catalog is unavailable.', 'unavailable');
        return;
    }
    if ($method === 'HEAD') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        return;
    }
    synthApiSend(200, $catalog);
})($method);

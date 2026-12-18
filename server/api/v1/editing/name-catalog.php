<?php

/** Guard dashboard name searches before booting the database. */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Managers\ConfigManager\NameCatalog;

if (!isset($route, $method) || $route !== 'names/catalog' || !in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function (string $method): void {
    ini_set('display_errors', '0');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    // HEAD returns the same status without serializing an error body.
    $refuse = static function (int $status, string $message, string $code) use ($method): void {
        if ($method === 'HEAD') {
            http_response_code($status);
            return;
        }
        synthApiRefuse($status, $message, $code);
    };
    if (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        $refuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $query = NameCatalog::query($_SERVER['QUERY_STRING'] ?? '', $_GET);
    if ($query === null) {
        $refuse(400, 'Expected one kind and one search term.', 'bad_query');
        return;
    }
    if (($_SERVER['CONTENT_LENGTH'] ?? '0') !== '0' || isset($_SERVER['HTTP_TRANSFER_ENCODING'])) {
        $refuse(400, 'This route takes no body.', 'bad_body');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
            'throw_db_connection_errors' => true,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $catalog = NameCatalog::read($_GET['kind'], $query);
    } catch (\Throwable) {
        $refuse(503, 'The name catalog is unavailable.', 'unavailable');
        return;
    }
    if ($method === 'HEAD') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        return;
    }
    synthApiSend(200, $catalog);
})($method);

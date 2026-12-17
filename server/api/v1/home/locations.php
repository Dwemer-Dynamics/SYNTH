<?php

/** Read the shared rows behind Home's location and mod counts. No save selection or travel resolution. */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\LocationLegacy;
use Synth\Core\Entities\System\Plugins;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method) || !in_array($route, ['home/locations', 'home/mods'], true)
    || !in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(404);
    return;
}

(static function (bool $mods): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    // PHP collapses repeated keys. Check the original pairs before accepting pagination.
    $page = [];
    $query = $_SERVER['QUERY_STRING'] ?? '';
    foreach ($query === '' ? [] : explode('&', $query) as $pair) {
        [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
        $key = urldecode($key);
        $value = urldecode($value);
        if (!in_array($key, ['limit', 'offset'], true) || isset($page[$key])
            || !preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value) || (string) (int) $value !== $value
            || ($key === 'limit' && ((int) $value < 1 || (int) $value > 50))) {
            synthApiRefuse(400, $mods ? 'Invalid mod page.' : 'Invalid location page.', 'invalid');
            return;
        }
        $page[$key] = (int) $value;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $source = $mods ? Plugins::class : LocationLegacy::class;
        $answer = $source::dashboardPage($page['limit'] ?? 50, $page['offset'] ?? 0);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'home', ($mods ? 'Mod' : 'Location') . ' read failed: ' . get_class($error));
        synthApiRefuse(503, $mods ? 'Mods could not be read.' : 'Locations could not be read.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})($route === 'home/mods');

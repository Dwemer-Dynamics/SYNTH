<?php

// Read a fresh, bounded word sample independently of the legacy dashboard summary.
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\DialogueWords;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method) || $route !== 'home/dialogue-words' || !in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(404);
    return;
}

(static function (): void {
    ini_set('display_errors', '0');
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== [] || ($_SERVER['QUERY_STRING'] ?? '') !== '') {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'throw_db_connection_errors' => true,
            'run_db_updates' => false, 'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $answer = DialogueWords::read(\Synth\Bootstrap::db());
    } catch (\LengthException) {
        synthApiRefuse(409, 'The complete dialogue sample could not be counted.', 'invalid_sample');
        return;
    } catch (\Throwable) {
        synthApiRefuse(503, 'Dialogue words could not be read.', 'unavailable');
        return;
    }
    if ($answer === null) {
        synthApiRefuse(409, 'No unambiguous loaded save is available.', 'no_loaded_save');
        return;
    }
    synthApiSend(200, ['ok' => true] + $answer);
})();

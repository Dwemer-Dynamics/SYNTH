<?php

declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\PlaythroughProfile;
use Synth\Lib\LocalAccess;

if (!isset($route, $method) || $route !== 'control/playthrough-impact' || $method !== 'GET') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function (): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (synthManagementRequestRefusal($_SERVER, 'browser') !== null
        || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    // Accept exactly one key, including before PHP collapses duplicate query parameters.
    $key = array_key_first($_GET);
    $value = $_GET[$key] ?? null;
    $raw = $_SERVER['QUERY_STRING'] ?? '';
    if (($key === null && $raw !== '') || ($key !== null && (!in_array($key, ['id', 'after'], true)
        || !is_string($value) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $value)
        || urldecode($raw) !== $key . '=' . $value))) {
        synthApiRefuse(400, 'Invalid playthrough selection.', 'invalid_selection');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
            'throw_db_connection_errors' => true, 'run_db_updates' => false, 'rotate_logs' => false,
            'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        $data = PlaythroughProfile::inactiveImpact($key === 'id' ? $value : null, $key === 'after' ? $value : '');
    } catch (\Throwable) {
        synthApiRefuse(503, 'Playthrough counts are unavailable.', 'unavailable');
        return;
    }
    if ($data === null) {
        synthApiRefuse(404, 'No inactive session matches. Refresh the list.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $data);
})();

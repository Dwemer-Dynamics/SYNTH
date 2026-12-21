<?php

/**
 * Reports whether SYNTH still needs initialization data for the current Fallout 4 load order.
 *
 * GET / HEAD /api/v1/init-status
 *   200: {
 *     "ok": true,
 *     "needs_init": bool,
 *     "locations": {"needs_sync": bool, "reason": "empty"|"never_exported"|"load_order_changed"|null},
 *     "factions": {"supported": false, "needs_sync": false, "reason": null, "curated_masters": true},
 *     "voices": {"needs_sync": bool, "reason": "never_exported"|"load_order_changed"|"missing_samples"|null,
 *                "total": int, "missing": int, "unavailable": int}
 *   }
 */
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Managers\LocationManager\LocationStore;
use Synth\Managers\TtsStudio\VoiceTypeManifest;

if (!isset($route, $method) || $route !== 'init-status' || !in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 2) . '/lib/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 2) . '/lib/runtime_bootstrap.php';

(static function (string $method): void {
    ini_set('display_errors', '0');
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    $refuse = static function (int $status, string $message, string $code) use ($method): void {
        if ($method === 'HEAD') {
            http_response_code($status);
            return;
        }
        synthApiRefuse($status, $message, $code);
    };

    if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())) {
        $refuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    if ($_GET !== []) {
        $refuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }

    $enginePath = dirname(__DIR__, 2);
    try {
        synthRuntimeBootstrapIfNeeded($enginePath, [
            'run_db_updates' => false,
            'rotate_logs' => false,
            'load_general_settings' => false,
            'load_stt_connector' => false,
            'load_tts_connector' => false,
            'load_player_name' => false,
            'throw_db_connection_errors' => true,
        ]);
        $db = \Synth\Bootstrap::db();
        $locations = (new LocationStore($db))->syncStatusNow();
        $currentLoadOrderHash = VoiceTypeManifest::resolveLoadOrderHash($db);
        $voices = VoiceTypeManifest::forEngine($enginePath)->syncStatus($currentLoadOrderHash);
        $factions = [
            'supported' => false,
            'needs_sync' => false,
            'reason' => null,
            'curated_masters' => true,
        ];
        $needsInit = (bool) $locations['needs_sync'] || (bool) $voices['needs_sync'];
    } catch (\Throwable $error) {
        Logger::log(Logger::ERROR, 'InitStatusApi', 'init_status_failed (' . $error::class . ')');
        $refuse(503, 'Initialization status is unavailable.', 'unavailable');
        return;
    }

    if ($method === 'HEAD') {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(200);
        }
        return;
    }

    synthApiSend(200, [
        'ok' => true,
        'needs_init' => $needsInit,
        'locations' => $locations,
        'factions' => $factions,
        'voices' => $voices,
    ]);
})($method);

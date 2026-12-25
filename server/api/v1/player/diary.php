<?php

/**
 * POST /api/v1/player/diary: preview recent events or write a manual player diary entry (PlayerDiaries).
 * Same-origin + X-Synth-Request: edit-api write gate. Never cached.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\Diary\PlayerDiaries;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        synthApiRefuse(405, 'Use POST.', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (
        synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    RequestBody::limit(2048);
    $raw = RequestBody::read();
    $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 3) : null;
    $action = is_array($body) && is_string($body['action'] ?? null) ? $body['action'] : '';
    if (!in_array($action, ['preview', 'write'], true)) {
        synthApiRefuse(400, 'Send {"action": "preview"|"write"}.', 'bad_body');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        if ($action === 'preview') {
            synthApiSend(200, ['ok' => true] + PlayerDiaries::preview());
            return;
        }
        $fingerprint = is_string($body['fingerprint'] ?? null) ? $body['fingerprint'] : null;
        synthApiSend(200, ['ok' => true] + PlayerDiaries::write($fingerprint));
    } catch (\DomainException $error) {
        $messages = [
            'disabled' => 'Turn on Diary On and save Diary settings first.',
            'no_sources' => 'Play and record some conversation or world events first.',
            'stale_source' => 'Recent events changed. Preview events again before writing.',
            'no_connector' => 'Choose a Diary or Memory Summary model in Settings › Models first.',
            'provider_failed' => 'The diary model did not return a usable entry. Try again.',
        ];
        $code = $error->getMessage();
        synthApiRefuse($code === 'provider_failed' ? 502 : 409, $messages[$code] ?? 'Could not write diary entry.', $code);
    } catch (\Throwable $error) {
        Logger::log(Logger::ERROR, 'player', 'player diary failed: ' . get_class($error));
        synthApiRefuse(503, 'Player diary is unavailable.', 'unavailable');
    }
})((string) $method);

<?php

/** Inspect automations or withdraw one confirmed commitment or routine. */

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\NpcTaskManager\Automations;

if (!isset($route, $method) || $route !== 'edit/automations') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
    synthApiRefuse(403, 'Request not allowed', 'forbidden');
    return;
}
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
    return;
}
if ($_GET !== []) {
    synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
    return;
}

$write = $method === 'POST';
if ($write) {
    if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $limit = 512;
    $status = RequestBody::refusalStatus($_SERVER, $limit);
    if ($status !== null) {
        synthApiRefuse($status, 'A bounded request body is required.', 'bad_length');
        return;
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json.', 'bad_body');
        return;
    }
    RequestBody::limit($limit);
    $raw = RequestBody::read();
    $body = is_string($raw) ? json_decode($raw, true, 4) : null;
    // All four fields are simple strings. Extra separators would hide duplicate keys.
    if (!is_array($body) || count($body) !== 4 || strlen($raw) > $limit || substr_count($raw, ':') !== 4
        || !in_array($body['confirm'] ?? null, ['DROP', 'CANCEL_ROUTINE'], true)
        || !is_string($body['id'] ?? null) || preg_match('/^[1-9][0-9]{0,18}$/D', $body['id']) !== 1
        || (string) (int) $body['id'] !== $body['id']
        || !is_string($body['load'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $body['load']) !== 1
        || !is_string($body['revision'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $body['revision']) !== 1) {
        synthApiRefuse(400, 'Confirm one open commitment or daily routine.', 'bad_body');
        return;
    }
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    $db = \Synth\Bootstrap::db();
    \Synth\Core\DbManager\Database::boot($db);
    if ($write) {
        if ($body['confirm'] === 'CANCEL_ROUTINE') {
            if (!Automations::cancelRoutine($body)) {
                synthApiRefuse(409, 'Could not verify the loaded game and routine. Refresh and try again.', 'stale_routine');
                return;
            }
            synthApiSend(200, ['ok' => true, 'cancelled' => true]);
            return;
        }
        if (!Automations::drop($body)) {
            synthApiRefuse(409, 'Could not verify the loaded game and commitment. Refresh and try again.', 'stale_commitment');
            return;
        }
        synthApiSend(200, ['ok' => true, 'dropped' => true]);
        return;
    }
    synthApiSend(200, ['ok' => true, 'overview' => Automations::overview($db)]);
} catch (\Throwable $error) {
    \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'Automations request failed: ' . get_class($error));
    synthApiRefuse(500, 'Automations request failed.', 'request_failed');
}

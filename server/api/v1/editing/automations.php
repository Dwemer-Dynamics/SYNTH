<?php

/** Inspect automations, review a routine or confirm a single change. */

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\NpcTaskManager\Automations;
use Synth\Managers\NpcTaskManager\Errands;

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
    $limit = 1200;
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
    $action = $body['confirm'] ?? null;
    $errand = is_string($action) && str_starts_with($action, 'ERRAND_');
    $hours = in_array($action, ['REVIEW_ROUTINE_HOURS', 'EDIT_ROUTINE_HOURS'], true);
    $places = in_array($action, ['LIST_ROUTINE_PLACES', 'REVIEW_ROUTINE_PLACE', 'EDIT_ROUTINE_PLACE'], true);
    $edit = in_array($action, ['EDIT_ROUTINE_HOURS', 'EDIT_ROUTINE_PLACE'], true);
    $fields = match ($action) {
        'LIST_ROUTINE_PLACES' => 3,
        'ERRAND_SAVE' => 5,
        'EDIT_ROUTINE_PLACE', 'REVIEW_ROUTINE_HOURS' => 5,
        'EDIT_ROUTINE_HOURS' => 6,
        default => 4,
    };
    // No allowed value contains a colon. Count separators too so duplicate JSON keys cannot disappear.
    if (!is_array($body) || count($body) !== $fields || strlen($raw) > ($errand ? $limit : 512) || substr_count($raw, ':') !== $fields
        || !is_string($body['id'] ?? null) || preg_match('/^[1-9][0-9]{0,18}$/D', $body['id']) !== 1
        || (string) (int) $body['id'] !== $body['id']
        || !is_string($body['load'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $body['load']) !== 1
        || ($hours && (!is_int($body['from_hour'] ?? null) || !is_int($body['to_hour'] ?? null)
            || min($body['from_hour'], $body['to_hour']) < 0 || max($body['from_hour'], $body['to_hour']) > 23
            || $body['from_hour'] === $body['to_hour']))
        || ($places && $action !== 'LIST_ROUTINE_PLACES' && (!is_string($body['choice'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $body['choice']) !== 1))
        || ($edit && (!is_string($body['expected'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $body['expected']) !== 1))
        || ($errand && !Errands::valid($body))
        || (!$errand && !$hours && !$places && (!in_array($action, ['DROP', 'CANCEL_ROUTINE'], true)
            || !is_string($body['revision'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $body['revision']) !== 1))) {
        synthApiRefuse(400, 'Choose one open commitment or daily routine.', 'bad_body');
        return;
    }
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    $db = \Synth\Bootstrap::db();
    \Synth\Core\DbManager\Database::boot($db);
    if ($write) {
        if ($errand) {
            if (!Errands::edit($body)) {
                synthApiRefuse(409, 'Check the load, task, meeting and script before trying again.', 'stale_errand');
                return;
            }
            synthApiSend(200, ['ok' => true, 'saved' => true]);
            return;
        }
        if ($hours || $places) {
            $result = $places ? Automations::routinePlace($body) : Automations::routineHours($body);
            if ($result === null) {
                $message = $places ? 'Could not verify this routine place. Refresh and review again.'
                    : 'Could not verify these routine hours. Refresh and review again.';
                synthApiRefuse(409, $message, 'stale_routine');
                return;
            }
            synthApiSend(200, ['ok' => true] + $result);
            return;
        }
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

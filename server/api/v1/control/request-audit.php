<?php

/**
 * The Control Panel's request audit clean-up (managers/ServerLogs/RequestAuditCleanup, R13d); included by routes.php.
 *
 * - POST control/request-audit/clear                 {csrf_token}: Request Logs' Clear audit log, every row.
 * - POST control/request-audit/clear-relationship    {csrf_token, older_than}: Relationship Logs' Clean up requests, the
 *                                                     relationship evaluator's rows ('' for all, or one of AGES).
 *
 * Gates: the edit API's write gate (LocalAccess, the management guard with origin evidence, "X-Synth-Request: edit-api")
 * and the dashboard session token. Answers are never cached; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ServerLogs\RequestAuditCleanup;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (PHP_SAPI !== 'cli' && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $relationship = $route === 'control/request-audit/clear-relationship';
    \Synth\Lib\RequestBody::limit(1024);
    $raw = \Synth\Lib\RequestBody::read();
    $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 2) : null;
    $allowed = $relationship ? ['csrf_token', 'older_than'] : ['csrf_token'];
    if ($_GET !== [] || !is_array($body) || array_diff(array_keys($body), $allowed) !== [] || !is_string($body['older_than'] ?? '')) {
        synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
        return;
    }
    if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
        synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
        return;
    }
    session_write_close();

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $relationship ? RequestAuditCleanup::clearRelationship((string) ($body['older_than'] ?? '')) : RequestAuditCleanup::clearAll();
        synthApiSend(200, ['ok' => true]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'control', $route . ' failed: ' . get_class($error));
        synthApiRefuse(500, 'The clean-up failed.', 'internal');
    }
})((string) $route);

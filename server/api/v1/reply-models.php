<?php

/**
 * Home's explicit batch reply-model test: POST /api/v1/health/llm.
 *
 * Tests each unique active reply/background connector once behind a non-blocking lock file (429 if busy).
 * GET/HEAD /api/v1/health/llm continues to serve the read-only TCP/readiness probe via health.php.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/lib/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 2) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 2) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ServerStatus\ReplyModelTest;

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
        header('Allow: GET, HEAD, POST');
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli') {
        if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'reply-models') {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query parameters.', 'unknown_parameter');
        return;
    }
    $refusal = RequestBody::refusalStatus($_SERVER, 64);
    if ($refusal !== null) {
        synthApiRefuse(
            $refusal,
            $refusal === 411 ? 'Content-Length is required.' : 'The request body is too large.',
            $refusal === 411 ? 'length_required' : 'too_large'
        );
        return;
    }
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json.', 'bad_body');
        return;
    }
    RequestBody::limit(64);
    $raw = RequestBody::read();
    if ($raw !== '{}' && trim((string) $raw) !== '{}') {
        synthApiRefuse(400, 'Send an empty JSON object {}.', 'bad_body');
        return;
    }

    $root = dirname(__DIR__, 2);
    $lockPath = $root . '/cache/' . ReplyModelTest::LOCK_FILENAME;
    $outcome = ReplyModelTest::withLock($lockPath, static function () use ($root): array {
        synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());

        return ReplyModelTest::run();
    });
    synthApiSend($outcome['http_status'], $outcome['body']);
})((string) $method);

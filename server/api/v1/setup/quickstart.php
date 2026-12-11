<?php

/**
 * The Quickstart page's routes (managers/Setup/Quickstart, R13d; formerly ui/quickstart.php, ui/local_llm_quickstart.php
 * and ui/api/local_llm_setup.php); included by routes.php.
 *
 * - GET  setup/quickstart               what the page shows (Quickstart::state()); keys only as saved or not.
 * - POST setup/quickstart               {csrf_token, openrouter_api_key, deepgram_api_key, player2_force_all_llm, tts, stt}:
 *                                       Save and Continue. A blank key keeps the saved one; keys are never answered.
 * - POST setup/minime-probe             {csrf_token}: whether MiniMe answers at its default local address.
 * - POST setup/local-llm/{test|save}    {csrf_token, server_type, url, model, api_key, clear_api_key, timeout, scope,
 *                                       disable_streaming}: Test sends one prompt to the local server and saves nothing;
 *                                       Apply saves the local connector. Each runs only when pressed, at most once per
 *                                       3 s (test) or 1 s (save) per session.
 *
 * Gates: the management guard for every route; a POST also takes the edit API's write gate (LocalAccess and
 * "X-Synth-Request: edit-api") and the dashboard session token. The database must use UTF8 and have its migrations applied
 * (a POST to setup/quickstart applies pending ones first, as the classic page did); otherwise 503 with fixed guidance.
 * Answers are never cached; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\Setup\Quickstart;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $write = $method === 'POST';
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null || ($write && (
        !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }
    $localAction = str_starts_with($route, 'setup/local-llm/') ? substr($route, strlen('setup/local-llm/')) : null;
    if ($localAction !== null && !in_array($localAction, ['test', 'save'], true)) {
        synthApiRefuse(404, 'No such route.', 'not_found');
        return;
    }
    $body = [];
    if ($write) {
        \Synth\Lib\RequestBody::limit(16384);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 3) : null;
        $allowed = match (true) {
            $localAction !== null => ['csrf_token', 'server_type', 'url', 'model', 'api_key', 'clear_api_key', 'timeout', 'scope', 'disable_streaming'],
            $route === 'setup/quickstart' => ['csrf_token', 'openrouter_api_key', 'deepgram_api_key', 'player2_force_all_llm', 'tts', 'stt'],
            default => ['csrf_token'],
        };
        if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []
            || array_filter($body, static fn (mixed $value): bool => !is_scalar($value) && $value !== null) !== []) {
            synthApiRefuse(400, 'Send a JSON object with ' . implode(', ', $allowed) . '.', 'bad_body');
            return;
        }
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        if ($localAction !== null) {
            // Session-local submission cap, independent of the browser's disabled buttons (the classic endpoint's rule).
            $key = 'local_llm_next_' . $localAction;
            if (time() < (int) ($_SESSION[$key] ?? 0)) {
                header('Retry-After: ' . ($localAction === 'test' ? 3 : 1));
                synthApiRefuse(429, 'Wait a few seconds before trying again.', 'too_soon');
                return;
            }
            $_SESSION[$key] = time() + ($localAction === 'test' ? 3 : 1);
        }
        session_write_close();
    }

    $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
    if ($route === 'setup/minime-probe') {
        synthApiSend(200, ['ok' => true] + Quickstart::probeMiniMe());
        return;
    }
    $notReady = 'The SYNTH database is unreachable, does not use UTF8, or its schema migrations are not applied. '
        . 'Open health.php and follow its error, then reload this page. Nothing was saved.';
    try {
        if ($route === 'setup/quickstart' && $write) {
            synthRuntimeConnectDatabase($root);
            $ready = synthRuntimeDatabaseEncodingIsSupported();
            if ($ready) {
                synthRuntimeApplySchemaMigrations($root);
                $ready = !synthRuntimeNeedsDbUpdates();
            }
        } else {
            synthRuntimeBootstrap($root, ['throw_db_connection_errors' => true, 'load_general_settings' => false, 'load_stt_connector' => false]);
            $ready = synthRuntimeDatabaseEncodingIsSupported() && !synthRuntimeNeedsDbUpdates()
                && (string) (synthRuntimeSchemaMigrationStatus($root)['state'] ?? '') === 'current';
        }
        if ($ready && $localAction === null) {
            synthRuntimeApplyBootstrapOptions($root, ['load_general_settings' => true, 'load_stt_connector' => true,
                'load_tts_connector' => true, 'load_player_name' => true, 'load_narrator' => false]);
        }
    } catch (\Throwable $error) {
        $ready = false;
    }
    if (!$ready) {
        synthApiRefuse(503, $notReady, 'not_ready');
        return;
    }

    try {
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $quickstart = new Quickstart(rtrim($root, DIRECTORY_SEPARATOR));
        if ($localAction !== null) {
            $result = $localAction === 'test' ? synthLocalLlmTestDraft($body) : synthLocalLlmApplySetup($body);
            if (($result['ok'] ?? false) !== true) {
                synthApiRefuse(400, (string) ($result['message'] ?? 'The local server did not answer.'), 'local_llm');
                return;
            }
            synthApiSend(200, $result);
            return;
        }
        if (!$write) {
            synthApiSend(200, ['ok' => true] + $quickstart->state());
            return;
        }
        $quickstart->save($body);
        synthApiSend(200, ['ok' => true]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, ($localAction !== null ? '' : 'Nothing was saved: ') . $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        // Provider answers, submitted keys and SQL never reach the answer or the log.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'quickstart', $route . ' failed: ' . get_class($error));
        synthApiRefuse(500, $localAction !== null ? 'Local model setup failed. Check the server logs.'
            : ($write ? 'Quickstart could not save every choice. Check the server logs, then save again.' : 'Quickstart could not be read.'), 'internal');
    }
})((string) $route, (string) $method);

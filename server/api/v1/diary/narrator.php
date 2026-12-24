<?php

/**
 * Same-origin narrator diary endpoints (/api/v1/narrator-diary/{book,settings,preview,request}).
 *
 * Enforces POST-only, same-origin + X-Synth-Request: narrator-diary, strict 512-byte body cap,
 * Cache-Control: no-store, and fixed error messages without leaking internal details.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\Diary\NarratorDiaries;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if ($method !== 'POST') {
        if (!headers_sent()) {
            header('Allow: POST');
        }
        synthApiRefuse(405, 'Use POST.', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (
        synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'narrator-diary'
    )) {
        synthApiRefuse(403, 'Open Narrator Diary from SYNTH.', 'forbidden');
        return;
    }

    $action = substr($route, strlen('narrator-diary/'));
    if (!in_array($action, ['book', 'settings', 'preview', 'request'], true)) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }

    try {
        RequestBody::limit(512);
        $raw = RequestBody::read();
        if (!is_string($raw) || strlen($raw) > 512 || !str_starts_with(ltrim($raw), '{')) {
            throw new InvalidArgumentException();
        }
        $input = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new InvalidArgumentException();
        }
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        synthApiSend(200, NarratorDiaries::handle($action, $input));
    } catch (InvalidArgumentException | JsonException) {
        synthApiRefuse(400, 'Invalid diary request.', 'invalid_input');
    } catch (DomainException $error) {
        $messages = [
            'no_loaded_game' => 'The loaded game changed. Reopen Diaries.',
            'stale_author' => 'The active narrator changed. Refresh the diary.',
            'disabled' => 'Enable diary requests for this narrator first.',
            'no_sources' => 'Have a conversation, complete a wait or sleep, or advance a quest first.',
            'already_written' => 'This narrator has already written about the latest Wasteland events.',
            'no_diary_connector' => 'Choose a diary model in the narrator’s profile or Global Settings.',
            'connector_unusable' => 'The selected diary model cannot write entries.',
            'busy' => 'A narrator is already writing. Refresh in a moment.',
            'stale_source' => 'The Wasteland events or settings changed. Preview again.',
            'cancelled' => 'The game or narrator changed. No entry was saved.',
            'provider_failed' => 'The diary model did not return a usable entry. Try again.',
        ];
        $code = $error->getMessage();
        $status = $code === 'provider_failed' ? 502 : 409;
        synthApiRefuse($status, $messages[$code] ?? 'Refresh the diary and try again.', isset($messages[$code]) ? $code : 'unavailable');
    } catch (Throwable $error) {
        Logger::log(Logger::ERROR, 'NarratorDiary', 'Request failed: ' . $error::class);
        synthApiRefuse(503, 'Narrator diaries are unavailable.', 'unavailable');
    }
})((string) $route, (string) $method);

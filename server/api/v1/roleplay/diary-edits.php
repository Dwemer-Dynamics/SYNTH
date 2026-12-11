<?php

/**
 * The SYNTH Diaries page's changes (managers/MemoryManager/DiaryBook, R13d; formerly ui/diarylog.php); included by routes.php.
 *
 * - PATCH  roleplay/diaries/{rowid}      {csrf_token, topic, text}: rewrites one diary entry.
 * - DELETE roleplay/diaries/{rowid}      {csrf_token}: deletes one diary entry.
 * - POST   roleplay/diaries/delete-all   {csrf_token, confirm}: every diary entry, sent letter and journal note; confirm is the
 *                                        typed words DELETE ALL DIARIES, checked here again. Not undoable.
 *
 * Gates: the edit API's write gate (LocalAccess, the management guard with origin evidence, "X-Synth-Request: edit-api") and
 * the dashboard session token. Answers are never cached; a failure logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\MemoryManager\DiaryBook;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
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
    $all = $route === 'roleplay/diaries/delete-all';
    $rowid = !$all && preg_match('#^roleplay/diaries/([1-9][0-9]{0,17})$#D', $route, $match) === 1 ? (int) $match[1] : null;
    if ((!$all && $rowid === null) || $_GET !== []) {
        synthApiRefuse(404, 'No such diary entry', 'not_found');
        return;
    }
    \Synth\Lib\RequestBody::limit(DiaryBook::MAX_TEXT * 4 + 4096);
    $raw = \Synth\Lib\RequestBody::read();
    $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 3) : null;
    $allowed = $all ? ['csrf_token', 'confirm'] : ($method === 'PATCH' ? ['csrf_token', 'topic', 'text'] : ['csrf_token']);
    if (!is_array($body) || array_diff(array_keys($body), $allowed) !== []) {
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
        $book = new DiaryBook();
        if ($all) {
            synthApiSend(200, ['ok' => true] + $book->deleteAll($body['confirm'] ?? null));
            return;
        }
        $done = $method === 'PATCH' ? $book->edit((int) $rowid, $body['topic'] ?? '', $body['text'] ?? null) : $book->delete((int) $rowid);
        if (!$done) {
            synthApiRefuse(404, 'No such diary entry', 'not_found');
            return;
        }
        synthApiSend(200, ['ok' => true]);
    } catch (\InvalidArgumentException $invalid) {
        synthApiRefuse(400, $invalid->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'diary ' . strtolower($method) . ' failed: ' . get_class($error));
        synthApiRefuse(500, 'The diary change failed.', 'internal');
    }
})((string) $route, (string) $method);

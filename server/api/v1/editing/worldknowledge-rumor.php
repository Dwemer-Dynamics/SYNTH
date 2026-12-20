<?php

declare(strict_types=1);

/**
 * Serves the hand-written rumors of the World Knowledge playthrough page (control/worldknowledge-play, rumors view;
 * managers/WorldKnowledgeManager/GameplayLearning) for the sole active load.
 * Add and Extend accept an optional playthrough string to reject a stale dashboard write.
 *
 * - POST edit/worldknowledge/rumor                 plants one. Body: where (a place name or tag, or "everywhere"), text (at
 *        most 300 characters), lifetime_days (1 to 365, default 7). Heard at once by that place or every region, never judged
 *        and never spread. Answers {fact_id, audience, gamets, expires_gamets}.
 * - POST edit/worldknowledge/rumor/{fact_id}/extend   renews one live fact. Body: days (1 to 365). Once per fact and game
 *        day. Answers {fact_id, expires_gamets}.
 *
 * - POST edit/worldknowledge/rumor/{fact_id}/suppress or /restore requires playthrough, load_key and revision.
 *   Changes visibility only. Answers {fact_id, suppressed}.
 *
 * Gates (the P09a edit API conventions): the dashboard's management guard (allowed host, same-origin), LocalAccess::allows()
 * (a web-server login, or a loopback peer naming this machine), the header "X-Synth-Request: edit-api" and an
 * application/json object body of at most 16 KiB, all checked before the body is read. Answers are never cached and carry
 * fixed texts; a failure logs only its exception class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Editor\EditError;
use Synth\Managers\WorldKnowledgeManager\GameplayLearning;

if (!isset($route, $method)) {
    // Run on its own (not through api/index.php): there is nothing here.
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $parts = explode('/', (string) $route);
    $rowEdit = count($parts) === 5 && $parts[2] === 'rumor' && in_array($parts[4], ['extend', 'suppress', 'restore'], true)
        && preg_match('/\A[1-9][0-9]{0,17}\z/', $parts[3]) === 1;
    if (!$rowEdit && $parts !== ['edit', 'worldknowledge', 'rumor']) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }

    $limit = 16384;
    $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
    if ($status !== null) {
        synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large',
            $status === 411 ? 'length_required' : 'too_large');
        return;
    }
    if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
        synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
        return;
    }
    \Synth\Lib\RequestBody::limit($limit);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    if (!is_array($body) || ($body !== [] && array_is_list($body)) || !str_starts_with(ltrim((string) $raw), '{')) {
        synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        synthApiSend(200, ['ok' => true] + match ($parts[4] ?? '') {
            'extend' => GameplayLearning::extendRumor((int) $parts[3], $body),
            'suppress', 'restore' => GameplayLearning::setRumorSuppressed((int) $parts[3], $body, $parts[4] === 'suppress'),
            default => GameplayLearning::plantRumor($body),
        });
    } catch (EditError $refused) {
        synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'world knowledge rumor write failed: ' . get_class($error));
        synthApiRefuse(500, 'The rumor could not be saved. A change may or may not have been stored.', 'edit_failed');
    }
})();

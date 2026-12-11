<?php

declare(strict_types=1);

/**
 * Serves GET /api/v1/edit/context-event/{rowid}/private-thought?playthrough_id=...: the private thought an NPC kept with one
 * of its own heard lines, for the Event Log's reveal button (managers/PrivateThoughts).
 *
 * {rowid} is the Event Log row (core_context_event.rowid) of the line. The answer is {"ok": true, "owner", "text"} or 404 when
 * that line of that playthrough keeps no thought. The thought is in-fiction private: never spoken, never shown to another NPC,
 * readable here by whoever runs the server.
 *
 * Gates, in order, before anything is read: the peer must be this machine with no forwarding header and pass the dashboard's
 * host checks (403); the path must name one row (404); the method must be GET (405); the query must be exactly one
 * playthrough_id (400). Answers are never cached, errors carry fixed texts, and a failure logs only its exception class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\PrivateThoughts\PrivateThoughts;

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
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
        || synthManagementRequestRefusal($_SERVER, 'browser', false) !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if (preg_match('#^edit/context-event/([1-9][0-9]{0,17})/private-thought$#D', (string) $route, $match) !== 1) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    $playthrough = $_GET['playthrough_id'] ?? null;
    if (count($_GET) !== 1 || !is_string($playthrough) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $playthrough) !== 1) {
        synthApiRefuse(400, 'Send exactly one playthrough_id', 'invalid');
        return;
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        $thought = PrivateThoughts::forViewer($playthrough, (int) $match[1]);
    } catch (\Throwable $exception) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'PrivateThoughts', 'Viewer read failed (' . $exception::class . ').');
        synthApiRefuse(500, 'The thought could not be read', 'failed');
        return;
    }
    if ($thought === null) {
        synthApiRefuse(404, 'No private thought on this line', 'not_found');
        return;
    }
    synthApiSend(200, ['ok' => true, 'owner' => $thought['owner'], 'text' => $thought['text']]);
})();

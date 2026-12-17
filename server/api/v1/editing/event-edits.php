<?php

declare(strict_types=1);

/**
 * Serves /api/v1/edit/event-edits: deleting Event Log lines from the Roleplay page, and Undo.
 *
 * - GET  edit/event-edits   {"items": [...], "hidden_types": [...]} the newest 20 deletes of the last 30 days (id,
 *                           created_at, channel, event_count, restored_at and up to three of the deleted lines) and the
 *                           event types the Event Log hides.
 * - POST edit/event-edits   one action, as a JSON object with "action":
 *     delete   {"ids": [rowid, ...]} (1 to 200) or {"latest": 5|10|20|50|100}
 *              -> {"removal_id", "deleted", "absent"}; removal_id is null when nothing existed.
 *     undo     {"removal_id": n} -> {"restored", "skipped"}; 404 not_found, 409 already_undone (also when older than 30 days).
 *     delete_all   {"confirm": "DELETE ALL EVENTS"} -> {"deleted"}; every line, not undoable; 400 without the exact words.
 *     hidden_types {"types": [type, ...]} (up to 100; [] clears) -> {"hidden_types"}; saved for the Event Log.
 *
 * Gates, all before the runtime boots: the peer must be this machine (no forwarding header), the request must pass the
 * dashboard's host and same-origin checks, and a POST must carry "X-Synth-Request: edit-api", which no cross-site form
 * can send. Answers are never cached and carry fixed messages, never exception text.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ContextManager\EventEditRefused;
use Synth\Managers\ContextManager\EventLogEdits;

(static function () use ($method): void {
    $isWrite = $method === 'POST';
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        header('Allow: GET, HEAD, POST');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli') {
        if (!\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
            || synthManagementRequestRefusal($_SERVER, 'browser', $isWrite) !== null
            || ($isWrite && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options', 'unknown_parameter');
        return;
    }

    $body = [];
    if ($isWrite) {
        \Synth\Lib\RequestBody::limit(16384);
        $raw = \Synth\Lib\RequestBody::read();
        try {
            $body = is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        if (!is_array($body) || !is_string($body['action'] ?? null)) {
            synthApiRefuse(400, 'Send a JSON object with an action', 'invalid');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $remote = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? substr($_SERVER['REMOTE_ADDR'], 0, 64) : null;
        $edits = new EventLogEdits(PHP_SAPI === 'cli' ? 'cli' : 'web', $remote);

        if (!$isWrite) {
            synthApiSend(200, ['ok' => true, 'items' => $edits->recent(), 'hidden_types' => $edits->hiddenTypes()]);
            return;
        }

        $int = static fn (mixed $value): int => is_int($value) ? $value
            : (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $value) === 1 ? (int) $value : -1);
        $result = match ($body['action']) {
            'delete' => $edits->delete(is_array($body['ids'] ?? null) ? array_values($body['ids']) : [],
                array_key_exists('latest', $body) ? $int($body['latest']) : null),
            'undo' => $edits->undo($int($body['removal_id'] ?? null)),
            'delete_all' => $edits->deleteAll(is_string($body['confirm'] ?? null) ? $body['confirm'] : ''),
            'hidden_types' => $edits->saveHiddenTypes(is_array($body['types'] ?? null) ? array_values($body['types']) : [false]),
            default => throw new EventEditRefused(EventEditRefused::INVALID, 'Unknown action.'),
        };
        synthApiSend(200, ['ok' => true] + $result);
    } catch (EventEditRefused $refused) {
        $status = match ($refused->reason) {
            EventEditRefused::NOT_FOUND => 404,
            EventEditRefused::CONFLICT, EventEditRefused::ALREADY_UNDONE => 409,
            default => 400,
        };
        synthApiRefuse($status, $refused->getMessage(), $refused->reason);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'event edit failed: ' . get_class($error));
        synthApiRefuse(500, 'The Event Log could not be changed', 'internal');
    }
})();

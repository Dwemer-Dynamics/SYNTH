<?php

declare(strict_types=1);

/**
 * Serves the NPC editor's Tasks tab (managers/NpcTaskManager/README.md, "Authored tasks"): one NPC's tasks in one
 * playthrough, given by hand instead of in conversation. An open authored task reaches that NPC's <npc_tasks> like one it
 * took on itself, and the NPC can close it with Resolve_Task. CHIM 4 parity (chevo /edit/npc-tasks), Fallout flavour.
 * {pt} is the percent-encoded playthrough id, {npc} the NPC editor's NPC id, resolved to its placed identity as the Schedule
 * tab does (ScheduleEditor::owner); the player and runtime-created (0xFF) actors answer 404.
 *
 * - GET    edit/npc-tasks/{pt}/{npc}            {ok, npc, tasks, kinds, max_open, clock}: every open task and the newest
 *          closed ones, each {id, kind, text, state, source, revision, due_in_hours}.
 * - POST   edit/npc-tasks/{pt}/{npc}            body {kind, text, due_hours?}: assigns an open task (source author).
 * - PATCH  edit/npc-tasks/{pt}/{npc}/{id}       body {kind, text, due_hours?, expected_revision}: replaces an open task's
 *          kind, text and deadline (none when due_hours is absent or null).
 * - DELETE edit/npc-tasks/{pt}/{npc}/{id}       body {expected_revision}: cancels an open task (state dropped).
 * - POST   edit/npc-tasks/{pt}/{npc}/{id}/done  body {expected_revision}: marks an open task done.
 * Writes answer the GET's shape. kind is one of NpcTask::KINDS, text one line of 3 to 200 characters, due_hours 1 to
 * NpcTaskActions::MAX_DUE_HOURS game hours from the playthrough's newest saved game time. 409 full (the NPC already carries
 * NpcTaskActions::MAX_OPEN_TASKS open tasks, the cap Create_Task shares), no_clock or stale_revision (the task changed or
 * closed since it was read; the revision is the row's version).
 *
 * Gates (the edit API conventions): every request passes the dashboard's management guard (allowed host, same-origin);
 * then the path (404), then the method (405). A write also needs LocalAccess::allows(), strict same-origin evidence and
 * "X-Synth-Request: edit-api", and an application/json object body of at most 4 KiB, checked before it is read. Answers
 * are never cached and carry fixed texts; a failure logs only its exception class. No model call.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\Entities\System\NpcTask;
use Synth\Managers\NpcTaskManager\NpcTaskActions;
use Synth\Managers\NpcTaskManager\ScheduleEditor;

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
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $parts = array_map('rawurldecode', explode('/', (string) $route));
    $pt = $parts[2] ?? '';
    $npcText = $parts[3] ?? '';
    $taskText = $parts[4] ?? null;
    if (count($parts) < 4 || count($parts) > 6 || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1
        || preg_match('/\A[1-9][0-9]{0,9}\z/', $npcText) !== 1 || (int) $npcText > 2147483647
        || ($taskText !== null && preg_match('/\A[1-9][0-9]{0,17}\z/', $taskText) !== 1)
        || (count($parts) === 6 && $parts[5] !== 'done')) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $done = count($parts) === 6;
    $allowed = $taskText === null ? ['GET', 'HEAD', 'POST'] : ($done ? ['POST'] : ['PATCH', 'DELETE']);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed', 'method_not_allowed');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $body = [];
    if ($method !== 'GET' && $method !== 'HEAD') {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $limit = 4096;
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
            $body = is_string($raw) && $raw !== '' ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $body = null;
        }
        $fields = $taskText === null ? ['kind', 'text', 'due_hours'] : ($method === 'PATCH'
            ? ['kind', 'text', 'due_hours', 'expected_revision'] : ['expected_revision']);
        $valid = is_array($body) && !array_is_list($body) && array_diff(array_keys($body), $fields) === []
            && ($taskText === null || (is_string($body['expected_revision'] ?? null)
                && preg_match('/\A[0-9]{1,20}\z/', $body['expected_revision']) === 1))
            && (!in_array('kind', $fields, true) || (is_string($body['kind'] ?? null) && is_string($body['text'] ?? null)
                && (($body['due_hours'] ?? null) === null || is_int($body['due_hours']))));
        if (!$valid) {
            synthApiRefuse(400, match (true) {
                $taskText === null => 'The body must be {"kind": "...", "text": "...", "due_hours"?: N}.',
                $method === 'PATCH' => 'The body must be {"kind": "...", "text": "...", "due_hours"?: N, "expected_revision": "..."}.',
                default => 'The body must be {"expected_revision": "..."}.',
            }, 'bad_body');
            return;
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $owner = ScheduleEditor::owner((int) $npcText, $pt);
        if ($owner === null) {
            synthApiRefuse(404, 'No placed NPC of this playthrough has that id.', 'not_found');
            return;
        }
        $refusal = null;
        $text = null;
        $due = null;
        if (isset($body['kind'])) {
            $text = NpcTaskActions::line($body['text'], 200);
            $hours = $body['due_hours'] ?? null;
            $refusal = match (true) {
                !in_array($body['kind'], NpcTask::KINDS, true) => 'bad_kind',
                $text === null || mb_strlen($text, 'UTF-8') < 3 => 'bad_text',
                $hours !== null && ($hours < 1 || $hours > NpcTaskActions::MAX_DUE_HOURS) => 'bad_due',
                $hours !== null && $owner['gamets'] <= 0 => 'no_clock',
                default => null,
            };
            $due = $hours === null ? null : $owner['gamets'] + (int) round($hours * NpcTaskActions::GAMETS_PER_HOUR);
        }
        [$pt, $form, $plugin] = [$owner['playthrough'], $owner['form_id'], $owner['plugin']];
        if ($refusal === null && $method === 'POST' && $taskText === null) {
            $refusal = NpcTask::assign(null, $pt, $form, $plugin, $owner['name'], $body['kind'], $text, $owner['gamets'], $due,
                NpcTaskActions::MAX_OPEN_TASKS) === null ? 'full' : null;
        } elseif ($refusal === null && $method === 'PATCH') {
            $refusal = NpcTask::edit(null, $pt, $form, $plugin, (int) $taskText, $body['expected_revision'], $body['kind'], $text,
                $due) ? null : 'stale_revision';
        } elseif ($refusal === null && ($method === 'DELETE' || $done)) {
            $refusal = NpcTask::settle(null, $pt, $form, $plugin, (int) $taskText, $body['expected_revision'],
                $done ? 'done' : 'dropped', $owner['gamets']) ? null : 'stale_revision';
        }
        if ($refusal !== null) {
            synthApiSend(in_array($refusal, ['bad_kind', 'bad_text', 'bad_due'], true) ? 400 : 409, [
                'schema' => 'synth.error.response.v1', 'ok' => false, 'error' => match ($refusal) {
                    'bad_kind' => 'The kind must be one of ' . implode(', ', NpcTask::KINDS) . '.',
                    'bad_text' => 'The task needs one line of 3 to 200 characters.',
                    'bad_due' => 'The deadline must be 1 to ' . NpcTaskActions::MAX_DUE_HOURS . ' game hours.',
                    'no_clock' => 'No saved game time for this playthrough yet, so a deadline cannot be set.',
                    'full' => 'The NPC already carries ' . NpcTaskActions::MAX_OPEN_TASKS . ' open tasks.',
                    default => 'The task changed or closed since it was read. Reload and try again.',
                }, 'code' => $refusal]);
            return;
        }
        $now = $owner['gamets'];
        synthApiSend(200, ['ok' => true, 'npc' => ['form_id' => $owner['form_id'], 'origin_plugin' => $owner['plugin'],
            'name' => $owner['name']],
            'tasks' => array_map(static fn (array $task): array => [
                'id' => $task['id'], 'kind' => $task['kind'], 'text' => $task['text'], 'state' => $task['state'],
                'source' => $task['source'], 'revision' => $task['version'],
                'due_in_hours' => $task['state'] !== 'open' || $task['due_gamets'] === null || $now <= 0 ? null
                    : max(0, (int) round(($task['due_gamets'] - $now) / NpcTaskActions::GAMETS_PER_HOUR)),
            ], NpcTask::forEditor(null, $pt, $form, $plugin, 10)),
            'kinds' => NpcTask::KINDS, 'max_open' => NpcTaskActions::MAX_OPEN_TASKS, 'clock' => $now > 0]);
    } catch (\Throwable $exception) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'NPC task request failed (' . $exception::class . ').');
        synthApiRefuse(500, 'The NPC task request failed.', 'failed');
    }
})();

<?php

declare(strict_types=1);

/**
 * Serves the NPC editor's Schedule tab (managers/NpcTaskManager/ScheduleEditor): one NPC's daily routine and one-time
 * meeting, set by hand instead of in conversation. CHIM 4 parity (chevo /edit/npc-schedules), Fallout flavour.
 * {pt} is the percent-encoded playthrough id, {npc} the NPC editor's NPC id; the NPC must have its actor identity in that
 * playthrough. The player and runtime-created (0xFF) actors answer 404.
 *
 * - GET    edit/npc-schedules/{pt}/{npc}             {ok, npc, entries, places, meetings_enabled}: the NPC's sleep, work
 *          and meet entries (hours, place name, revision) and its remembered places.
 * - PUT    edit/npc-schedules/{pt}/{npc}/{activity}  activity sleep, work or meet; body {from_hour, to_hour, place?, day?}
 *          (day today or tomorrow, meet only). Answers the GET's shape. 409 overlap (with conflict_activity), no_place,
 *          unknown_place, meetings_disabled (NPC_MEETINGS_ENABLED off), no_clock, meeting_passed or slot_taken.
 * - DELETE edit/npc-schedules/{pt}/{npc}/{activity|all}  removes that entry or all of them; answers {ok, removed}.
 * - POST   edit/npc-schedules/{pt}/{npc}/places      body {name, location_id}: remembers a catalog location the
 *          playthrough discovered under that name (as Remember_Place stores it). 409 not_discovered, not_loaded (its plugin
 *          is not in the playthrough's manifest) or places_full; 404 unknown_location.
 *
 * Gates (the edit API conventions): every request passes the dashboard's management guard (allowed host, same-origin);
 * then the path (404), then the method (405). A write also needs LocalAccess::allows(), strict same-origin evidence and
 * "X-Synth-Request: edit-api"; PUT and POST need an application/json object body of at most 4 KiB, checked before it is
 * read. Answers are never cached and carry fixed texts; a failure logs only its exception class. No model call.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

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
    $target = $parts[4] ?? null;
    if (count($parts) < 4 || count($parts) > 5 || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $pt) !== 1
        || preg_match('/\A[1-9][0-9]{0,9}\z/', $npcText) !== 1 || (int) $npcText > 2147483647
        || ($target !== null && !in_array($target, ['sleep', 'work', 'meet', 'all', 'places'], true))) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $allowed = match ($target) {
        null => ['GET', 'HEAD'],
        'all' => ['DELETE'],
        'places' => ['POST'],
        default => ['PUT', 'DELETE'],
    };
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
    if ($target !== null) {
        if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
    }
    if ($method === 'PUT' || $method === 'POST') {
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
        $valid = is_array($body) && !array_is_list($body) && ($target === 'places'
            ? count($body) === 2 && is_string($body['name'] ?? null) && is_int($body['location_id'] ?? null) && $body['location_id'] >= 1
            : array_diff(array_keys($body), ['from_hour', 'to_hour', 'place', 'day']) === []
                && is_int($body['from_hour'] ?? null) && is_int($body['to_hour'] ?? null)
                && (!isset($body['place']) || is_string($body['place'])) && (!isset($body['day']) || is_string($body['day'])));
        if (!$valid) {
            synthApiRefuse(400, $target === 'places' ? 'The body must be {"name": "...", "location_id": N}.'
                : 'The body must be {"from_hour": H, "to_hour": H, "place"?: "...", "day"?: "today"|"tomorrow"}.', 'bad_body');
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
        $conflict = null;
        if ($method === 'DELETE') {
            synthApiSend(200, ['ok' => true, 'removed' => ScheduleEditor::clear($owner, $target === 'all' ? null : $target)]);
            return;
        }
        if ($method === 'PUT') {
            [$refusal, $conflict] = ScheduleEditor::put($owner, $target, $body) ?? [null, null];
        } elseif ($method === 'POST') {
            $refusal = ScheduleEditor::remember($owner, $body['name'], $body['location_id']);
        }
        if ($refusal !== null) {
            $status = match ($refusal) {
                'bad_activity', 'bad_hours', 'bad_day', 'bad_name' => 400,
                'unknown_location' => 404,
                default => 409,
            };
            $answer = ['schema' => 'synth.error.response.v1', 'ok' => false, 'error' => match ($refusal) {
                'bad_hours' => 'The hours must be two different whole hours from 0 to 23.',
                'bad_day' => 'The day must be today or tomorrow.',
                'bad_name' => 'The place needs a name of 1 to 60 characters.',
                'bad_activity' => 'The activity must be sleep, work or meet.',
                'overlap' => 'These hours overlap the NPC\'s ' . $conflict . ' hours.',
                'no_place' => 'Work and meetings need one of the NPC\'s remembered places.',
                'unknown_place' => 'The NPC remembers no place by that name.',
                'meetings_disabled' => 'Meetings are off (NPC_MEETINGS_ENABLED).',
                'no_clock' => 'No saved game time for this playthrough yet.',
                'meeting_passed' => 'That meeting window has already passed.',
                'slot_taken' => 'Another NPC with this form id holds that routine slot.',
                'unknown_location' => 'Unknown location.',
                'not_discovered' => 'This playthrough has not discovered that location.',
                'not_loaded' => 'That location\'s plugin is not loaded in this playthrough.',
                default => 'The NPC already remembers ' . NpcTaskActions::MAX_PLACES . ' places.',
            }, 'code' => $refusal];
            if ($conflict !== null) {
                $answer['conflict_activity'] = $conflict;
            }
            synthApiSend($status, $answer);
            return;
        }
        synthApiSend(200, ['ok' => true, 'npc' => ['form_id' => $owner['form_id'], 'origin_plugin' => $owner['plugin'],
            'name' => $owner['name']]] + ScheduleEditor::read($owner));
    } catch (\Throwable $exception) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'NPC schedule request failed (' . $exception::class . ').');
        synthApiRefuse(500, 'The NPC schedule request failed.', 'failed');
    }
})();

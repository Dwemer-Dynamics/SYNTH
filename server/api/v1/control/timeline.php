<?php

// Browser-only reviews and reads for independent server timeline archives.
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\HistoryRollback;
use Synth\Core\Entities\System\PlaythroughProfile;
use Synth\Managers\SessionManager\TimelineArchive;
use Synth\Lib\LocalAccess;

if (!isset($route, $method) || $route !== 'control/timeline' || $method !== 'POST') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function (): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api') {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    \Synth\Lib\RequestBody::limit(4096);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    $action = is_array($body) && is_string($body['action'] ?? null) ? $body['action'] : '';
    $fields = match ($action) {
        'list', 'catalogue', 'deleted' => ['after'],
        'timelines', 'save_labels' => [],
        'keep_timeline', 'delete_timeline' => ['playthrough_id', 'runtime_variant', 'line'],
        'rename_save' => ['playthrough_id', 'save_name'],
        'delete' => ['archives'],
        'recover' => ['archive'],
        'read' => ['archive', 'offset'],
        // Older pages cannot confirm the expanded set of saved observations.
        'history' => ['source', 'snapshot', 'label', 'worlds'],
        'review', 'state', 'branch' => ['source', 'snapshot', 'label'],
        'commit' => ['confirm'],
        default => null,
    };
    if ($fields === null || count($body) !== count($fields) + 2 || array_diff($fields, array_keys($body))
        || ($action === 'history' && $body['worlds'] !== 3)
        || !synthManagementCsrfValid($body['csrf_token'] ?? null)) {
        synthApiRefuse(403, 'Invalid request or expired page.', 'forbidden');
        return;
    }
    $uuid = static fn ($id): bool => is_string($id)
        && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id) === 1;
    $validPlaythroughId = static fn ($id): bool => is_string($id)
        && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $id) === 1
        && $id !== 'unknown' && !str_starts_with($id, 'unbound:');
    $preview = in_array($action, ['review', 'state', 'branch', 'history'], true);
    $timelineDecision = in_array($action, ['keep_timeline', 'delete_timeline'], true);
    if ((in_array($action, ['list', 'catalogue', 'deleted'], true) && $body['after'] !== '' && !$uuid($body['after']))
        || ($action === 'read' && (!$uuid($body['archive']) || !is_int($body['offset'])
            || $body['offset'] < 0 || $body['offset'] >= 10000))
        || ($action === 'recover' && !$uuid($body['archive']))
        || ($action === 'delete' && (!is_array($body['archives']) || !array_is_list($body['archives'])
            || $body['archives'] === [] || count($body['archives']) > 50
            || count(array_filter($body['archives'], $uuid)) !== count($body['archives'])
            || count(array_unique($body['archives'])) !== count($body['archives'])))
        || ($timelineDecision && (!$validPlaythroughId($body['playthrough_id'])
            || !in_array($body['runtime_variant'], ['flat', 'vr'], true)
            || !is_string($body['line'])
            || preg_match('/\A[A-Za-z0-9._:-]{1,128}\/[1-9][0-9]{0,15}\z/', $body['line']) !== 1))
        || ($action === 'rename_save' && (!$validPlaythroughId($body['playthrough_id'])
            || !is_string($body['save_name'])))
        || ($preview && (!$validPlaythroughId($body['source'])
            || ($body['snapshot'] !== null && !$uuid($body['snapshot']))
            || !is_string($body['label']) || trim($body['label']) === ''
            || !preg_match('/\A[^\p{C}]{1,64}\z/u', $body['label'])))) {
        synthApiRefuse(400, 'Invalid timeline selection or name.', 'invalid_selection');
        return;
    }

    $review = TimelineArchive::consumeReview($_SESSION, $action, $body['confirm'] ?? null);
    if ($action === 'commit' && $review === null) {
        synthApiRefuse(409, 'Review the timeline again before saving.', 'stale');
        return;
    }
    // Every review is stored in the session, so it stays open until then.
    $reviews = $preview || $action === 'delete';
    if (!$reviews) {
        session_write_close();
    }
    try {
        $engine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        synthRuntimeBootstrapIfNeeded($engine, [
            'throw_db_connection_errors' => true, 'run_db_updates' => false, 'rotate_logs' => false,
            'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        if ($action === 'save_labels') {
            synthApiSend(200, ['ok' => true, 'saves' => PlaythroughProfile::saveLabels()]);
            return;
        }
        if ($action === 'rename_save') {
            try {
                $renamed = PlaythroughProfile::renameSave($body['playthrough_id'], $body['save_name']);
            } catch (\InvalidArgumentException $error) {
                synthApiRefuse(400, $error->getMessage(), 'invalid_name');
                return;
            }
            if ($renamed === null) {
                synthApiRefuse(404, 'That save no longer exists.', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true, 'outcome' => 'accepted'] + $renamed);
            return;
        }
        if ($action === 'keep_timeline') {
            $outcome = HistoryRollback::keepTimeline($body['playthrough_id'], $body['runtime_variant'], $body['line']);
            if ($outcome['status'] === 'not_found') {
                synthApiRefuse(404, 'That timeline no longer exists.', 'not_found');
                return;
            }
            synthApiSend(200, ['ok' => true] + $outcome);
            return;
        }
        if ($action === 'delete_timeline') {
            $outcome = HistoryRollback::deleteTimeline($body['playthrough_id'], $body['runtime_variant'], $body['line']);
            if ($outcome['status'] === 'not_found') {
                synthApiRefuse(404, 'That timeline no longer exists.', 'not_found');
                return;
            }
            if ($outcome['status'] !== 'deleted') {
                synthApiRefuse(409, match ($outcome['status']) {
                    'in_use' => 'That timeline is selected for the next load and cannot be deleted now.',
                    'too_large' => 'That timeline is too large to delete in one step.',
                    default => 'That timeline changed or has an open in-game prompt. Refresh and try again.',
                }, $outcome['status']);
                return;
            }
            synthApiSend(200, ['ok' => true] + $outcome);
            return;
        }
        $result = TimelineArchive::process($body, $review, $_SESSION);
        if ($reviews) {
            session_write_close();
        }
        if ($result === null) {
            synthApiRefuse(409, match (true) {
                in_array($action, ['branch', 'history'], true) => 'Check the exact saved context, inactive owner, remembered NPCs and unfinished work.',
                $action === 'delete' || ($review['delete'] ?? false) => 'A copy changed, was already deleted or is in use by a save. Nothing was deleted. Refresh and try again.',
                $action === 'recover' => 'That copy is not in Recovery any more. Refresh the page.',
                default => 'Check the inactive owner, unfinished work and archive limits. Refresh and review again.',
            }, 'unavailable');
            return;
        }
    } catch (\Throwable) {
        synthApiRefuse(503, 'Timeline unavailable. Refresh before retrying.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $result);
})();

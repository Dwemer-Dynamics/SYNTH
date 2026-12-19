<?php

// Browser-only reviews and reads for independent server timeline archives.
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\PlaythroughProfile;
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

    \Synth\Lib\RequestBody::limit(2048);
    $raw = \Synth\Lib\RequestBody::read();
    try {
        $body = is_string($raw) ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
    } catch (\JsonException) {
        $body = null;
    }
    $action = is_array($body) && is_string($body['action'] ?? null) ? $body['action'] : '';
    $fields = match ($action) {
        'list' => ['after'],
        'read' => ['archive', 'offset'],
        'review' => ['source', 'snapshot', 'label'],
        'commit' => ['confirm'],
        default => null,
    };
    if ($fields === null || count($body) !== count($fields) + 2 || array_diff($fields, array_keys($body))
        || !synthManagementCsrfValid($body['csrf_token'] ?? null)) {
        synthApiRefuse(403, 'Invalid request or expired page.', 'forbidden');
        return;
    }
    $uuid = static fn ($id): bool => is_string($id)
        && preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $id) === 1;
    if (($action === 'list' && $body['after'] !== '' && !$uuid($body['after']))
        || ($action === 'read' && (!$uuid($body['archive']) || !is_int($body['offset'])
            || $body['offset'] < 0 || $body['offset'] >= 10000))
        || ($action === 'review' && (!is_string($body['source'])
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $body['source'])
            || $body['source'] === 'unknown' || str_starts_with($body['source'], 'unbound:')
            || ($body['snapshot'] !== null && !$uuid($body['snapshot']))
            || !is_string($body['label']) || trim($body['label']) === ''
            || !preg_match('/\A[^\p{C}]{1,64}\z/u', $body['label'])))) {
        synthApiRefuse(400, 'Invalid timeline selection or name.', 'invalid_selection');
        return;
    }

    // Keep one short-lived review per browser session. Never accept client-supplied content or destination IDs.
    $review = $_SESSION['timeline_review'] ?? null;
    if ($action === 'review' || $action === 'commit') {
        unset($_SESSION['timeline_review']);
    }
    if ($action === 'commit' && (!$review || time() >= $review['expires']
        || $body['confirm'] !== 'SAVE ' . $review['id'])) {
        synthApiRefuse(409, 'Review the timeline again before saving.', 'stale');
        return;
    }
    if ($action !== 'review') {
        session_write_close();
    }
    try {
        $engine = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        synthRuntimeBootstrapIfNeeded($engine, [
            'throw_db_connection_errors' => true, 'run_db_updates' => false, 'rotate_logs' => false,
            'load_general_settings' => false, 'load_stt_connector' => false,
        ]);
        Database::boot(\Synth\Bootstrap::db());
        if ($action === 'list') {
            $rows = PlaythroughProfile::timelines($body['after']);
            $result = ['rows' => array_slice($rows, 0, 50), 'more' => count($rows) > 50];
        } elseif ($action === 'read') {
            $result = ['entries' => PlaythroughProfile::timelineEntries($body['archive'], $body['offset'])];
        } else {
            $input = $action === 'review' ? $body : $review;
            $result = PlaythroughProfile::timelineCapture($input['source'], $input['snapshot'], $input['label'],
                $action === 'review' ? null : $review);
            if ($result === null) {
                synthApiRefuse(409, 'Source active, changed, empty or over the archive limit. Review again.', 'unavailable');
                return;
            }
            if ($action === 'review') {
                $_SESSION['timeline_review'] = $result + ['source' => $input['source'], 'snapshot' => $input['snapshot'],
                    'label' => $input['label'], 'expires' => time() + 300];
                session_write_close();
                unset($result['digest']);
            }
        }
    } catch (\Throwable) {
        synthApiRefuse(503, 'Timeline unavailable. Refresh before retrying.', 'unavailable');
        return;
    }
    synthApiSend(200, ['ok' => true] + $result);
})();

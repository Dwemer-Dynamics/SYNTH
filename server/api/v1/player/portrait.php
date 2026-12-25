<?php

// Read or change the player's portrait (automatic Afterglow headshot, pinned capture or gallery upload, refresh, copy,
// describe appearance, thumbnails map, and client refresh status).
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Lib\RequestBody;
use Synth\Managers\VisualContext\PlayerPortrait;
use Synth\Managers\VisualContext\PlayerPortraitMeta;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    $root = dirname(__DIR__, 3);

    // Lightweight native client check: GET /api/v1/player/portrait/status?playthrough=<id>
    if ($route === 'player/portrait/status') {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            synthApiRefuse(405, 'Method not allowed');
            return;
        }
        if (PHP_SAPI !== 'cli' && !\Synth\Lib\LocalAccess::isDirectLoopbackClient($_SERVER)
            && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        $pt = is_string($_GET['playthrough'] ?? null) ? trim($_GET['playthrough']) : '';
        if ($pt === '' || !PlayerPortraitMeta::validId($pt)) {
            synthApiRefuse(400, 'Invalid playthrough.', 'invalid');
            return;
        }
        try {
            synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            $meta = PlayerPortraitMeta::get($pt);
            synthApiSend(200, [
                'ok' => true,
                'playthrough' => $pt,
                'needed' => PlayerPortraitMeta::needsCapture($pt),
                'refresh_requested' => $meta['refresh_requested'],
            ]);
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'player', 'portrait status failed: ' . get_class($error));
            synthApiRefuse(503, 'Player portrait status is unavailable.', 'unavailable');
        }
        return;
    }

    // Batch thumbnails map for Home hero, Saves modal, and Manage Saves: GET /api/v1/player/portrait/thumbnails
    if ($route === 'player/portrait/thumbnails') {
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            synthApiRefuse(405, 'Method not allowed');
            return;
        }
        if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
            synthApiRefuse(403, 'Request not allowed', 'forbidden');
            return;
        }
        try {
            synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false]);
            \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
            synthApiSend(200, ['ok' => true, 'thumbnails' => PlayerPortrait::thumbnails($root)]);
        } catch (\Throwable $error) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'player', 'portrait thumbnails failed: ' . get_class($error));
            synthApiRefuse(503, 'Player portraits are unavailable.', 'unavailable');
        }
        return;
    }

    $write = in_array($method, ['PATCH', 'POST'], true);
    if (PHP_SAPI !== 'cli' && (
        synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
        || ($write && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))
    )) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    $playthroughParam = null;
    if (!$write && $_GET !== []) {
        if (array_diff_key($_GET, ['playthrough' => true]) !== []
            || !is_string($_GET['playthrough'] ?? null)
            || !PlayerPortraitMeta::validId(trim($_GET['playthrough']))) {
            synthApiRefuse(400, 'Invalid query parameter.', 'unknown_parameter');
            return;
        }
        $playthroughParam = trim($_GET['playthrough']);
    } elseif ($write && $_GET !== []) {
        synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
        return;
    }

    $body = null;
    if ($method === 'PATCH') {
        RequestBody::limit(1024);
        $raw = RequestBody::read();
        $body = is_string($raw) && strlen($raw) <= 1024 ? json_decode($raw, true, 3) : null;
        if (!PlayerPortrait::validSelection($body)) {
            synthApiRefuse(400, 'Send a gallery selection and revision.', 'bad_selection');
            return;
        }
    } elseif ($method === 'POST') {
        RequestBody::limit(4096);
        $raw = RequestBody::read();
        $body = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true, 4) : null;
        if (!is_array($body) || !is_string($body['action'] ?? null)) {
            synthApiRefuse(400, 'Send a JSON object with an action.', 'bad_body');
            return;
        }
    }

    try {
        $needsItt = $method === 'POST' && ($body['action'] ?? '') === 'describe';
        synthRuntimeBootstrapIfNeeded($root, ['run_db_updates' => false, 'load_itt_connector' => $needsItt]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());

        if ($method === 'POST') {
            $result = PlayerPortrait::applyAction($root, $body);
            synthApiSend(200, ['ok' => true] + $result);
            return;
        }
        if ($method === 'PATCH') {
            $portrait = PlayerPortrait::gallery($body);
            $enriched = is_array($portrait) ? (PlayerPortrait::fullState($root, $portrait['playthrough'] ?? null) ?? $portrait) : null;
            synthApiSend(200, ['ok' => true, 'portrait' => $enriched]);
            return;
        }
        $portrait = PlayerPortrait::fullState($root, $playthroughParam);
        synthApiSend(200, ['ok' => true, 'portrait' => $portrait]);
    } catch (\InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid');
    } catch (\DomainException $error) {
        if ($error->getMessage() === 'gallery_full') {
            synthApiRefuse(409, 'The gallery is full. Delete pictures, or raise Gallery Size Limit in Settings, World & Lore.', 'gallery_full');
            return;
        }
        synthApiRefuse(409, 'The load, portrait or gallery changed. Check the gallery again.', 'revision_conflict');
    } catch (\RuntimeException $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'player', 'portrait action failed: ' . get_class($error));
        $msg = $error->getMessage();
        $own = str_starts_with($msg, 'No PipVision ITT') || str_starts_with($msg, 'PipVision ITT') || str_starts_with($msg, 'The vision connector');
        synthApiRefuse(502, $own ? $msg : 'The player portrait action could not complete.', 'provider_failed');
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'player', 'portrait failed: ' . get_class($error));
        synthApiRefuse(503, 'The player portrait is unavailable.', 'unavailable');
    }
})((string) $route, (string) $method);

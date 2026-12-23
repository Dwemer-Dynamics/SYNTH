<?php

/**
 * POST /api/v1/music/connector-test
 * Audition one saved music preset with fixed Fallout 4 lyrics.
 * Requires local access, same-origin evidence, X-Synth-Request header, and dashboard CSRF token.
 * Responds 200 audio/wav on success or 422 JSON error on generation/validation failure.
 */
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\Music\SongPerformance;

$enginePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'management_request_guard.php';
require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'RequestBody.php';

if (!headers_sent()) {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

$httpMethod = strtoupper((string) ($method ?? $_SERVER['REQUEST_METHOD'] ?? ''));
if ($httpMethod !== 'POST') {
    if (!headers_sent()) {
        header('Allow: POST');
        header('Content-Type: application/json; charset=utf-8');
    }
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    return;
}

if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
    || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
    || !in_array((string) ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? ''), ['music-test', 'edit-api'], true)) {
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Request not allowed.']);
    return;
}

$contentLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
if ($contentLength !== '' && (!ctype_digit($contentLength) || (int) $contentLength > 1024)) {
    http_response_code(400);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Invalid request length.']);
    return;
}

RequestBody::limit(1024);
$raw = RequestBody::read();
$input = is_string($raw) ? json_decode($raw, true, 4) : null;
if (!is_array($input) || array_is_list($input)
    || array_diff_key($input, ['connector_id' => true, 'voice_id' => true, 'csrf_token' => true]) !== []
    || !is_int($input['connector_id'] ?? null) || $input['connector_id'] < 1
    || !is_string($input['voice_id'] ?? '')
    || preg_match('/^[a-zA-Z0-9_-]{0,128}$/D', (string) ($input['voice_id'] ?? '')) !== 1) {
    http_response_code(400);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Send a positive connector_id and optional valid voice_id.']);
    return;
}

$csrfToken = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!synthManagementCsrfValid($csrfToken)) {
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'The page expired. Reload it and try again.']);
    return;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
    require_once $enginePath . 'lib' . DIRECTORY_SEPARATOR . 'runtime_bootstrap.php';
    synthRuntimeBootstrap($enginePath, [
        'rotate_logs' => false,
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_tts_connector' => false,
        'load_player_name' => false,
        'seed_narrator' => false,
    ]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    $wav = SongPerformance::audition((int) $input['connector_id'], (string) ($input['voice_id'] ?? ''));
    http_response_code(200);
    if (!headers_sent()) {
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
    }
    echo $wav;
} catch (Throwable) {
    http_response_code(422);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['error' => 'Sample unavailable. Check the saved connector, global keys, voice ID, cooldown and daily limit.']);
}

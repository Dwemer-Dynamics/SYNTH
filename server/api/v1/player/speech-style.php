<?php

declare(strict_types=1);

// POST /api/v1/player/speech-style {csrf_token, player_guidance?, current_speech_style?}: the Player page's AI Generate
// (R13c). It writes one speech-style paragraph from the newest 200 player lines through the player's (or the profiles')
// LLM connector and answers the legacy generator's JSON ({"status": "success", ...} or {"status": "error", "message"});
// nothing is saved. A provider call, so it runs only when pressed: the edit API's write gate (LocalAccess, the management
// guard with origin evidence, "X-Synth-Request: edit-api") and the dashboard session token come first.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

$synthSpeechStyleAllowed = (static function (): bool {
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
        return false;
    }
    \Synth\Lib\RequestBody::limit(16384);
    $raw = \Synth\Lib\RequestBody::read();
    $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4) : null;
    if (!is_array($body) || array_diff(array_keys($body), ['csrf_token', 'player_guidance', 'current_speech_style']) !== []
        || !is_string($body['player_guidance'] ?? '') || !is_string($body['current_speech_style'] ?? '')) {
        synthApiRefuse(400, 'Send a JSON object with csrf_token and optional player_guidance and current_speech_style.', 'bad_body');
        return false;
    }
    if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
        synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
        return false;
    }
    session_write_close();

    return true;
})();
if ($synthSpeechStyleAllowed) {
    // The generator reads the same request body itself (php://input can be read again).
    require dirname(__DIR__, 3) . '/ui/cmd/action_player_generate_speech_style.php';
}

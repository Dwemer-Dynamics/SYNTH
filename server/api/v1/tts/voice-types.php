<?php

/**
 * Accepts the game's discovered voice types, reports which still lack stored .wav samples, and records
 * the manifest atomically when final is true (Initialize SYNTH).
 *
 * POST /api/v1/tts/voice-types
 *   Body: {"voice_types": string[], "final"?: bool, "unavailable"?: int, "load_order_hash"?: string}
 *   200:  {"ok": true, "missing": string[], "present": int, "total": int, "recorded": bool, "unavailable"?: int}
 */
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\TtsStudio\VoiceTypeManifest;

if (!isset($route, $method) || $route !== 'tts/voice-types' || $method !== 'POST') {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

(static function (): void {
    ini_set('display_errors', '0');
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }

    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }

    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/json') {
        synthApiRefuse(415, 'Send a JSON request.', 'unsupported_media_type');
        return;
    }

    $maxBytes = 524288;
    $bodyStatus = RequestBody::refusalStatus($_SERVER, $maxBytes);
    if ($bodyStatus !== null) {
        synthApiRefuse(
            $bodyStatus,
            $bodyStatus === 411 ? 'Content-Length is required' : 'The request body is too large',
            $bodyStatus === 411 ? 'length_required' : 'too_large'
        );
        return;
    }

    RequestBody::limit($maxBytes);
    $raw = RequestBody::read();
    if (!is_string($raw) || $raw === '') {
        synthApiRefuse(400, 'Expected a JSON object body.', 'invalid_json');
        return;
    }

    try {
        $payload = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        synthApiRefuse(400, 'Malformed JSON body.', 'invalid_json');
        return;
    }

    if (!is_array($payload) || array_is_list($payload)) {
        synthApiRefuse(400, 'Expected a JSON object body.', 'invalid_input');
        return;
    }

    $allowedKeys = ['voice_types', 'final', 'unavailable', 'load_order_hash'];
    if (array_diff(array_keys($payload), $allowedKeys) !== []) {
        synthApiRefuse(400, 'Unknown request field.', 'invalid_input');
        return;
    }

    if (!array_key_exists('voice_types', $payload) || !is_array($payload['voice_types'])) {
        synthApiRefuse(400, 'voice_types must be an array of voice identifiers.', 'invalid_input');
        return;
    }

    $final = $payload['final'] ?? false;
    if (!is_bool($final)) {
        synthApiRefuse(400, 'final must be a boolean.', 'invalid_input');
        return;
    }

    $unavailable = $payload['unavailable'] ?? 0;
    if (!is_int($unavailable) || $unavailable < 0 || $unavailable > VoiceTypeManifest::MAX_VOICE_TYPES) {
        synthApiRefuse(400, 'unavailable must be a non-negative integer.', 'invalid_input');
        return;
    }

    try {
        $voiceTypes = VoiceTypeManifest::normalizeIds($payload['voice_types']);
        $loadOrderHash = array_key_exists('load_order_hash', $payload)
            ? VoiceTypeManifest::normalizeLoadOrderHash($payload['load_order_hash'])
            : null;
    } catch (\InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid_input');
        return;
    }

    $enginePath = dirname(__DIR__, 3);
    try {
        $manifest = VoiceTypeManifest::forEngine($enginePath);
        $missing = $manifest->missing($voiceTypes);
        $total = count($voiceTypes);
        $present = $total - count($missing);

        $response = [
            'ok' => true,
            'missing' => $missing,
            'present' => $present,
            'total' => $total,
            'recorded' => $final,
        ];

        if ($final) {
            if ($loadOrderHash === null) {
                try {
                    synthRuntimeBootstrapIfNeeded($enginePath, [
                        'run_db_updates' => false,
                        'rotate_logs' => false,
                        'load_general_settings' => false,
                        'load_stt_connector' => false,
                        'load_tts_connector' => false,
                        'load_player_name' => false,
                        'throw_db_connection_errors' => true,
                    ]);
                    $loadOrderHash = VoiceTypeManifest::resolveLoadOrderHash(\Synth\Bootstrap::db());
                } catch (\Throwable) {
                    $loadOrderHash = null;
                }
            }
            $manifest->record($voiceTypes, $unavailable, $loadOrderHash);
            $response['unavailable'] = $unavailable;
        }

        synthApiSend(200, $response);
    } catch (\Throwable $error) {
        Logger::log(Logger::ERROR, 'VoiceTypesApi', 'voice_types_failed (' . $error::class . ')');
        synthApiRefuse(503, 'Voice type manifest is unavailable.', 'unavailable');
    }
})();

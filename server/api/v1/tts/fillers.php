<?php

/** Guard Studio library edits, voice inspection and explicit clip requests. */

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\CharacterManager\FillerVoices;

if (($route ?? '') !== 'tts/fillers' || !in_array($method ?? '', ['GET', 'POST'], true)) {
    http_response_code(404);
    return;
}
require_once dirname(__DIR__, 3).'/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3).'/lib/RequestBody.php';

$write = $method === 'POST';
if (synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
    || ($write && (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))) {
    synthApiRefuse(403, 'Request not allowed.', 'forbidden');
    return;
}
if ($_GET !== []) {
    synthApiRefuse(400, 'Unexpected query parameters.', 'invalid_input');
    return;
}
$input = [];
if ($write) {
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        synthApiRefuse(415, 'Send JSON.', 'unsupported_media_type');
        return;
    }
    if (!synthManagementCsrfValid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
        return;
    }
    session_write_close();
    RequestBody::limit(2048);
    $raw = RequestBody::read();
    $input = is_string($raw) ? json_decode($raw, true, 4) : null;
    if (!is_array($input) || array_is_list($input) || !is_string($input['action'] ?? null)) {
        synthApiRefuse(400, 'Send a single filler action.', 'invalid_input');
        return;
    }
}
try {
    $enginePath = dirname(__DIR__, 3).DIRECTORY_SEPARATOR;
    \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
    synthRuntimeBootstrapIfNeeded($enginePath, [
        'run_db_updates' => false, 'load_tts_connector' => false, 'rotate_logs' => false,
        'load_stt_connector' => false, 'seed_narrator' => false,
    ]);
    synthApiSend(200, ['ok' => true] + FillerVoices::studio($input));
} catch (DomainException $error) {
    $messages = [
        'filler_changed' => 'The line or voice changed. Reload before trying again.',
        'duplicate_filler' => 'This line already exists.',
        'invalid_filler' => 'Use plain text with at least one letter and at most 64 UTF-8 bytes.',
        'voice_missing' => 'Use a supported profile and one local WAV named exactly for the voice ID. Remove ambiguous aliases.',
        'actor_missing' => 'This NPC is unavailable in the loaded save.',
        'cache_miss' => 'No usable cached clip. Check the selected voice again.',
        'clip_unusable' => 'No usable clip. Check the connector or try a shorter line.',
        'clip_too_long' => 'Cached clip exceeds three seconds. Shorten the custom line or choose another line.',
        'cache_invalid' => 'Cached audio is unusable. Choose another line or voice.',
        'busy' => 'Another voice request is in progress.',
    ];
    $code = isset($messages[$error->getMessage()]) ? $error->getMessage() : 'invalid_input';
    synthApiRefuse(match ($code) {
        'filler_changed', 'duplicate_filler', 'cache_miss' => 409,
        'busy' => 429,
        default => 422,
    }, $messages[$code] ?? 'Invalid filler action.', $code);
} catch (Throwable) {
    synthApiRefuse(503, 'Filler Voices unavailable. Check the database update and voice settings.', 'unavailable');
}

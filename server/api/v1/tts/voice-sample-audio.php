<?php

declare(strict_types=1);

// POST /api/v1/tts/voice-sample-audio: the stored sample of ONE voice, as audio/wav, for TTS Studio's Play sample.
// Body: {"csrf_token": "...", "voice_id": "<id>"} (JSON, at most 4096 bytes). A management route like the voice sample
// list: the management guard (Host allowlist, same-origin evidence) and the dashboard session token are both required.
// It is POST so a cross-site page cannot read the recording. It reads data/voices/<voice_id>.wav only (no link, at most
// VoiceSampleStore::MAX_SAMPLE_BYTES, a RIFF/WAVE header) and writes nothing. No provider is contacted.

use Synth\Managers\TtsStudio\VoiceSampleStore;

require_once __DIR__ . '/../../../lib/autoload.php';
require_once __DIR__ . '/../../../lib/management_request_guard.php';
require_once __DIR__ . '/../../../lib/RequestBody.php';

/** Sends a fixed-text JSON error and ends the request. */
function synthVoiceSampleAudioFail(int $status, string $code, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($status === 403) {
        header('Vary: Host, Origin, Referer, Sec-Fetch-Site');
    }
    if ($status === 405) {
        header('Allow: POST');
    }
    echo json_encode(['ok' => false, 'code' => $code, 'error' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

$refusal = synthManagementRequestRefusal($_SERVER, 'browser');
if ($refusal !== null) {
    synthVoiceSampleAudioFail(403, 'forbidden', $refusal);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    synthVoiceSampleAudioFail(405, 'method_not_allowed', 'Use POST.');
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    synthVoiceSampleAudioFail(415, 'unsupported_media_type', 'Send a JSON request.');
}
$raw = \Synth\Lib\RequestBody::read();
$request = is_string($raw) ? json_decode($raw, true, 4) : null;
if (!is_array($request) || array_is_list($request) || array_diff(array_keys($request), ['csrf_token', 'voice_id'])) {
    synthVoiceSampleAudioFail(400, 'invalid_input', 'Send a JSON object with voice_id.');
}
if (!synthManagementCsrfValid($request['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
    synthVoiceSampleAudioFail(403, 'csrf', 'The page expired. Reload it and try again.');
}
session_write_close();

$voice = $request['voice_id'] ?? null;
if (!VoiceSampleStore::isValidId($voice)) {
    synthVoiceSampleAudioFail(400, 'invalid_input', 'Invalid voice_id.');
}
$path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'voices' . DIRECTORY_SEPARATOR . $voice . '.wav';
if (is_link($path) || !is_file($path)) {
    synthVoiceSampleAudioFail(404, 'unknown_sample', 'This voice has no stored sample.');
}
$size = (int) @filesize($path);
$audio = $size > 44 && $size <= VoiceSampleStore::MAX_SAMPLE_BYTES ? @file_get_contents($path) : false;
if (!is_string($audio) || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
    synthVoiceSampleAudioFail(422, 'unreadable_sample', 'The stored sample is not a readable WAV file.');
}

http_response_code(200);
header('Content-Type: audio/wav');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . strlen($audio));
echo $audio;

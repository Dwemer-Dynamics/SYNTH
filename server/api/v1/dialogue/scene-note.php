<?php

declare(strict_types=1);

use Synth\Api\V1\LegacyEntry;
use Synth\Lib\LocalAccess;
use Synth\Managers\ContextManager\SceneNote;

require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/managers/ContextManager/SceneNote.php';

// POST /api/v1/dialogue/scene-note: the player's scene note from the in-game chat panel.
// Each read, save or clear names playthrough_id, session_id, generation and context_request_id.
// Only scene.note.save includes text (1 to 500 characters).
// Answer {"type":"scene.note","text":string|null,"expires_in":seconds}.
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    synthApiRefuse(415, 'Send JSON');
    return;
}
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    [$input, $db] = LegacyEntry::readSmallRequest(['scene.note.read', 'scene.note.save', 'scene.note.clear'], 4096);
    synthApiSend(200, ['ok' => true] + SceneNote::handle($db, $input, time()));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid scene note request', 'invalid_request');
} catch (\DomainException) {
    synthApiRefuse(409, 'The loaded game is no longer active', 'session_not_active');
} catch (\Throwable $error) {
    error_log('[scene-note] request failed: ' . get_class($error));
    synthApiRefuse(503, 'The scene note is unavailable', 'unavailable');
}

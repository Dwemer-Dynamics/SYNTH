<?php

declare(strict_types=1);

use Synth\Api\V1\LegacyEntry;
use Synth\Managers\ContextManager\SceneNote;

require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/managers/ContextManager/SceneNote.php';

// POST /api/v1/dialogue/scene-note: the player's scene note from the in-game chat panel.
// Body {"type":"scene.note.read"|"scene.note.save"|"scene.note.clear","playthrough_id","session_id","text"?(save only, 1-500)}.
// Answer {"type":"scene.note","text":string|null,"expires_in":seconds}.
header('Cache-Control: no-store');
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

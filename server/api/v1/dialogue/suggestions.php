<?php

declare(strict_types=1);

use Synth\Api\V1\LegacyEntry;
use Synth\Lib\LocalAccess;
use Synth\Managers\Conversation\AutoChatSuggestions;

require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/managers/Conversation/AutoChatSuggestions.php';

// One explicit local request for two possible lines. Never starts a turn.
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
    [$input, $db] = LegacyEntry::readSmallRequest('chat.suggestions.v1', 4096);
    synthApiSend(200, ['ok' => true] + AutoChatSuggestions::handle($db, $input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid suggestion request', 'invalid_request');
} catch (\DomainException) {
    synthApiRefuse(409, 'The loaded game is no longer active', 'session_not_active');
} catch (\Throwable $error) {
    error_log('[suggestions] request failed: ' . get_class($error));
    synthApiRefuse(503, 'The suggestion is unavailable', 'unavailable');
}

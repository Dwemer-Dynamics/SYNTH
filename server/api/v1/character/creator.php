<?php

// POST /api/v1/character/creator is the in-game Create Character menu (CharacterCreator). Native menu only: no browser,
// proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\CharacterManager\CharacterCreator;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > 65536 || !str_starts_with(ltrim($body), '{')) {
        throw new \InvalidArgumentException();
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'character.creator') {
        throw new \InvalidArgumentException();
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, CharacterCreator::createDefault()->handle($input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid character request');
} catch (\DomainException $refused) {
    // The manager's refusals are fixed player-facing sentences.
    synthApiRefuse(409, $refused->getMessage(), 'refused');
} catch (\Throwable) {
    synthApiRefuse(503, 'Create Character is unavailable. Check your server connection.');
}

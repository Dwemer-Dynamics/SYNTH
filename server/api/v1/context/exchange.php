<?php

// POST /api/v1/context/exchange is a native menu operation. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ActionsManager\PlayerExchange;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > 2048 || !str_starts_with(ltrim($body), '{')) {
        throw new \InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    // A flat request has exactly one member per decoded key.
    if (preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"\s*:/', $body) !== count($input)) {
        throw new \InvalidArgumentException();
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, PlayerExchange::read($input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid exchange request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Exchange unavailable for this target');
} catch (\Throwable) {
    synthApiRefuse(503, 'Exchange unavailable');
}

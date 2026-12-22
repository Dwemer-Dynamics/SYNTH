<?php

// POST /api/v1/bgl/action is a native menu write: Run now, Remove or Enrol from the in-game roster. No browser, proxy or
// remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\BglManager\BglPageAction;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > 1024 || !str_starts_with(ltrim($body), '{')) {
        throw new \InvalidArgumentException();
    }
    $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    // A flat request has exactly one member per decoded key.
    if (!is_array($input) || preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"\s*:/', $body) !== count($input)) {
        throw new \InvalidArgumentException();
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, BglPageAction::apply($input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid Background Life action');
} catch (\DomainException) {
    synthApiRefuse(409, 'Background Life action unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Background Life unavailable');
}

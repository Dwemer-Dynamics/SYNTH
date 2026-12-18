<?php

// POST /api/v1/settings/known is a native menu read. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\NativeKnown;
use Synth\Managers\ConfigManager\NativeKnownCodec;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || $_GET !== []) {
        throw new \InvalidArgumentException();
    }
    $input = NativeKnownCodec::parse($body);
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    // The paired decoder compares canonical bytes. synthApiSend adds a trailing newline.
    $reply = NativeKnownCodec::encode($input, NativeKnown::read($input));
    header('Content-Type: application/json; charset=utf-8');
    echo $reply;
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid settings request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Known NPCs unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Known NPCs unavailable');
}

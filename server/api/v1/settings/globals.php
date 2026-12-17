<?php

// POST /api/v1/settings/globals is a native menu operation. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\NativeGlobals;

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
    $input = NativeGlobals::parse($body);
    require_once dirname(__DIR__, 3) . '/lib/SameOriginRequest.php';
    $save = $input['type'] === 'settings.globals.save.v1';
    $edit = ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') === 'edit-api'
        && LocalAccess::allows($_SERVER) && \Synth\Lib\SameOriginRequest::refusal($_SERVER, true) === null;
    if ($save && !$edit) {
        synthApiRefuse(403, 'Direct management request required', 'invalid_origin');
        return;
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, $save ? NativeGlobals::save($input) : NativeGlobals::read(
        $input, $edit, ($_SERVER['HTTP_X_SYNTH_GLOBALS_FAVORITES'] ?? '') === 'positions-v1'
    ));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid settings request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Global settings unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Global settings unavailable');
}

<?php

// POST /api/v1/settings/catalog serves dynamic Global Settings catalog, Profile inline connectors / presets /
// Copy To All, Extended NPC Editor details, and Faction sync status for the in-game Settings view.
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\NativeSettingsCatalog;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allows($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || $_GET !== []) {
        throw new \InvalidArgumentException();
    }
    $input = NativeSettingsCatalog::parse($body);
    require_once dirname(__DIR__, 3) . '/lib/SameOriginRequest.php';
    if (NativeSettingsCatalog::isWrite((string) $input['op'])) {
        if (($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
            || \Synth\Lib\SameOriginRequest::refusal($_SERVER, true) !== null) {
            synthApiRefuse(403, 'Direct management request required', 'invalid_origin');
            return;
        }
    }
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, [
        'run_db_updates' => false,
        'rotate_logs' => false,
        'load_stt_connector' => false,
        'throw_db_connection_errors' => true,
    ]);
    Database::boot(\Synth\Bootstrap::db());
    synthApiSend(200, NativeSettingsCatalog::handle($input));
} catch (\InvalidArgumentException | \JsonException $error) {
    synthApiRefuse(400, $error->getMessage() !== '' ? $error->getMessage() : 'Invalid settings catalog request');
} catch (\DomainException $error) {
    synthApiRefuse(409, $error->getMessage() !== '' ? $error->getMessage() : 'Settings catalog operation refused');
} catch (\Throwable) {
    synthApiRefuse(503, 'Settings catalog unavailable');
}

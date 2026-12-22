<?php

// POST /api/v1/settings/profiles handles native inspection, model choices and the profile editor. No browser, proxy or remote dashboard session.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\NativeModels;
use Synth\Managers\ConfigManager\NativeProfileEditor;
use Synth\Managers\ConfigManager\NativeProfiles;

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
    $models = ($_SERVER['HTTP_X_SYNTH_MODELS'] ?? '') === 'selection-v1';
    $editor = ($_SERVER['HTTP_X_SYNTH_PROFILE_EDITOR'] ?? '') === 'editor-v1';
    if ($models && $editor) {
        throw new \InvalidArgumentException();
    }
    if ($models || $editor) {
        require_once dirname(__DIR__, 3) . '/lib/SameOriginRequest.php';
        if (($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api' || !LocalAccess::allows($_SERVER)
            || \Synth\Lib\SameOriginRequest::refusal($_SERVER, true) !== null) {
            synthApiRefuse(403, 'Direct management request required', 'invalid_origin');
            return;
        }
    }
    $input = $editor ? NativeProfileEditor::parse($body) : ($models ? NativeModels::parse($body) : NativeProfiles::parse($body));
    $root = dirname(__DIR__, 3);
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false, 'load_stt_connector' => false,
        'throw_db_connection_errors' => true]);
    synthApiSend(200, $editor ? NativeProfileEditor::exchange($input)
        : ($models ? NativeModels::exchange($input) : NativeProfiles::read($input)));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid settings request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Profiles unavailable for this load');
} catch (\Throwable) {
    synthApiRefuse(503, 'Profiles unavailable');
}

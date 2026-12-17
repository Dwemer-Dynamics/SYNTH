<?php

// Dashboard Common stars are independent of Save All, presets and native menu grants.
declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ConfigManager\FavoriteSettings;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$root = dirname(__DIR__, 3);
require_once $root . '/lib/management_request_guard.php';

$write = $method === 'POST';
if (synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
    || ($write && (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))) {
    synthApiRefuse(403, 'Request not allowed', 'forbidden');
    return;
}

try {
    if ($_GET !== []) {
        throw new \InvalidArgumentException();
    }
    if ($write) {
        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
        if ($type !== 'application/json') {
            synthApiRefuse(415, 'JSON required');
            return;
        }
        $input = FavoriteSettings::parse(RequestBody::read() ?: '');
    }
    require_once $root . '/lib/runtime_bootstrap.php';
    synthRuntimeConnectDatabase($root);
    $settings = new FavoriteSettings();
    $snapshot = $write ? $settings->set($input['expected'], $input['key'], $input['favorite']) : $settings->read();
    synthApiSend(200, ['ok' => true] + $snapshot);
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid favorite settings request', 'invalid_value');
} catch (\DomainException) {
    synthApiRefuse(409, 'Reload favorites and reapply the change', 'stale_revision');
} catch (\Throwable) {
    synthApiRefuse(503, 'Favorite settings unavailable', 'unavailable');
}

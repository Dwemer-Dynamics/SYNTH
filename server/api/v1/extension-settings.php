<?php

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\ExtensionManager\ExtensionSettings;
use Synth\Managers\ExtensionManager\ExtensionState;

require_once dirname(__DIR__, 2).'/lib/management_request_guard.php';

(static function (string $route, string $method): void {
    if (!LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', $method === 'POST') !== null
        || ($method === 'POST' && ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if (!preg_match('#^extensions/([^/]+)/settings$#D', $route, $match)) {
        synthApiRefuse(404, 'Route not found');
        return;
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }

    $root = dirname(__DIR__, 2);
    foreach (['Hooks', 'ManifestValidator', 'ExtensionState', 'ExtensionSettings'] as $class) {
        require_once $root.'/managers/ExtensionManager/'.$class.'.php';
    }
    $editor = new ExtensionSettings($root);
    try {
        if ($method === 'POST') {
            $status = RequestBody::refusalStatus($_SERVER, 4096);
            if ($status !== null) {
                synthApiRefuse($status, 'Invalid request length');
                return;
            }
            if (!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD', $_SERVER['CONTENT_TYPE'] ?? '')) {
                synthApiRefuse(415, 'JSON required');
                return;
            }
            RequestBody::limit(4096);
            $json = RequestBody::read();
            if ($json === false || strlen($json) !== (int) $_SERVER['CONTENT_LENGTH']) {
                synthApiRefuse(400, 'Invalid request length');
                return;
            }
            try {
                $body = ExtensionState::decodeObject($json);
            } catch (\JsonException) {
                synthApiRefuse(400, 'Invalid JSON object');
                return;
            }
            $extension = $editor->save($match[1], $body);
        } else {
            $extension = $editor->read($match[1]);
        }
        synthApiSend(200, ['ok' => true, 'extension' => $extension]);
    } catch (\OutOfBoundsException) {
        synthApiRefuse(404, 'Settings unavailable', 'settings_unavailable');
    } catch (\DomainException) {
        synthApiRefuse(409, 'Reload settings before saving', 'settings_conflict');
    } catch (\InvalidArgumentException) {
        synthApiRefuse(422, 'Invalid settings changes', 'settings_invalid');
    } catch (\Throwable) {
        synthApiRefuse(500, 'Settings request failed', 'settings_failed');
    }
})($route, $method);

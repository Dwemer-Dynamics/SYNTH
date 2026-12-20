<?php

// Admit direct dashboard requests and local Core callbacks before extension routing.

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\AssistantManager\AssistantRelay;
use Synth\Managers\AssistantManager\CoreClient;

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';

(static function (string $action, string $method): void {
    $callback = $action === 'tool';
    $header = $_SERVER['HTTP_X_DWEMERDISTRO_TOKEN'] ?? '';
    if ($method !== 'POST' || !LocalAccess::isDirectLoopbackClient($_SERVER)
        || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json'
        || ($callback ? (isset($_SERVER['HTTP_ORIGIN']) || isset($_SERVER['HTTP_SEC_FETCH_SITE']) || $header === '')
            : (!isset($_SERVER['HTTP_ORIGIN']) || $header !== '' || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'distro-assistant'
                || synthManagementRequestRefusal($_SERVER, 'browser', true, []) !== null))) {
        synthApiRefuse(403, 'Assistant request denied');
        return;
    }
    RequestBody::limit(16384);
    $status = RequestBody::refusalStatus($_SERVER, 16384);
    if ($status !== null) {
        synthApiRefuse($status, 'Invalid body size');
        return;
    }
    $raw = RequestBody::read();
    if (!is_string($raw) || strlen($raw) !== (int) $_SERVER['CONTENT_LENGTH']
        || !is_object($body = json_decode($raw, false, 8))) {
        synthApiRefuse(400, 'Expected a JSON object');
        return;
    }
    try {
        $token = CoreClient::token();
        $relay = new AssistantRelay($token, static fn(string $path, ?array $data = null): array =>
            CoreClient::request($token, $path, $data));
        synthApiSend(200, $relay->handle($action, $body, $header));
    } catch (Throwable) {
        if ($callback) {
            synthApiSend(200, ['success' => false, 'text' => 'SYNTH refused this call.']);
            return;
        }
        synthApiRefuse(503, 'Assistant unavailable. Check pairing and the selected engine in DwemerDistro.');
    }
})(substr($route, strlen('assistant/')), $method);

<?php

/**
 * The Animations page's Enabled switches (managers/DialogueManager/GestureCatalog); included by routes.php.
 *
 * - PATCH edit/gesture-variants/enabled {key, enabled} -> {key, enabled, chosen}
 *   key is a cue of the catalog; chosen says the switch now differs from the stock setting. 404 for an unknown cue.
 *
 * Gates: the edit API's write gate (allowed host, LocalAccess, same-origin and "X-Synth-Request: edit-api"). A database
 * failure answers 500 and logs only the exception class.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if ($method !== 'PATCH') {
        header('Allow: PATCH');
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
        || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
        || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api')) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    \Synth\Lib\RequestBody::limit(4096);
    $raw = \Synth\Lib\RequestBody::read();
    $body = is_string($raw) ? json_decode($raw, true, 4) : null;
    if ($_GET !== [] || !is_array($body) || count($body) !== 2
        || !is_string($body['key'] ?? null) || !is_bool($body['enabled'] ?? null)) {
        synthApiRefuse(400, 'Send {"key": "<gesture>", "enabled": true or false}.', 'invalid');
        return;
    }
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $result = \Synth\Managers\DialogueManager\GestureCatalog::setEnabled($body['key'], $body['enabled']);
    } catch (\Synth\Core\DbManager\Editor\EditError $refused) {
        synthApiRefuse($refused->getStatus(), $refused->getMessage(), $refused->errorCode());
        return;
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'gesture-variants', 'switch failed: ' . get_class($error));
        synthApiRefuse(500, 'The gesture could not be changed.', 'internal');
        return;
    }
    synthApiSend(200, ['ok' => true] + $result);
})((string) $method);

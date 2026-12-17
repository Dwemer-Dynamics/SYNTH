<?php

declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Core\DbManager\Editor\AssistantCatalogue;
use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\AssistantManager\AssistantEditor;
use Synth\Managers\AssistantManager\AssistantSettings;
use Synth\Managers\ConfigManager\ConfigManager;

if (($route ?? '') !== 'assistant/settings' || !in_array($method ?? '', ['GET', 'PATCH'], true)) {
    http_response_code(404);
    return;
}

require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

$write = $method === 'PATCH';
if (synthManagementRequestRefusal($_SERVER, 'browser', $write) !== null
    || !LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
    || ($write && (empty($_SERVER['HTTP_ORIGIN']) || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'))) {
    synthApiRefuse(403, 'Request not allowed.', 'forbidden');
    return;
}
if (!synthManagementCsrfValid($_SERVER['HTTP_X_SYNTH_CSRF'] ?? null)) {
    synthApiRefuse(403, 'The page expired. Reload to edit assistant settings.', 'csrf');
    return;
}
session_write_close();
if ($_GET !== []) {
    synthApiRefuse(400, 'This route takes no query options.', 'unknown_parameter');
    return;
}

$patch = null;
if ($write) {
    if (!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD', $_SERVER['CONTENT_TYPE'] ?? '')) {
        synthApiRefuse(415, 'Send JSON.', 'content_type');
        return;
    }
    RequestBody::limit(8192);
    $raw = RequestBody::read();
    if (!is_string($raw) || strlen($raw) > 8192 || !is_array($patch = json_decode($raw, true, 4)) || array_is_list($patch)) {
        synthApiRefuse(400, 'Send an assistant settings object.', 'bad_body');
        return;
    }
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $editor = new AssistantEditor(
        new AssistantSettings(ConfigManager::shared()),
        new AssistantCatalogue(Database::getEntityManager()->getConnection())
    );
    $result = $editor->open($patch);
    if ($result === null) {
        synthApiRefuse(409, 'Settings or connectors changed. Copy your drafts and reload before saving.', 'stale');
        return;
    }
    synthApiSend(200, ['ok' => true] + $result);
} catch (InvalidArgumentException) {
    synthApiRefuse(400, 'Check the assistant settings and choose only available connectors.', 'invalid');
} catch (Throwable) {
    synthApiRefuse(500, 'Could not confirm assistant settings.', 'internal');
}

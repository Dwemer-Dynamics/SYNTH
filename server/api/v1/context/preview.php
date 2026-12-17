<?php

// Read the last delivered NPC's public profile for Global Settings. Drafts stay in the browser.
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Managers\PromptManager\PromptPreview;

require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

if (!isset($route, $method) || $method !== 'GET' || $route !== 'context/preview') {
    http_response_code(404);
    return;
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
    synthApiRefuse(403, 'Request not allowed', 'forbidden');
    return;
}
if ($_GET !== []) {
    synthApiRefuse(400, 'No query options allowed.', 'unknown_parameter');
    return;
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
        'run_db_updates' => false, 'load_general_settings' => false,
        'load_stt_connector' => false, 'rotate_logs' => false,
    ]);
    Database::boot(\Synth\Bootstrap::db());
    synthApiSend(200, ['ok' => true, 'preview' => PromptPreview::read()]);
} catch (\Throwable) {
    synthApiRefuse(503, 'Preview unavailable.', 'unavailable');
}

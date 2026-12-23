<?php

// Read the last delivered NPC's public profile (or ?npc=<id>'s) for Global Settings. Drafts stay in the browser.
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
if (array_diff_key($_GET, ['npc' => 1]) !== []) {
    synthApiRefuse(400, 'Only npc is allowed.', 'unknown_parameter');
    return;
}
$npc = $_GET['npc'] ?? null;
if ($npc !== null && (!is_string($npc) || !preg_match('/^[1-9][0-9]{0,9}$/D', $npc))) {
    synthApiRefuse(400, 'Choose an NPC from the list.', 'invalid_parameter');
    return;
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), [
        'run_db_updates' => false, 'load_general_settings' => false,
        'load_stt_connector' => false, 'rotate_logs' => false,
    ]);
    Database::boot(\Synth\Bootstrap::db());
    synthApiSend(200, ['ok' => true, 'preview' => PromptPreview::read($npc === null ? null : (int) $npc), 'speakers' => PromptPreview::speakers()]);
} catch (\Throwable) {
    synthApiRefuse(503, 'Preview unavailable.', 'unavailable');
}

<?php

/**
 * Tells the game whether Interact and its free-text box are on, and the bounds it applies.
 *
 * GET /api/v1/interact/config
 *
 * Reads the global INTERACT_* settings. Requires X-Synth-Request. The response is not cached.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Managers\ConfigManager\ConfigManager;

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!LocalAccess::allows($_SERVER)) {
    synthApiSend(403, ['error' => 'local_access_required']);
    return;
}

if (trim((string) ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '')) === '') {
    synthApiSend(403, ['error' => 'missing_request_header']);
    return;
}

try {
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $settings = ConfigManager::shared()->effectiveMany([
        'INTERACT_ENABLED',
        'INTERACT_FREETEXT',
        'INTERACT_MAX_RANGE',
        'INTERACT_MAX_STEPS',
        'INTERACT_NPC_REACTION',
    ]);
    synthApiSend(200, [
        'type' => 'interact.config',
        'enabled' => ($settings['INTERACT_ENABLED'] ?? true) === true,
        'freetext' => ($settings['INTERACT_FREETEXT'] ?? true) === true,
        'max_range' => (int) ($settings['INTERACT_MAX_RANGE'] ?? 0),
        'max_steps' => (int) ($settings['INTERACT_MAX_STEPS'] ?? 5),
        'npc_reaction' => ($settings['INTERACT_NPC_REACTION'] ?? true) === true,
    ]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractConfig', $exception->getMessage());
    synthApiSend(503, ['error' => 'Interact settings are unavailable.']);
}

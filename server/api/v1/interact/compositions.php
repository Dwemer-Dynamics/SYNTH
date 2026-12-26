<?php

/**
 * Lists the code-owned Interact compositions the game may offer.
 *
 * GET /api/v1/interact/compositions
 *
 * The list is one validated projection of the shipped recipes and any stored overrides.
 * Narration is omitted. Requires X-Synth-Request. The response is not cached.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Managers\InteractManager\InteractCompositions;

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
    synthApiSend(200, InteractCompositions::catalog());
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractComposition', $exception->getMessage());
    synthApiSend(503, ['error' => 'Interact compositions are unavailable.']);
}

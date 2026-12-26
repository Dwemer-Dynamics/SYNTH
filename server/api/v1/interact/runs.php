<?php

/**
 * Admits one player-initiated Interact composition run.
 *
 * POST /api/v1/interact/runs
 *
 * The body is at most 4 KiB. Requires X-Synth-Request. A request already stored for this session is
 * answered from that row before today's composition is read. An exact match answers duplicate.
 * This route does not execute an effect or write context.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\InteractManager\InteractRuns;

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
    $body = RequestBody::read();
    if ($body === false || strlen($body) > InteractRuns::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The interact run is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException('The interact run must be a JSON object.');
    }
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $result = InteractRuns::admit($input);
    synthApiSend($result['status'], $result['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    synthApiSend(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractRun', $exception->getMessage());
    synthApiSend(503, ['error' => 'Interact runs are unavailable.']);
}

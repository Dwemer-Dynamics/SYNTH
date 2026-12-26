<?php

/**
 * Plans one action the player describes in their own words and stores it as an Interact run.
 *
 * POST /api/v1/interact/plan
 *
 * The body is at most 32 KiB. Requires X-Synth-Request. A request already stored for this session
 * is answered from that row, as duplicate. Otherwise InteractPlanner asks the planner model outside
 * any transaction, drops every step the effect registry refuses, and stores the rest as an ordinary
 * run (composition synth:freetext, rev 1). An empty plan answers steps []. 409 names
 * interact_disabled, rate_limited, inactive_playthrough, interact_session_mismatch or
 * interact_run_mismatch; a model failure is logged and answers 503 planner_unavailable.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\InteractManager\InteractPlanner;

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
    if ($body === false || strlen($body) > InteractPlanner::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The interact plan is missing or too large.');
    }
    $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException('The interact plan must be a JSON object.');
    }
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $result = InteractPlanner::plan($input);
    synthApiSend($result['status'], $result['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    synthApiSend(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractPlan', $exception->getMessage());
    synthApiSend(503, ['error' => 'planner_unavailable']);
}

<?php

declare(strict_types=1);

/**
 * Request Logs' Compare (ui/assets/request-logs.js): one recorded request sent again to another LLM connector, and the
 * original next to its replays.
 *
 * - POST /api/v1/edit/llm-request-log/{id}/replay {csrf_token, connector_id}: one provider call through
 *   LlmRequestReplayer, the engine of `bin/llm-request-log.php replay`. The answer is only a new core_llm_request_log row
 *   whose replay_of_id is {id}; it is never queued for the game, voiced, or written to history, events or memory.
 *   200 {ok, replay: {replay_log_id, replay_of, status, reply, body_matches, error}}; 502 when the call left no row.
 *   409 not_replayable: no recorded provider body, cut for size, itself a replay, already 12 replays, or an action call
 *   on a stateful driver; 409 connector_unusable: the connector is not configured (ConnectorReadiness); 429 busy while
 *   another replay runs; 404 for an unknown request or connector.
 * - GET /api/v1/edit/llm-request-log/{id}/comparison: {ok, original_id, max_replays, items}, the original and its replays,
 *   oldest first, each with its connector, model, outcome and reply. A replay's id answers for its original.
 *
 * Gates: the edit API's (the dashboard's management guard with origin evidence; a POST also needs LocalAccess, the header
 * "X-Synth-Request: edit-api" and the dashboard session token). Only the player's click sends a request; there is no batch
 * or automatic mode. Answers carry fixed texts; a failure logs only its class.
 */

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Dao\LlmRequestLogDao;
use Synth\Core\DbManager\Editor\ConnectorReadiness;
use Synth\Core\DbManager\Editor\EditError;
use Synth\Drivers\Llm\Logging\LlmRequestReplayer;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function () use ($route, $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    if (preg_match('#^edit/llm-request-log/([1-9][0-9]{0,17})/(replay|comparison)$#D', (string) $route, $match) !== 1) {
        synthApiRefuse(404, 'Route not found', 'not_found');
        return;
    }
    $id = (int) $match[1];
    $replay = $match[2] === 'replay';
    $allowed = $replay ? ['POST'] : ['GET', 'HEAD'];
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        synthApiRefuse(405, 'Method not allowed');
        return;
    }
    if (PHP_SAPI !== 'cli' && ($replay
        ? !\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || synthManagementRequestRefusal($_SERVER, 'browser', true) !== null
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'edit-api'
        : synthManagementRequestRefusal($_SERVER, 'browser') !== null)) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query parameters.', 'unknown_parameter');
        return;
    }
    $connectorId = null;
    if ($replay) {
        \Synth\Lib\RequestBody::limit(4096);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) && str_starts_with(ltrim($raw), '{') ? json_decode($raw, true, 4) : null;
        if (!is_array($body) || array_diff(array_keys($body), ['csrf_token', 'connector_id']) !== []
            || !is_int($body['connector_id'] ?? null) || $body['connector_id'] < 1 || $body['connector_id'] > 2147483647) {
            synthApiRefuse(400, 'Send a JSON object with csrf_token and connector_id.', 'bad_body');
            return;
        }
        if (!synthManagementCsrfValid($body['csrf_token'] ?? null)) {
            synthApiRefuse(403, 'The page expired. Reload it and try again.', 'csrf');
            return;
        }
        $connectorId = $body['connector_id'];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    $lock = null;
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $dao = LlmRequestLogDao::current();
        $entry = $dao->find($id);
        if ($entry === null) {
            synthApiRefuse(404, 'No logged request has this id.', 'record_not_found');
            return;
        }

        if (!$replay) {
            $originalId = $entry->getReplayOfId() ?? $id;
            $items = $dao->comparison($originalId, LlmRequestReplayer::MAX_REPLAYS + 1);
            synthApiSend(200, ['ok' => true, 'original_id' => $originalId, 'max_replays' => LlmRequestReplayer::MAX_REPLAYS, 'items' => $items]);
            return;
        }

        $readiness = ConnectorReadiness::createDefault(
            \Synth\Core\DbManager\Database::getEntityManager()->getConnection(),
            new \Synth\Core\DbManager\Dao\ApiBadgeDao(\Synth\Bootstrap::db())
        );
        try {
            $connector = $readiness->inspect('llm', $connectorId);
        } catch (EditError) {
            synthApiRefuse(404, 'No LLM connector has this id.', 'connector_not_found');
            return;
        }
        if (($connector['readiness']['status'] ?? '') !== ConnectorReadiness::CONFIGURED) {
            synthApiRefuse(409, 'This connector is not ready to use. Finish its setup on the Connectors page.', 'connector_unusable');
            return;
        }

        // One replay at a time on this machine, so two clicks cannot pass the replay cap together.
        $lock = @fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth-llm-replay.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            synthApiRefuse(429, 'Another comparison is running. Wait for it to finish.', 'busy');
            return;
        }
        $replayer = new LlmRequestReplayer($dao, new \Synth\Core\DbManager\Connectors\LLMConnector());
        try {
            $result = $replayer->replay($id, $connectorId);
        } catch (\DomainException $refused) {
            synthApiRefuse(409, $refused->getMessage(), 'not_replayable');
            return;
        }
        if ($result['replay_log_id'] === null) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'edit', 'llm replay left no row: ' . (string) ($result['error'] ?? 'unlogged'));
            synthApiRefuse(502, 'The connector could not be reached. Nothing was recorded.', 'replay_failed');
            return;
        }
        synthApiSend(200, ['ok' => true, 'replay' => $result]);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'edit', 'llm request ' . ($replay ? 'replay' : 'comparison') . ' failed: ' . get_class($error));
        synthApiRefuse(500, $replay ? 'The replay could not be completed.' : 'The comparison could not be read.', 'edit_failed');
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
})();

<?php

declare(strict_types=1);

/**
 * Serves POST /api/v1/mcp: the Model Context Protocol endpoint for an AI agent on this machine (managers/McpAdapter).
 *
 * api/index.php requires this script before the extension hooks run, so no extension filter sees the request or its
 * answer. Access follows the local administrator's policy (bin/mcp-access.php). One JSON-RPC message per request, one
 * JSON answer; GET and DELETE are 405 because there is no event stream and no session. Tool calls are turned into edit
 * API routes and read-only server log reads by McpTools; nothing here reads or writes data itself.
 *
 *   200  a JSON-RPC answer (tool refusals included, as results marked isError)
 *   202  a notification or a response was accepted; no body
 *   400  not one JSON-RPC message, or an unsupported MCP-Protocol-Version
 *   403  not a direct loopback caller naming this machine, or sent by a page of another site
 *   404  the endpoint is switched off, or its policy cannot be read
 *   405, 411, 413, 415  wrong method, no Content-Length, body over 64 KiB, body not application/json
 *   503  server failure once the endpoint is on
 */

require_once dirname(__DIR__, 2) . '/lib/autoload.php';
require_once dirname(__DIR__, 2) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 2) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 2) . '/lib/runtime_bootstrap.php';

use Synth\Core\DbManager\Database;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\McpAdapter\EditRoutes;
use Synth\Managers\McpAdapter\McpAccess;
use Synth\Managers\McpAdapter\McpPolicy;
use Synth\Managers\McpAdapter\McpServer;
use Synth\Managers\McpAdapter\McpTools;
use Synth\Managers\ServerLogs\ServerLogReader;
use Synth\Managers\ServerLogs\ServerLogTools;

(static function (): void {
    // Read the policy before anything else about the request. An unreadable policy (no database, migration not run)
    // keeps the endpoint off.
    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 2), ['run_db_updates' => false]);
        Database::boot(\Synth\Bootstrap::db());
        $policy = McpPolicy::read();
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'McpAdapter', 'policy_unavailable (' . $exception::class . ')');
        $policy = McpPolicy::Off;
    }

    $refusal = McpAccess::refusal($_SERVER, $policy !== McpPolicy::Off, synthManagementConfiguredHosts());
    if ($refusal !== null) {
        if (isset($refusal['allow'])) {
            header('Allow: ' . $refusal['allow']);
        }
        synthApiSend($refusal['status'], ['error' => $refusal['error']]);
        return;
    }
    $lengthStatus = RequestBody::refusalStatus($_SERVER, McpAccess::MAX_BODY_BYTES);
    if ($lengthStatus !== null) {
        synthApiSend($lengthStatus, ['error' => $lengthStatus === 411 ? 'Content-Length is required.' : 'The request body must be at most 64 KiB.']);
        return;
    }

    try {
        RequestBody::limit(McpAccess::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if ($body === false || strlen($body) > McpAccess::MAX_BODY_BYTES) {
            synthApiSend(413, ['error' => 'The request body must be at most 64 KiB.']);
            return;
        }
        $remote = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? substr($_SERVER['REMOTE_ADDR'], 0, 64) : null;
        $tools = new McpTools(
            EditRoutes::createDefault($remote)->request(...),
            $policy === McpPolicy::ReadWrite,
            (new ServerLogTools(ServerLogReader::forInstallation()))->call(...)
        );
        $versionHeader = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
        $answer = (new McpServer($tools))->handle($body, is_string($versionHeader) ? $versionHeader : null);
        if ($answer['body'] === null) {
            http_response_code($answer['status']);
            header('Cache-Control: no-store');
            return;
        }
        synthApiSend($answer['status'], $answer['body']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'McpAdapter', 'endpoint_failed (' . $exception::class . ')');
        synthApiSend(503, ['error' => 'Service unavailable']);
    }
})();

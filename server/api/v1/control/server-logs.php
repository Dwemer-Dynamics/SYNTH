<?php

/**
 * The Server Logs page and its Diagnose assistant (managers/ServerLogs); included by routes.php.
 *
 * - GET control/server-logs?view=sources        the log sources with labels, sizes and change times (no paths).
 * - GET control/server-logs?sources=&levels=&q=&request=&component=&since=&limit=[&cursor=]
 *                                               one newest-first page of the named sources merged by time (default:
 *                                               the main logs), with next_cursor for older entries. A first page also
 *                                               answers tail, the token for live updates.
 * - GET control/server-logs?sources=…&after=<tail>&…  only the entries appended since that token, with a new tail.
 * - GET control/server-logs/assist              whether Diagnose can run and which connector it uses (label and model).
 * - POST control/server-logs/assist {"question", "history"?, "pinned"?, "source"?}
 *                                               runs Diagnose once (one at a time: 409 busy). This is the only route
 *                                               that calls a model, and only when the player asks.
 *
 * Gates: the dashboard's management guard as the other Control Panel reads; the POST also needs a local client, the
 * X-Synth-Request: diagnose header and a JSON body of at most 64 KiB. Every answer is uncached. Log text is redacted
 * by the reader. 400 invalid query, 409 refresh (the files rotated since the cursor), 503 unreadable.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

use Synth\Managers\ServerLogs\ServerLogAssistant;
use Synth\Managers\ServerLogs\ServerLogReader;
use Synth\Managers\ServerLogs\ServerLogRefresh;
use Synth\Managers\ServerLogs\ServerLogTools;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (string $route, string $method): void {
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $isPost = $method === 'POST';
    if (PHP_SAPI !== 'cli' && (synthManagementRequestRefusal($_SERVER, 'browser', $isPost) !== null
        || ($isPost && (!\Synth\Lib\LocalAccess::allows($_SERVER, synthManagementConfiguredHosts())
            || ($_SERVER['HTTP_X_SYNTH_REQUEST'] ?? '') !== 'diagnose')))) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    $reader = ServerLogReader::forInstallation();

    if ($route === 'control/server-logs') {
        $names = ['view', 'sources', 'levels', 'q', 'request', 'component', 'since', 'limit', 'cursor', 'after'];
        foreach ($_GET as $name => $value) {
            if (!in_array($name, $names, true) || !is_string($value)) {
                synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
                return;
            }
        }
        try {
            if (($_GET['view'] ?? '') === 'sources') {
                synthApiSend(200, ['ok' => true, 'sources' => $reader->sources(), 'timeline' => ServerLogReader::TIMELINE]);
                return;
            }
            if (isset($_GET['view']) || (isset($_GET['cursor']) && isset($_GET['after']))) {
                throw new InvalidArgumentException('Use view=sources, or one of cursor and after.');
            }
            $sources = ServerLogReader::sourceList($_GET['sources'] ?? '');
            $filters = ServerLogReader::filters($_GET);
            $answer = isset($_GET['after']) ? $reader->tail($_GET['after'], $filters) : $reader->timeline($sources, $filters, $_GET['cursor'] ?? null);
        } catch (InvalidArgumentException $error) {
            synthApiRefuse(400, $error->getMessage(), 'invalid');
            return;
        } catch (ServerLogRefresh) {
            synthApiRefuse(409, 'The log files changed since this page was read. Reload the logs.', 'refresh');
            return;
        } catch (\Throwable $error) {
            // The exception text can quote a log line, so only the class is recorded.
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'control', 'server log read failed: ' . get_class($error));
            synthApiRefuse(503, 'The server logs could not be read right now.', 'unavailable');
            return;
        }
        synthApiSend(200, ['ok' => true] + $answer);
        return;
    }

    // control/server-logs/assist
    if ($_GET !== []) {
        synthApiRefuse(400, 'This route accepts no query options.', 'unknown_parameter');
        return;
    }
    $body = null;
    if ($isPost) {
        $limit = 65536;
        $status = \Synth\Lib\RequestBody::refusalStatus($_SERVER, $limit);
        if ($status !== null) {
            synthApiRefuse($status, $status === 411 ? 'Content-Length is required' : 'The request body is too large', $status === 411 ? 'length_required' : 'too_large');
            return;
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            synthApiRefuse(415, 'The request body must be application/json', 'bad_body');
            return;
        }
        \Synth\Lib\RequestBody::limit($limit);
        $raw = \Synth\Lib\RequestBody::read();
        $body = is_string($raw) ? json_decode($raw, true, 8) : null;
        if (!is_array($body) || array_is_list($body)) {
            synthApiRefuse(400, 'The request body must be a JSON object', 'bad_body');
            return;
        }
    }
    $lock = null;
    try {
        $request = $body === null ? null : ServerLogAssistant::parseRequest($body);
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $connector = ServerLogAssistant::connector();
        if ($request === null) {
            synthApiSend(200, ['ok' => true, 'available' => $connector !== null, 'connector' => $connector]);
            return;
        }
        if ($connector === null) {
            synthApiRefuse(409, 'Diagnose needs a Summaries connector. Choose one under Settings > AI & Voice.', 'no_connector');
            return;
        }
        $lock = @fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'synth-server-logs-diagnose.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            synthApiRefuse(409, 'Diagnose is already answering a question. Try again in a moment.', 'busy');
            return;
        }
        $tools = new ServerLogTools($reader);
        $assistant = new ServerLogAssistant(
            static fn (array $messages): string => ServerLogAssistant::connectorCompletion($connector['id'], $messages),
            $tools->call(...)
        );
        synthApiSend(200, ['ok' => true, 'connector' => $connector] + $assistant->ask($request));
    } catch (InvalidArgumentException $error) {
        synthApiRefuse(400, $error->getMessage(), 'invalid');
    } catch (\Throwable $error) {
        // Provider messages can quote prompts, so only the class is logged.
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'control', 'Diagnose failed: ' . get_class($error));
        synthApiRefuse(502, 'Diagnose could not reach the model. Check the Summaries connector and try again.', 'assistant_unavailable');
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
})((string) $route, (string) $method);

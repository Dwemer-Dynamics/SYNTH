<?php

declare(strict_types=1);

use Synth\Managers\MessageHandler\MessageHandler;
use Synth\Managers\MessageHandler\ResponseOutbox;

// GET /api/v1/messages/?session_id=<id>&request_id=<id> (capability message.outbox): the reply lines of one request the game
// has not acknowledged, oldest first, as `synth.message.replay.v1` (protocol/v2/schemas/message-replay.schema.json). The game
// reads them when its stream broke, and keeps reading while `request_state` is claimed or streaming. Every returned line is
// returned again until it is acknowledged (POST /api/v1/messages/ack). 400 for malformed ids, 404 with the queue off, 503 when
// the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthReplySession = $_GET['session_id'] ?? null;
$synthReplyRequest = $_GET['request_id'] ?? null;
if (!is_string($synthReplySession) || preg_match('/^[A-Za-z0-9._:~-]{1,128}$/D', $synthReplySession) !== 1
    || !is_string($synthReplyRequest) || preg_match('/^[A-Za-z0-9._:~-]{1,256}$/D', $synthReplyRequest) !== 1) {
    synthApiRefuse(400, 'session_id and request_id are required', 'invalid_request');
    return;
}
if (!MessageHandler::enabled()) {
    synthApiRefuse(404, 'The message queue is off', 'queue_disabled');
    return;
}
try {
    synthRuntimeBootstrap(dirname(__DIR__, 3), ['run_db_updates' => false]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    $synthReply = ResponseOutbox::replay(\Synth\Bootstrap::db(), $synthReplySession, $synthReplyRequest);
    echo json_encode($synthReply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    error_log('[SYNTH MESSAGE] Reply replay failed: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
}

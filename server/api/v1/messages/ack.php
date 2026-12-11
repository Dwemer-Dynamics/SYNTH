<?php

declare(strict_types=1);

use Synth\Core\DbManager\Dao\MessageQueueDao;
use Synth\Managers\MessageHandler\MessageHandler;

// POST /api/v1/messages/ack (capability message.outbox): the game acknowledges queued messages, `synth.message.ack.v1`
// (protocol/v2/schemas/message-ack.schema.json): the reply lines of up to 64 requests and up to 64 message ids (speech
// results) of one session. An acknowledged message is never returned again; acknowledging twice changes nothing.
// 204 when accepted, 400 for a malformed document, 404 with the queue off, 503 when the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthAckRaw = \Synth\Lib\RequestBody::read();
try {
    $synthAck = is_string($synthAckRaw) ? json_decode($synthAckRaw, true, 8, JSON_THROW_ON_ERROR) : null;
} catch (\JsonException) {
    $synthAck = null;
}
$synthAckRequests = is_array($synthAck) ? ($synthAck['request_ids'] ?? []) : null;
$synthAckMessages = is_array($synthAck) ? ($synthAck['message_ids'] ?? []) : null;
$synthAckValid = is_array($synthAck) && array_diff(array_keys($synthAck), ['schema', 'session_id', 'request_ids', 'message_ids']) === []
    && ($synthAck['schema'] ?? null) === 'synth.message.ack.v1'
    && is_string($synthAck['session_id'] ?? null) && preg_match('/^[A-Za-z0-9._:~-]{1,128}$/D', $synthAck['session_id']) === 1
    && is_array($synthAckRequests) && array_is_list($synthAckRequests) && count($synthAckRequests) <= 64
    && is_array($synthAckMessages) && array_is_list($synthAckMessages) && count($synthAckMessages) <= 64
    && ($synthAckRequests !== [] || $synthAckMessages !== [])
    && (!array_key_exists('request_ids', $synthAck) || $synthAckRequests !== [])
    && (!array_key_exists('message_ids', $synthAck) || $synthAckMessages !== [])
    && count(array_unique($synthAckRequests, SORT_REGULAR)) === count($synthAckRequests)
    && count(array_unique($synthAckMessages, SORT_REGULAR)) === count($synthAckMessages);
foreach ($synthAckValid ? $synthAckRequests : [] as $synthAckRequest) {
    $synthAckValid = $synthAckValid && is_string($synthAckRequest) && preg_match('/^[^\x00-\x1f]{1,256}$/D', $synthAckRequest) === 1;
}
foreach ($synthAckValid ? $synthAckMessages : [] as $synthAckMessage) {
    $synthAckValid = $synthAckValid && is_int($synthAckMessage) && $synthAckMessage >= 1 && $synthAckMessage <= 9007199254740991;
}
if (!$synthAckValid) {
    synthApiRefuse(400, 'A synth.message.ack.v1 document is required', 'invalid_request');
    return;
}
if (!MessageHandler::enabled()) {
    synthApiRefuse(404, 'The message queue is off', 'queue_disabled');
    return;
}
try {
    synthRuntimeBootstrap(dirname(__DIR__, 3), ['run_db_updates' => false]);
    \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
    (new MessageHandler(MessageQueueDao::current(\Synth\Bootstrap::db())))->acknowledge($synthAck['session_id'], $synthAckRequests, $synthAckMessages);
    http_response_code(204);
} catch (Throwable $error) {
    error_log('[SYNTH MESSAGE] Acknowledgement failed: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
}

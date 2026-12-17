<?php

declare(strict_types=1);

use Synth\Lib\LocalAccess;
use Synth\Lib\RequestBody;
use Synth\Managers\SaveState\RecentHistoryDelete;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}

try {
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > 2048 || !str_starts_with(ltrim($body), '{')) {
        throw new \InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    // The contract is flat. Reject duplicate members before trusting confirmation.
    if (preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"\s*:/', $body) !== count($input)) {
        throw new \InvalidArgumentException();
    }
    // Discovery must work before runtime bootstrap and never receive scene identifiers or a ticket.
    if (($input['type'] ?? null) === 'history.recent.probe') {
        if (count($input) !== 3 || ($input['version'] ?? null) !== 1
            || !is_string($input['nonce'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $input['nonce'])) {
            throw new \InvalidArgumentException();
        }
        synthApiSend(200, ['ok' => true, 'supported' => true] + $input);
        return;
    }
    $root = dirname(__DIR__, 3);
    require_once $root.'/lib/runtime_bootstrap.php';
    synthRuntimeBootstrap($root, ['run_db_updates' => false, 'rotate_logs' => false,
        'load_stt_connector' => false, 'throw_db_connection_errors' => true]);
    $result = RecentHistoryDelete::run(\Synth\Bootstrap::db(), $input);
    if (in_array($result['status'], ['claim_uncertain', 'confirmation_consumed'], true)) {
        synthApiRefuse(503, 'Refresh history before a new preview. Do not retry.', $result['status']);
        return;
    }
    if (in_array($result['status'], ['protected', 'stale'], true)) {
        synthApiRefuse(409, 'History selection unavailable', $result['status']);
        return;
    }
    synthApiSend(200, ['ok' => true] + $result);
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid history request', 'invalid_request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Refresh the current scene', 'session_not_active');
} catch (\Throwable $error) {
    error_log('[history] recent deletion failed: '.get_class($error));
    synthApiRefuse(503, 'History unavailable', 'unavailable');
}

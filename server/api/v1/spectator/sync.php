<?php

declare(strict_types=1);

use Synth\Core\Entities\System\SpectatorPolicy;

// POST /api/v1/spectator/sync (capability dialogue.spectator.v1): the game reads the Spectator policy, and acknowledges a
// revision once it has withdrawn older player-directed replies. `synth.spectator.sync.v1`
// (protocol/v2/schemas/spectator-sync.schema.json); the init's binding travels in the X-SYNTH-Binding header, never in the
// body. Answers `synth.spectator.state.v1` (spectator-state.schema.json). A read without applied_revision never confirms; a
// stale acknowledgement leaves the earlier one. 400 for a malformed document, 409 for a wrong binding, retired generation
// or future revision (the game initializes again), 503 when the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthSyncRaw = \Synth\Lib\RequestBody::read();
try {
    $synthSync = is_string($synthSyncRaw) ? json_decode($synthSyncRaw, true, 4, JSON_THROW_ON_ERROR) : null;
} catch (\JsonException) {
    $synthSync = null;
}
$synthSyncRevision = '/^(0|[1-9][0-9]{0,17})$/D';
$synthSyncBinding = (string) ($_SERVER['HTTP_X_SYNTH_BINDING'] ?? '');
$synthSyncValid = is_array($synthSync)
    && array_diff(array_keys($synthSync), ['schema', 'session_id', 'generation', 'epoch', 'applied_revision']) === []
    && ($synthSync['schema'] ?? null) === 'synth.spectator.sync.v1'
    && is_string($synthSync['session_id'] ?? null) && preg_match('/^[A-Za-z0-9._:~-]{1,128}$/D', $synthSync['session_id']) === 1
    && is_int($synthSync['generation'] ?? null) && $synthSync['generation'] >= 1 && $synthSync['generation'] <= 9007199254740991
    && is_string($synthSync['epoch'] ?? null)
    && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $synthSync['epoch']) === 1
    && (!array_key_exists('applied_revision', $synthSync)
        || (is_string($synthSync['applied_revision']) && preg_match($synthSyncRevision, $synthSync['applied_revision']) === 1))
    && preg_match('/^[0-9a-f]{64}$/D', $synthSyncBinding) === 1;
if (!$synthSyncValid) {
    synthApiRefuse(400, 'A synth.spectator.sync.v1 document and its binding are required', 'invalid_request');
    return;
}
try {
    synthRuntimeBootstrap(dirname(__DIR__, 3), ['run_db_updates' => false]);
    $synthSyncDb = \Synth\Bootstrap::db();
    if (!is_object($synthSyncDb)) throw new \LogicException('no database');
    \Synth\Core\DbManager\Database::boot($synthSyncDb);
} catch (Throwable $error) {
    error_log('[spectator] sync unavailable: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
    return;
}
try {
    $synthSyncState = SpectatorPolicy::sync($synthSyncDb, $synthSync['session_id'], $synthSync['generation'], $synthSyncBinding,
        $synthSync['epoch'], $synthSync['applied_revision'] ?? null);
} catch (\RuntimeException) {
    // Wrong binding, retired generation, rotated epoch or a future acknowledgement: only a fresh init recovers.
    synthApiRefuse(409, 'Initialize the game session again', 'spectator_rebind_required');
    return;
} catch (Throwable $error) {
    error_log('[spectator] sync failed: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
    return;
}
synthApiSend(200, [
    'schema' => 'synth.spectator.state.v1',
    'epoch' => $synthSyncState['policy']['epoch'],
    'revision' => $synthSyncState['policy']['revision'],
    'enabled' => $synthSyncState['policy']['enabled'],
    'applied_revision' => $synthSyncState['applied_revision'],
]);

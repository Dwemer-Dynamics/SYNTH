<?php

declare(strict_types=1);

use Synth\Core\Entities\System\RuntimeSession;
use Synth\Managers\LibraryManager\AutoItemDescriptions;

// POST /api/v1/items/describe: the game reports one item with its own text and stats, so an item without a description can
// get an automatic one (managers/LibraryManager/AutoItemDescriptions). `synth.item.describe.v1`
// (protocol/v2/schemas/item-describe.schema.json); answers `synth.item.describe.result.v1` (item-describe-result.schema.json)
// with an outcome and never waits for a model. 400 for a malformed document, 409 when the session or generation is not the
// active one, 503 when the database is unavailable.

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$synthItemRaw = \Synth\Lib\RequestBody::read();
try {
    $synthItemDocument = is_string($synthItemRaw) ? json_decode($synthItemRaw, true, 4, JSON_THROW_ON_ERROR) : null;
} catch (\JsonException) {
    $synthItemDocument = null;
}
$synthItem = AutoItemDescriptions::parseRequest($synthItemDocument);
if ($synthItem === null) {
    synthApiRefuse(400, 'A synth.item.describe.v1 document is required', 'invalid_request');
    return;
}
try {
    synthRuntimeBootstrap(dirname(__DIR__, 3), ['run_db_updates' => false]);
    $synthItemDb = \Synth\Bootstrap::db();
    if (!is_object($synthItemDb)) throw new \LogicException('no database');
    \Synth\Core\DbManager\Database::boot($synthItemDb);
    if (!RuntimeSession::isCurrentGeneration($synthItemDb, $synthItem['session_id'], $synthItem['generation'])) {
        synthApiRefuse(409, 'The session or generation is not active', 'stale_session');
        return;
    }
    $synthItemOutcome = AutoItemDescriptions::admit($synthItemDb, $synthItem);
} catch (Throwable $error) {
    error_log('[items] describe unavailable: ' . get_class($error));
    synthApiRefuse(503, 'Service unavailable', 'unavailable');
    return;
}
synthApiSend(200, ['schema' => AutoItemDescriptions::RESULT_SCHEMA, 'outcome' => $synthItemOutcome]);

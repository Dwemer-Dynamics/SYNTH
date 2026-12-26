<?php

/**
 * Records one durable per-step receipt for an admitted Interact run, then starts its context and delivery.
 *
 * POST /api/v1/interact/receipt
 *
 * The body is at most 4 KiB. Requires X-Synth-Request. An identical receipt already stored returns
 * the narration from that row and delivery none. The first stored receipt (InteractRuns::record(),
 * database only) is followed, outside that transaction, by the player.action context event and the
 * reservation of the Narrator line and NPC reaction (InteractDelivery). The answer carries delivery
 * {narration: narrator|none, reaction: queued|none} and the connection is closed before the lines
 * are completed as queued messages.
 */
declare(strict_types=1);

use Synth\Core\DbManager\Database;
use Synth\Lib\LocalAccess;
use Synth\Lib\Logger;
use Synth\Lib\RequestBody;
use Synth\Managers\InteractManager\InteractDelivery;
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

$work = [];
try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > InteractRuns::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The interact receipt is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException('The interact receipt must be a JSON object.');
    }
    synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
    Database::boot(\Synth\Bootstrap::db());
    $result = InteractRuns::record($input);
    if (isset($result['recorded'])) {
        InteractDelivery::recordContext($result['recorded']);
        $prepared = InteractDelivery::prepare($result['recorded']);
        $result['body']['delivery'] = $prepared['delivery'];
        $work = $prepared['work'];
    }
    if ($work === []) {
        synthApiSend($result['status'], $result['body']);
    } else {
        $answer = json_encode($result['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($result['status']);
        header('Content-Type: application/json; charset=utf-8');
        header('Connection: close');
        header('Content-Length: ' . strlen($answer));
        ignore_user_abort(true);
        echo $answer;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            flush();
        }
    }
} catch (JsonException|InvalidArgumentException $exception) {
    synthApiSend(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractReceipt', $exception->getMessage());
    synthApiSend(503, ['error' => 'Interact receipts are unavailable.']);
}
if ($work !== []) {
    InteractDelivery::deliver($work);
}

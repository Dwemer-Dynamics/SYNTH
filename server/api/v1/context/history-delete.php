<?php

declare(strict_types=1);

use Synth\Api\V1\LegacyEntry;
use Synth\Managers\SaveState\HistoryDelete;

require_once dirname(__DIR__, 3) . '/lib/RequestBody.php';
require_once dirname(__DIR__, 3) . '/managers/SaveState/HistoryDelete.php';

// POST /api/v1/context/history-delete: the in-game chat panel deletes history lines of the active load.
// Body {"type":"history.delete","playthrough_id","session_id","event_ids":[1-50 ids from context/history]}.
// Answer {"type":"history.deleted",...,"deleted":[id],"kept":[{"id","reason"}],"absent":[id]}; reasons: not_visible,
// earlier_load (only the save rollback deletes saved history), referenced (another row depends on the line).
header('Cache-Control: no-store');
try {
    [$input, $db] = LegacyEntry::readSmallRequest('history.delete');
    synthApiSend(200, ['ok' => true] + HistoryDelete::delete($db, $input['playthrough_id'] ?? null, $input['session_id'] ?? null, $input['event_ids'] ?? null));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid history delete request', 'invalid_request');
} catch (\DomainException) {
    synthApiRefuse(409, 'The loaded game is no longer active', 'session_not_active');
} catch (\Throwable $error) {
    error_log('[history] delete failed: ' . get_class($error));
    synthApiRefuse(503, 'History is unavailable', 'unavailable');
}

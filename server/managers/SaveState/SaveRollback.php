<?php

declare(strict_types=1);

namespace Synth\Managers\SaveState;

use Synth\Core\Entities\System\HistoryRollback;

// Keep or Delete of the history recorded after a loaded save (protocol v2 `save_rollback`, capability
// session.save_rollback). The client checks once per loaded save; when other generations recorded history after the
// save's co-saved anchor, it asks the player and answers with the offer's `through`. History after a load is already
// hidden from every native reader by saved ancestry, so Keep only stops the same rows being offered again; Delete removes
// them for good. A new game or a save without SYNTH data has no anchor and is never offered anything.
final class SaveRollback
{
    public const CAPABILITY = 'session.save_rollback';

    /**
     * The answer to one validated event: [status code, detail]. Detail is JSON for an offer or a deletion.
     *
     * @return array{0: string, 1: string}
     */
    public static function handle(array $event): array
    {
        $payload = $event['payload'];
        $session = strval($event['session_id']);
        $generation = intval($event['generation']);
        $playthrough = strval($payload['playthrough_id']);
        $frontier = HistoryRollback::frontier($session, $generation, $playthrough);
        if ($frontier === null) return ['save_rollback_none', 'no_saved_anchor'];

        if ($payload['decision'] === 'check') {
            $after = HistoryRollback::after($session, $generation, $playthrough, $frontier);
            if ($after['events'] < 1) return ['save_rollback_none', 'no_later_history'];
            \Logger::info('[save_rollback] offered playthrough='.$playthrough.' events='.$after['events'].' through='.$after['through']);
            return ['save_rollback_offered', json_encode($after, JSON_THROW_ON_ERROR)];
        }

        $through = intval($payload['through']);
        // A Keep already covered this offer, or it names history that does not exist: nothing to answer.
        if ($through <= $frontier) return ['save_rollback_stale', 'already_answered'];
        if ($payload['decision'] === 'keep') {
            HistoryRollback::keep($playthrough, $through);
            \Logger::info('[save_rollback] kept playthrough='.$playthrough.' through='.$through);
            return ['save_rollback_kept', ''];
        }
        $deleted = HistoryRollback::delete($session, $generation, $playthrough, $frontier, $through);
        if ($deleted === null) {
            \Logger::warn('[save_rollback] delete_refused playthrough='.$playthrough.' reason=too_large');
            return ['save_rollback_too_large', ''];
        }
        \Logger::info('[save_rollback] deleted playthrough='.$playthrough.' through='.$through.' rows='.json_encode($deleted));
        return ['save_rollback_deleted', json_encode(['events' => $deleted['core_history_event'] ?? 0], JSON_THROW_ON_ERROR)];
    }
}

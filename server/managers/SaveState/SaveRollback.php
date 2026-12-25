<?php

declare(strict_types=1);

namespace Synth\Managers\SaveState;

use Synth\Core\Entities\System\HistoryRollback;

// The client checks once per loaded save and echoes the offer's through. Saved ancestry already hides later history.
// Keep prevents another prompt for it. Delete removes the offered events and their dependants.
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
        $playthrough = $payload['playthrough_id'];
        $through = $payload['through'] ?? null;
        $result = HistoryRollback::resolve($event['session_id'], $event['generation'], $playthrough, $event['runtime_variant'],
            $payload['decision'], $through);

        switch ($result['status']) {
            case 'no_saved_anchor':
            case 'no_later_history':
                return ['save_rollback_none', $result['status']];
            case 'auto_deleted':
                $deleted = $result['deleted'] ?? [];
                \Logger::info('[save_rollback] auto_deleted playthrough='.$playthrough.' rows='.json_encode($deleted));
                return ['save_rollback_none', 'auto_deleted'];
            case 'stale':
                return ['save_rollback_stale', 'offer_changed'];
            case 'too_large':
                \Logger::warn('[save_rollback] refused playthrough='.$playthrough.' reason=too_large');
                return ['save_rollback_too_large', ''];
            case 'offered':
                $offer = [
                    'events' => $result['events'],
                    'through' => $result['through'],
                    'days' => (float) ($result['days'] ?? 0.0),
                    'memories' => (int) ($result['memories'] ?? 0),
                ];
                \Logger::info('[save_rollback] offered playthrough='.$playthrough.' events='.$offer['events'].' memories='.$offer['memories'].' days='.$offer['days'].' through='.$offer['through']);
                return ['save_rollback_offered', json_encode($offer, JSON_THROW_ON_ERROR)];
            case 'kept':
                \Logger::info('[save_rollback] kept playthrough='.$playthrough.' through='.$through);
                return ['save_rollback_kept', ''];
            case 'deleted':
                $deleted = $result['deleted'];
                \Logger::info('[save_rollback] deleted playthrough='.$playthrough.' through='.$through.' rows='.json_encode($deleted));
                return ['save_rollback_deleted', json_encode(['events' => $deleted['core_history_event']], JSON_THROW_ON_ERROR)];
        }

        throw new \LogicException('Unknown save rollback result');
    }
}

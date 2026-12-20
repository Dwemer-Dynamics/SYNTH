<?php

declare(strict_types=1);

// Admission for the optional VR journal observer. No flat hooks, tracking or past witnesses.
namespace Synth\Managers\QuestManager;

final class VrQuestStage
{
    // The grant is independent of reading, world events and authored quest notices.
    public static function offered(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
            && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array('context.vr_quest_stage.v1', $event['capabilities'] ?? [], true);
    }

    // Require one unambiguous witness from this very context, even when replaying a batch.
    // The script proves a lower bound only. It cannot supply objective text or a complete journal.
    public static function admits(array $event): bool
    {
        $payload = $event['payload'] ?? [];
        $records = $payload['quest_events']['events'] ?? [];
        if (!self::offered($event) || count($records) !== 1
            || ($payload['player']['form_id'] ?? '') !== '0x00000014'
            || ($payload['player']['origin_plugin'] ?? '') !== 'Fallout4.esm'
            || ($payload['player']['playthrough_id'] ?? '') !== ($payload['playthrough_id'] ?? null)
            || ($payload['active_quests_observation'] ?? '') !== 'partial') return false;
        $record = $records[0];
        if ($record['kind'] !== 'stage' || $record['visibility_sequence'] !== 0 || $record['failed']
            || str_starts_with(strtolower($record['form_id']), '0xff')) return false;
        $found = false;
        foreach ($payload['active_quests'] ?? [] as $quest) {
            if (strcasecmp($quest['form_id'], $record['form_id']) !== 0) continue;
            if ($found || $quest['origin_plugin'] !== $record['origin_plugin']
                || $quest['current_stage'] !== $record['stage'] || $quest['active_objectives'] !== 1
                || ($quest['objectives_observation'] ?? '') !== 'partial' || $quest['objectives'] !== []
                || array_key_exists('tracked', $quest)) return false;
            $found = true;
        }
        return $found;
    }
}

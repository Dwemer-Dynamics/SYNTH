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

    // VR 1.2.72 quest_updated reactions ride on vr_journal.v2 + vr_quest_stage.v1 + dialogue.quest_reactions.
    public static function admitsReactions(array $event): bool
    {
        return self::offered($event)
            && in_array('context.vr_journal.v2', $event['capabilities'] ?? [], true)
            && in_array('dialogue.quest_reactions', $event['capabilities'] ?? [], true);
    }

    // A context cannot upgrade an older runtime after session initialization.
    public static function checkSession(array $event, array $session): void {
        if ($event['runtime_variant'] !== 'vr' || $event['type'] !== 'context'
            || ($session['runtime_version'] ?? '') === '1.2.72') return;
        if (isset($event['payload']['quest_events']) || array_column($event['payload']['active_quests'] ?? [], 'vr_journal')) {
            throw new \DomainException('runtime_variant_mismatch');
        }
    }

    // These are partial player observations. Only displayed rows witness a stage.
    public static function admitsJournal(array $event, array $quest): bool
    {
        $payload = $event['payload'];
        $journal = $quest['vr_journal'] ?? null;
        if (!self::offered($event) || !in_array('context.vr_journal.v1', $event['capabilities'], true)
            || ($payload['player']['form_id'] ?? '') !== '0x00000014'
            || ($payload['player']['origin_plugin'] ?? '') !== 'Fallout4.esm'
            || ($payload['player']['playthrough_id'] ?? '') !== ($payload['playthrough_id'] ?? null)
            || ($payload['active_quests_observation'] ?? '') !== 'partial'
            || str_starts_with(strtolower($quest['form_id']), '0xff')
            || ($quest['objectives_observation'] ?? '') !== 'partial' || $quest['objectives'] !== []
            || array_key_exists('tracked', $quest) || !is_array($journal) || count($journal) !== 2
            || !is_bool($journal['active'] ?? null) || !is_array($journal['rows'] ?? null)
            || !array_is_list($journal['rows']) || !$journal['rows'] || count($journal['rows']) > 8
            || (count($journal['rows']) > 4 && !in_array('context.vr_journal.v2', $event['capabilities'], true))) return false;
        $seen = [];
        $displayed = 0;
        foreach ($journal['rows'] as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_int($row['index'] ?? null)
                || $row['index'] < 0 || $row['index'] > 65535 || isset($seen[$row['index']])
                || !in_array($row['state'] ?? null, ['displayed', 'completed', 'failed'], true)) return false;
            $seen[$row['index']] = true;
            if ($row['state'] === 'displayed') ++$displayed;
        }
        return $displayed === $quest['active_objectives'];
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
                || $quest['current_stage'] !== $record['stage'] || $quest['active_objectives'] < 1
                || (array_key_exists('vr_journal', $quest) ? !self::admitsJournal($event, $quest) : $quest['active_objectives'] !== 1)
                || ($quest['objectives_observation'] ?? '') !== 'partial' || $quest['objectives'] !== []
                || array_key_exists('tracked', $quest)) return false;
            $found = true;
        }
        return $found;
    }
}

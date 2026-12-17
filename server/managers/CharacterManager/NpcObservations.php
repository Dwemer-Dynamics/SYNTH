<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\DbManager\Dao\RuntimeContextDao;

/** Read-only editor projection of admitted snapshots. Never feeds dialogue or item actions. */
final class NpcObservations
{
    public static function read(int $npcId): ?array
    {
        $rows = RuntimeContextDao::shared()->addressedSnapshots($npcId);
        if (!$rows) return null;
        $result = ['actor_id' => (string) $rows[0]['actor_id'], 'latest' => $rows[0]['received_at'], 'facts' => []];
        foreach ($rows as $index => $row) {
            $context = json_decode($row['context_payload'], true, 64, JSON_THROW_ON_ERROR);
            $matches = static fn($actor): bool => is_array($actor) && !isset($actor['reference_kind'])
                && ($actor['playthrough_id'] ?? null) === $row['playthrough_id']
                && is_string($actor['form_id'] ?? null) && preg_match('/^0x(?!ff)[0-9a-f]{8}$/iD', $actor['form_id'])
                && strcasecmp($actor['form_id'], $row['full_form_id']) === 0
                && is_string($actor['origin_plugin'] ?? null) && strcasecmp($actor['origin_plugin'], $row['origin_plugin']) === 0;
            if (($context['playthrough_id'] ?? null) !== $row['playthrough_id'] || !$matches($context['target'] ?? null)) return null;
            $states = array_filter($context['actor_states'] ?? [], static fn($state) => $matches($state['actor'] ?? null));
            if (count($states) > 1) return null;
            if (!$states) continue;
            $state = reset($states);
            $add = static function (string $label, string $value) use (&$result, $row, $index): void {
                $result['facts'][$label] ??= ['value' => $value, 'earlier' => $index > 0 ? $row['received_at'] : null];
            };
            if (($state['level'] ?? 0) > 0) $add('Level', (string) $state['level']);
            foreach (['health' => 'Health', 'action_points' => 'Action points'] as $key => $label) {
                $percent = $state[$key.'_percent'] ?? null;
                if (($state[$key.'_percent_available'] ?? false) === true && is_numeric($percent) && $percent >= 0 && $percent <= 100) {
                    $add($label, round((float) $percent, 1).'%');
                }
            }
            if (is_bool($state['in_power_armor'] ?? null)) $add('Power armor', $state['in_power_armor'] ? 'Yes' : 'No');

            if (($state['actor_stats']['observation'] ?? '') === 'base_current') {
                foreach (['strength', 'perception', 'endurance', 'charisma', 'intelligence', 'agility', 'luck'] as $stat) {
                    $pair = $state['actor_stats']['special'][$stat] ?? null;
                    if ($pair !== null) $add(ucfirst($stat), $pair['current'].' (base '.$pair['base'].')');
                }
            }

            // Ingress validates the optional condition and bounds its lists before storing the context.
            $condition = $state['actor_condition'] ?? null;
            if (($condition['observation'] ?? '') === 'observed') {
                $short = $condition['truncated'];
                $add('Condition', $short ? 'Truncated' : 'Observed');
                if ($condition['radiation_percent'] !== null) $add('Radiation', $condition['radiation_percent'].'%');
                foreach (['effects' => 'Effects', 'addictions' => 'Addictions', 'crippled_limbs' => 'Crippled limbs'] as $key => $label) {
                    $names = $key === 'crippled_limbs' ? str_replace('_', ' ', $condition[$key]) : array_column($condition[$key], 'name');
                    $add($label, $names ? implode(', ', $names) : ($short ? 'Unknown' : 'None observed'));
                }
            }

            $items = $state['inventory'] ?? [];
            $status = $state['inventory_observation'] ?? ($items ? 'partial' : 'unavailable');
            if (isset($result['facts']['Inventory']) || !in_array($status, ['complete', 'partial'], true)) continue;
            $add('Inventory', ucfirst($status).' · '.count($items).(count($items) === 1 ? ' entry' : ' entries'));
            $equipped = [];
            $caps = [];
            $lines = [];
            foreach ($items as $item) {
                if ($item['equipped']) $equipped[] = $item['display_name'];
                if (strcasecmp($item['form_id'], '0x0000000F') === 0) $caps[] = $item;
                $lines[] = $item['count'].' × '.$item['display_name'];
            }
            if (count($caps) === 1 && strcasecmp($caps[0]['origin_plugin'], 'Fallout4.esm') === 0
                && $caps[0]['form_type'] === 35 && !$caps[0]['equipped']) $add('Caps', (string) $caps[0]['count']);
            $empty = $status === 'complete' ? 'None observed' : 'Unknown';
            $add('Equipped', $equipped ? implode(', ', $equipped) : $empty);
            $add('Items', $lines ? implode("\n", $lines) : $empty);
        }
        foreach (['Condition', 'Inventory'] as $label) {
            $result['facts'][$label] ??= ['value' => 'Unavailable', 'earlier' => null];
        }
        return $result;
    }
}

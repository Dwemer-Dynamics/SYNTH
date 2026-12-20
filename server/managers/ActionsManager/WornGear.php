<?php
// Offer only the addressed NPC's own worn armor on a direct, negotiated turn.
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class WornGear {
    // The existing inventory receipt and turn ownership are mandatory for a batch.
    public static function supported(array $event): bool {
        if (($event['protocol_version'] ?? null) !== 2) return false;
        $caps = $event['capabilities'] ?? [];
        $flat = in_array('action.worn_gear.v1', $caps, true);
        $vr = in_array('action.vr_worn_gear.v1', $caps, true);
        if ($flat === $vr) return false;
        if ($vr) {
            return ($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72'
                && array_diff(['action.equip_item', 'action.unequip_item', 'action.inventory_observation',
                    'dialogue.turn_ownership'], $caps) === [];
        }
        return ($event['runtime_variant'] ?? '') === 'flat'
            && array_diff(['action.unequip_item', 'action.inventory_observation', 'dialogue.turn_ownership'], $caps) === [];
    }

    // Reconstruct the same bounded offer for the prompt and publication. A repeated base
    // cannot name one stack, even if only one copy appears to be equipped.
    private static function offer(?object $db, array $event, ?array $actor = null): array {
        if (!$db || !self::supported($event) || !in_array($event['type'] ?? '', ['input_text', 'input_audio'], true)
            || !in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'CLOSE', 'WHISPER'], true)) {
            return [];
        }
        $context = synth_protocol_current_context($db, $event);
        $target = $context['target'] ?? [];
        if (empty($target['form_id']) || isset($target['kind']) || $target['form_id'] === '0x00000014'
            || ($actor !== null && TradeOffer::actorKey($target) !== TradeOffer::actorKey($actor))) return [];

        $states = [];
        foreach ($context['payload']['actor_states'] ?? [] as $state) {
            $key = TradeOffer::actorKey($state['actor'] ?? []);
            if (isset($states[$key])) return [];
            $states[$key] = $state;
        }
        $npc = $states[TradeOffer::actorKey($target)] ?? [];
        $player = $states[TradeOffer::actorKey($context['player'] ?? [])] ?? [];
        if (($npc['in_combat'] ?? null) !== false || ($player['in_combat'] ?? null) !== false
            || ($npc['alive'] ?? null) !== true || ($npc['disabled'] ?? null) !== false
            || ($npc['inventory_observation'] ?? '') !== 'complete') return [];

        $rows = $npc['inventory'] ?? [];
        $counts = array_count_values(array_column($rows, 'form_id'));
        $offer = [];
        foreach ($rows as $row) {
            $id = $row['form_id'] ?? '';
            $name = $row['display_name'] ?? '';
            if (($row['form_type'] ?? null) === 29 && ($row['equipped'] ?? null) === true
                && ($row['count'] ?? null) === 1 && ($counts[$id] ?? 0) === 1
                && preg_match('/^0x[0-9A-F]{8}$/D', $id) && trim($name) !== '' && strlen($name) <= 244) {
                $offer[$id] = $name;
                if (count($offer) === 10) break;
            }
        }
        return count($offer) >= 2 ? $offer : [];
    }

    // A failed batch can have changed inventory. Keep its observation, but never accept
    // success without the same unique bases, names, plugins and quantities now unworn.
    public static function validateReceipt(object $db, array $event, array $intent): void {
        $args = is_array($intent['arguments'] ?? null) ? $intent['arguments']
            : json_decode($intent['arguments'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (!isset($args['worn'])) return;
        $result = $event['payload']['result'];
        if (!self::supported($event) || ($result['schema'] ?? '') !== 'synth.action.result.v2') {
            throw new \DomainException('worn_gear_receipt_required');
        }
        if ($result['status'] !== 'succeeded') return;
        $inventory = $result['inventory'] ?? [];
        $context = synth_protocol_original_context($db, $event);
        $before = $context ? TradeOffer::inventory($context, $inventory['actor'] ?? []) : null;
        if (($before['inventory_observation'] ?? '') !== 'complete' || ($inventory['observation'] ?? '') !== 'complete') {
            throw new \DomainException('worn_gear_inventory_unavailable');
        }
        foreach ($args['worn'] as $selector) {
            [$id, $name] = explode(':', $selector, 2);
            $matches = static fn (array $row): bool => $row['form_id'] === $id;
            $old = array_values(array_filter($before['items'], $matches));
            $new = array_values(array_filter($inventory['items'], $matches));
            if (count($old) !== 1 || count($new) !== 1 || !$old[0]['equipped'] || $new[0]['equipped']
                || $old[0]['count'] !== 1 || $new[0]['count'] !== 1 || $old[0]['form_type'] !== 29
                || $new[0]['form_type'] !== 29 || $old[0]['origin_plugin'] !== $new[0]['origin_plugin']
                || $old[0]['display_name'] !== $name || $new[0]['display_name'] !== $name) {
                throw new \DomainException('worn_gear_unconfirmed');
            }
        }
    }

    // Preserve the configured single-item description and only extend an enabled tool.
    public static function describe(int|string $index, array $function): void {
        $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (!self::supported($event)) return;
        $offer = self::offer(\Synth\Bootstrap::db(), $event);
        if (!$offer) return;
        $function['description'] .= ' If asked and you agree to remove several worn pieces, put worn: followed by'
            . ' 2 to 10 distinct offered IDs joined with + in item, leaving target blank. Keep them in inventory.'
            . ' Offered gear ' . json_encode($offer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        \Synth\Bootstrap::setAt('FUNCTIONS', $index, $function);
        \Synth\Bootstrap::setAt('BASE_FUNCTIONS', 'UnequipItem', $function);
        \Synth\Bootstrap::setAt('F_DESCRIPTIONS', 'UnequipItem', $function['description']);
    }

    // Reject the entire selection before recording an intent. Never silently truncate or
    // downgrade a bad list to the first item.
    public static function resolve(?object $db, array $event, array $actor, array $arguments, string $raw): ?array {
        if (!str_starts_with($raw, 'worn:0x')) return $arguments;
        if ($arguments !== ['item' => $raw] || !preg_match('/^worn:0x[0-9A-F]{8}(?:\+0x[0-9A-F]{8}){1,9}$/D', $raw)) return null;
        $ids = explode('+', substr($raw, 5));
        $offer = self::offer($db, $event, $actor);
        if (count(array_unique($ids)) !== count($ids) || array_diff($ids, array_keys($offer))) return null;
        return ['worn' => array_map(static fn (string $id): string => $id . ':' . $offer[$id], $ids)];
    }
}

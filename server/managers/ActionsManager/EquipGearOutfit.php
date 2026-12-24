<?php

/**
 * Multi-piece Fallout 4 armor/outfit resolution (#231).
 *
 * When a dialogue reply names several carried armor/clothing pieces to put on ("get dressed"), offering one
 * option per piece splits decision-model probability mass between them and can drop every piece under the
 * confidence floor. This helper combines the named unworn compatible pieces into one outfit option in place
 * of their individual options, leaving single-piece requests and non-named pieces unchanged.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class EquipGearOutfit
{
    public const ACTION = 'equip_gear';
    public const CODE = 'EquipItem';

    /**
     * Resolves a comma-separated list of base FormIDs against $offeredForms, enforcing distinct pieces and
     * non-overlapping Fallout 4 biped wear_slots when slot masks are present.
     *
     * @param list<array{base_rid: string, base_plugin?: string, wear_slots?: int, name?: string}> $offeredForms
     * @return list<array{base_rid: string, base_plugin?: string, wear_slots?: int, name?: string}>
     */
    public static function matchSet(string $raw, array $offeredForms): array
    {
        $byRid = [];
        foreach ($offeredForms as $form) {
            $rid = strtoupper((string) preg_replace('/^0x/i', '', trim((string) ($form['base_rid'] ?? ''))));
            if ($rid !== '') {
                $byRid[$rid] = $form + ['base_rid' => $rid];
            }
        }
        $selected = [];
        $seen = [];
        $usedSlots = 0;
        foreach (explode(',', $raw) as $token) {
            $rid = strtoupper((string) preg_replace('/^0x/i', '', trim($token)));
            if ($rid === '' || !isset($byRid[$rid]) || isset($seen[$rid])) {
                return [];
            }
            $piece = $byRid[$rid];
            $slots = isset($piece['wear_slots']) && is_numeric($piece['wear_slots']) ? (int) $piece['wear_slots'] : 0;
            if ($slots !== 0 && ($usedSlots & $slots) !== 0) {
                return [];
            }
            $usedSlots |= $slots;
            $seen[$rid] = true;
            $selected[] = $piece;
        }

        return $selected;
    }

    /**
     * Returns the outfit the first call named as comma-separated offered base FormIDs (`0x...`), or null.
     *
     * Each comma-separated name that maps to exactly one offered, unworn item counts; a name not carried or
     * already worn is left out. Requires at least two compatible pieces; a whole string that matches one item's
     * own name (which may contain a comma, e.g. "Armor, Heavy Leather") is never split.
     *
     * @param array<string, mixed> $reply
     * @param list<array{base_rid: string, base_plugin?: string, wear_slots?: int, name?: string}> $equipForms
     * @param array<string, mixed>|null $identifiedInventory
     */
    public static function namedOutfit(array $reply, array $equipForms, ?array $identifiedInventory): ?string
    {
        $named = $reply['action_item'] ?? $reply['item'] ?? null;
        if (!is_string($named) || !str_contains($named, ',') || $equipForms === []) {
            return null;
        }
        $plain = static fn (string $name): string => mb_strtolower(trim($name), 'UTF-8');
        $offered = [];
        foreach ($equipForms as $form) {
            $rid = strtoupper((string) preg_replace('/^0x/i', '', trim((string) ($form['base_rid'] ?? ''))));
            if ($rid !== '') {
                $offered[$rid] = true;
            }
        }
        // Name => base FormID; null when two distinct offered items share the exact name.
        $byItemName = [];
        $items = is_array($identifiedInventory['items'] ?? null)
            ? $identifiedInventory['items']
            : (is_array($identifiedInventory['inventory'] ?? null) ? $identifiedInventory['inventory'] : []);
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemName = $item['name'] ?? $item['display_name'] ?? null;
            $rawRid = $item['base_rid'] ?? $item['form_id'] ?? null;
            if (!is_string($itemName) || !is_string($rawRid)) {
                continue;
            }
            $rid = strtoupper((string) preg_replace('/^0x/i', '', trim($rawRid)));
            if (!isset($offered[$rid])) {
                continue;
            }
            $key = $plain($itemName);
            $byItemName[$key] = array_key_exists($key, $byItemName) && $byItemName[$key] !== $rid ? null : $rid;
        }
        if (array_key_exists($plain($named), $byItemName)) {
            return null;
        }
        $rids = [];
        foreach (explode(',', $named) as $part) {
            $rid = $byItemName[$plain($part)] ?? null;
            if ($rid !== null && !in_array('0x' . $rid, $rids, true)) {
                $rids[] = '0x' . $rid;
            }
        }
        if (count($rids) < 2) {
            return null;
        }
        $pieces = self::matchSet(implode(',', $rids), $equipForms);

        return count($pieces) < 2
            ? null
            : implode(',', array_map(static fn (array $piece): string => '0x' . $piece['base_rid'], $pieces));
    }

    /**
     * Describes one or more comma-separated item FormIDs using $itemNames (empty if any piece lacks a name).
     *
     * @param array<string, string> $itemNames Base FormID (uppercase hex, without 0x) => display name.
     */
    public static function describeItemIds(string $rawIds, array $itemNames): string
    {
        $names = array_map(
            static fn (string $id): string => $itemNames[strtoupper((string) preg_replace('/^0x/i', '', trim($id)))] ?? '',
            explode(',', $rawIds)
        );

        return in_array('', $names, true) ? '' : implode(', ', $names);
    }

    /**
     * Collapses individual equip options for a named multi-piece outfit into one combined option, re-indexing
     * option IDs sequentially (`c1`, `c2`, ...).
     *
     * @param list<array{id: string, description: string, answer: array<string, mixed>}> $options
     * @param array<string, mixed> $reply
     * @param list<array{base_rid: string, base_plugin?: string, wear_slots?: int, name?: string}> $equipForms
     * @param array<string, mixed>|null $identifiedInventory
     * @param array<string, string> $itemNames
     * @return list<array{id: string, description: string, answer: array<string, mixed>}>
     */
    public static function collapseOptions(
        array $options,
        array $reply,
        array $equipForms,
        ?array $identifiedInventory,
        array $itemNames,
        string $actionName = self::ACTION,
    ): array {
        $outfit = self::namedOutfit($reply, $equipForms, $identifiedInventory);
        if ($outfit === null) {
            return $options;
        }
        $described = self::describeItemIds($outfit, $itemNames);
        if ($described === '') {
            return $options;
        }
        $pieces = explode(',', strtoupper($outfit));
        $filtered = array_values(array_filter(
            $options,
            static fn (array $option): bool => ($option['answer']['action'] ?? null) !== $actionName
                || !in_array(strtoupper((string) ($option['answer']['item'] ?? '')), $pieces, true)
        ));
        $filtered[] = [
            'id' => '',
            'description' => $actionName . ': action_item ' . $described,
            'answer' => ['action' => $actionName, 'target' => '', 'item' => $outfit, 'amount' => 0],
        ];
        foreach ($filtered as $index => $option) {
            $filtered[$index]['id'] = 'c' . ($index + 1);
        }

        return $filtered;
    }
}

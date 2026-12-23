<?php

declare(strict_types=1);

namespace Synth\Managers\LibraryManager;

use Synth\Core\Entities\System\ItemDescriptionCustom;

/**
 * Catalog text for one captured equipped item beyond its base record: the effect of an attached mod (the legendary
 * effects are keyed by their OMOD form) and the named variant of a shared base. Read-only; the equipment prompt renders
 * each answer beside the base description and never in place of it.
 */
final class ItemInstanceDescriptions
{
    /** The named variant pack data file (catalog pack `fallout4-items-named`). */
    private const NAMED_FILE = __DIR__ . '/../../data/fallout4_items_named.json';

    /**
     * Extra text for one validated equipped inventory row of the current turn: ['named_item' => ?array, 'effect' => ?array],
     * each ['name' => string, 'description' => string].
     */
    public static function forItem(array $item): array
    {
        $db = \Synth\Bootstrap::db();
        if (!is_object($db)) return ['named_item' => null, 'effect' => null];
        return [
            'named_item' => self::namedVariant($item['display_name'] ?? null, $item['form_id'] ?? null, $item['origin_plugin'] ?? null, $db),
            'effect' => self::effect($item['mod_form_ids'] ?? null, $db),
        ];
    }

    /**
     * The first attached mod with catalog text, as ['name' => effect name, 'description' => its first sentence], or null.
     * $modFormIds are the capture's runtime FormIDs ("0x" and eight hex digits).
     */
    private static function effect(mixed $modFormIds, object $db): ?array
    {
        if (!is_array($modFormIds) || !array_is_list($modFormIds) || $modFormIds === [] || count($modFormIds) > 32
            || !function_exists('synthGetLoadedGamePluginByRuntimeFormId')) return null;
        $mods = [];
        foreach ($modFormIds as $formId) {
            if (!is_string($formId) || !preg_match('/^0x([0-9A-Fa-f]{8})$/D', $formId, $match)) return null;
            $runtime = strtoupper($match[1]);
            if (str_starts_with($runtime, 'FF') || $runtime === '00000000') continue;
            $light = str_starts_with($runtime, 'FE');
            $local = str_pad(substr($runtime, $light ? -3 : -6), 8, '0', STR_PAD_LEFT);
            $wildcard = $light ? 'FEXXX' . substr($runtime, -3) : 'XX' . substr($runtime, -6);
            $mods[] = [$runtime, $local, $wildcard];
        }
        if ($mods === []) return null;
        // One read finds the mods with any row, so most attachments cost no further query.
        try {
            $described = array_flip(ItemDescriptionCustom::describedIds($db, array_values(array_unique(array_merge(...$mods)))));
        } catch (\Throwable) {
            return null;
        }
        foreach ($mods as [$runtime, $local, $wildcard]) {
            if (!isset($described[$runtime]) && !isset($described[$local]) && !isset($described[$wildcard])) continue;
            $owner = synthGetLoadedGamePluginByRuntimeFormId($runtime)['plugin_name'] ?? null;
            if (!is_string($owner) || $owner === '') continue;
            $record = ItemDescriptionResolver::readMapped($owner, $local, $runtime, $db);
            if ($record === null) continue;
            $text = trim((string)$record['description']);
            // One effect sentence keeps the equipment line short.
            if (preg_match('/^.+?[.!?](?=\s|$)/su', $text, $sentence)) $text = $sentence[0];
            $name = preg_replace('/\s*\(legendary [a-z ]+ effect\)$/iD', '', trim((string)($record['name'] ?? ''))) ?? '';
            return ['name' => $name, 'description' => $text];
        }
        return null;
    }

    /**
     * The named variant an equipped item is, as ['name' => its display name, 'description' => catalog text], or null.
     * Both the display name (ignoring case) and the item's base record must match one reviewed variant. The text is the
     * variant's own row, keyed by its constructor record, so a user row for that key wins and blanks it.
     */
    private static function namedVariant(mixed $displayName, mixed $formId, mixed $plugin, object $db): ?array
    {
        if (!is_string($displayName) || !is_string($formId) || !is_string($plugin)
            || !preg_match('/^0x([0-9A-Fa-f]{8})$/D', $formId, $match)
            || !function_exists('synthGetLoadedGamePluginByName') || !function_exists('synthComputeRuntimeFormIdFromPrefix')) return null;
        static $variants = null;
        if ($variants === null) {
            $variants = [];
            try {
                $pack = json_decode((string)file_get_contents(self::NAMED_FILE), true, 16, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $pack = [];
            }
            foreach (is_array($pack['items'] ?? null) ? $pack['items'] : [] as $row) {
                $carriers = [];
                foreach ($row['carriers'] ?? [] as $carrier) $carriers[strtolower($carrier['plugin']) . '|' . $carrier['baseid']] = true;
                $variants[mb_strtolower($row['display_name'], 'UTF-8')][] = $row + ['carrier_keys' => $carriers];
            }
        }
        $runtime = strtoupper($match[1]);
        $local = str_pad(substr($runtime, str_starts_with($runtime, 'FE') ? -3 : -6), 8, '0', STR_PAD_LEFT);
        foreach ($variants[mb_strtolower(trim($displayName), 'UTF-8')] ?? [] as $row) {
            if (!isset($row['carrier_keys'][strtolower($plugin) . '|' . $local])) continue;
            $prefix = synthGetLoadedGamePluginByName($row['plugin'])['formid_prefix'] ?? null;
            $constructor = is_string($prefix) ? synthComputeRuntimeFormIdFromPrefix($prefix, $row['baseid']) : null;
            if ($constructor === null) return null;
            $record = ItemDescriptionResolver::readMapped($row['plugin'], $row['baseid'], $constructor, $db);
            return $record === null ? null : ['name' => $row['display_name'], 'description' => (string)$record['description']];
        }
        return null;
    }
}

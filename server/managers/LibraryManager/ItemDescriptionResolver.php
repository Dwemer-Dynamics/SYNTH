<?php

declare(strict_types=1);

namespace Synth\Managers\LibraryManager;

use Synth\Core\Entities\System\ItemDescriptionCustom;

/** Read-only advice for a base observation. Never a reservation or permission to commit. */
final class ItemDescriptionResolver
{
    private const BLOCKED = ['description' => null, 'origin' => null, 'eligible' => false];

    /**
     * Supply the current session's raw loaded_plugins list before any deduplication.
     * The caller must establish base (not reference) provenance and session freshness.
     *
     * @return array{description:?string, origin:?string, eligible:bool}
     */
    public static function resolve(
        string $owner,
        string $local,
        string $runtime,
        int $generation,
        int $currentGeneration,
        array $plugins,
        ?object $db = null,
    ): array {
        if ($generation < 1 || $generation > 9007199254740991 || $generation !== $currentGeneration || !array_is_list($plugins)
            || count($plugins) > 512 || !preg_match('/^[A-F0-9]{8}$/D', $runtime)
            || !preg_match('/^[A-F0-9]{8}$/D', $local) || $local === '00000000') {
            return self::BLOCKED;
        }

        $names = $slots = [];
        $prefix = null;
        foreach ($plugins as $plugin) {
            $name = $plugin['plugin_name'] ?? null;
            $light = $plugin['is_light'] ?? null;
            $index = $plugin['partial_index'] ?? null;
            $small = $plugin['small_file_compile_index'] ?? null;
            if (!is_string($name) || strlen($name) > 255 || trim($name) !== $name
                || !preg_match('~^[^/\\\\|\x00-\x1f\x7f]+\.(esp|esm|esl)$~iuD', $name)
                || !is_bool($light) || !is_int($index) || $index < 0 || $index > ($light ? 4095 : 253)
                || ($plugin['compile_index'] ?? null) !== ($light ? 254 : $index)
                || !is_int($small) || $small < 0 || $small > 4095
                || ($light && $small !== $index)) {
                return self::BLOCKED;
            }
            $slot = sprintf($light ? 'FE%03X' : '%02X', $index);
            $folded = mb_strtolower($name, 'UTF-8');
            if (($plugin['formid_prefix'] ?? null) !== $slot || isset($names[$folded]) || isset($slots[$slot])) {
                return self::BLOCKED;
            }
            $names[$folded] = $slots[$slot] = true;
            if ($name === $owner) {
                $prefix = $slot;
            }
        }
        if ($prefix === null || !str_starts_with($runtime, $prefix)
            || str_pad(substr($runtime, strlen($prefix)), 8, '0', STR_PAD_LEFT) !== $local) {
            return self::BLOCKED;
        }

        $result = self::select($owner, $local, $runtime, $db);
        unset($result['record']);
        return $result;
    }

    /** Read a mapped item without granting the caller permission to generate or write text. */
    public static function readMapped(string $owner, string $local, string $runtime, object $db): ?array
    {
        $width = str_starts_with($runtime, 'FE') ? 3 : 6;
        if (!preg_match('/^[A-F0-9]{8}$/D', $runtime) || str_starts_with($runtime, 'FF')
            || $local === '00000000' || str_pad(substr($runtime, -$width), 8, '0', STR_PAD_LEFT) !== $local) {
            return null;
        }
        return self::select($owner, $local, $runtime, $db)['record'] ?? null;
    }

    /**
     * Resolve a mapped item from pre-fetched catalogue rows indexed by uppercase baseid
     * (from ItemDescriptionCustom::catalogueRowsBatch), avoiding per-item DB queries.
     *
     * @param array<string, list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>> $rowsByUpperId
     */
    public static function readMappedFromBatch(string $owner, string $local, string $runtime, array $rowsByUpperId): ?array
    {
        $width = str_starts_with($runtime, 'FE') ? 3 : 6;
        if (!preg_match('/^[A-F0-9]{8}$/D', $runtime) || str_starts_with($runtime, 'FF')
            || $local === '00000000' || str_pad(substr($runtime, -$width), 8, '0', STR_PAD_LEFT) !== $local) {
            return null;
        }
        $wildcard = str_starts_with($runtime, 'FE') ? 'FEXXX'.substr($runtime, -3) : 'XX'.substr($runtime, -6);
        $ids = [$local, $runtime];
        if (strcasecmp($owner, 'Fallout.esm') !== 0) {
            $ids[] = $wildcard;
        }
        $rows = [];
        foreach (array_values(array_unique($ids)) as $id) {
            foreach ($rowsByUpperId[strtoupper($id)] ?? [] as $row) {
                $rows[] = $row;
            }
        }
        return self::selectFromRows($owner, $local, $runtime, $rows)['record'] ?? null;
    }

    // Advice and prompt reads must agree even when an alias was imported after generation.
    private static function select(string $owner, string $local, string $runtime, ?object $db): array
    {
        $wildcard = str_starts_with($runtime, 'FE') ? 'FEXXX'.substr($runtime, -3) : 'XX'.substr($runtime, -6);
        $ids = [$local, $runtime];
        if (strcasecmp($owner, 'Fallout.esm') !== 0) {
            $ids[] = $wildcard;
        }
        try {
            $rows = ItemDescriptionCustom::catalogueRows($db, array_values(array_unique($ids)));
        } catch (\Throwable) {
            return self::BLOCKED;
        }

        return self::selectFromRows($owner, $local, $runtime, $rows);
    }

    /**
     * @param list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}> $rows
     */
    private static function selectFromRows(string $owner, string $local, string $runtime, array $rows): array
    {
        $wildcard = str_starts_with($runtime, 'FE') ? 'FEXXX'.substr($runtime, -3) : 'XX'.substr($runtime, -6);

        // Match explicit plugin keys first. A bare padded local ID can belong to slot 00.
        $ownerKey = mb_strtolower($owner, 'UTF-8');
        $matches = [];
        $blocked = false;
        foreach ($rows as $row) {
            $bare = $row['plugin'] === '';
            if (!$bare && mb_strtolower($row['plugin'], 'UTF-8') !== $ownerKey) {
                continue;
            }
            $id = strtoupper($row['baseid']);
            if ($bare && $id !== $runtime && $id !== $wildcard) {
                continue;
            }
            $origin = $row['origin'];
            $tier = match ($origin) {
                'manual', 'import' => 0,
                'stock' => 1,
                'game', 'picture', 'auto' => 2,
                default => null,
            };
            if ($tier === null) {
                return self::BLOCKED;
            }
            if ($tier === 2 && ($row['plugin'] !== $owner || $row['baseid'] !== $local)) {
                $blocked = true;
                continue;
            }
            $rank = ($bare ? 3 : 0) + ($id === $local ? 0 : ($id === $runtime ? 1 : 2));
            // Case variants at the same priority must never depend on database row order.
            if (isset($matches[$tier][$rank])) {
                $blocked = true;
                if ($row['plugin'] === $owner && $row['baseid'] === $local) {
                    $matches[$tier][$rank] = $row;
                } elseif (($matches[$tier][$rank]['plugin'] ?? null) !== $owner
                    || ($matches[$tier][$rank]['baseid'] ?? null) !== $local) {
                    $matches[$tier][$rank] = [];
                }
                continue;
            }
            $matches[$tier][$rank] = $row;
            $blocked = $blocked || $tier === 0;
        }

        foreach ([0, 1, 2] as $tier) {
            if (!isset($matches[$tier]) || ($tier === 2 && $blocked)) {
                continue;
            }
            ksort($matches[$tier]);
            foreach ($matches[$tier] as $row) {
                if ($row && preg_match('/\S/u', $row['description'] ?? '') === 1) {
                    return ['record' => $row, 'description' => $row['description'], 'origin' => $row['origin'], 'eligible' => false];
                }
            }
        }

        // Only a literal empty picture placeholder can yield to future game text.
        $generated = $matches[2][0] ?? null;
        $available = $generated === null || (($generated['origin'] ?? null) === 'picture' && $generated['description'] === '');
        return ['description' => null, 'origin' => null, 'eligible' => !$blocked && $available];
    }
}

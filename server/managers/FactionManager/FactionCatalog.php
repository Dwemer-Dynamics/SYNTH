<?php

// Resolve faction names, descriptions and visibility for the editor and actor prompts.

declare(strict_types=1);

namespace Synth\Managers\FactionManager;

use Synth\Core\Entities\System\Faction;

final class FactionCatalog {
    public const VISIBILITIES = ['public', 'secret', 'hidden'];
    public const MAX_NAME_LENGTH = 128;
    public const MAX_DESCRIPTION_LENGTH = 480;

    // The editor may display a representative label, but every observed alias can restrict visibility.
    // Only carry the decision back to the caller. Never copy another member's text into a prompt.
    public static function describe(array $row): array {
        $item = self::resolve($row);
        if ($row['visibility'] === null) {
            $item['visibility'] = self::automaticVisibility($row);
            if ($item['visibility'] !== 'public') {
                $item['source'] = 'automatic';
            }
        }
        return $item;
    }

    // Resolve real name and editor ID pairs together, even when the editor shows independent maxima.
    private static function automaticVisibility(array $row): string {
        if (!empty($row['inherited_conflict'])) {
            return 'hidden';
        }
        $visibility = 'public';
        foreach (json_decode($row['evidence'], true, 512, JSON_THROW_ON_ERROR) as [$name, $editor]) {
            $candidate = self::resolve(['game_name' => $name, 'editor_id' => $editor] + $row);
            if ($candidate['visibility'] === 'hidden') {
                return 'hidden';
            }
            if ($candidate['visibility'] === 'secret') {
                $visibility = 'secret';
            }
        }
        return $visibility;
    }

    // Resolve each field independently so a renamed faction keeps its inherited description.
    private static function resolve(array $row): array {
        // Only give a named default to a confirmed base-game editor identity.
        $shipped = $row['owner'] === 'fallout4.esm' && $row['local_formid'] === '0005DE41'
            && strcasecmp($row['editor_id'] ?? '', 'MinutemenFaction') === 0;
        $name = $row['custom_name'] ?? ($row['authored_name'] ?: ($row['stock_name'] ?: ($shipped ? 'Minutemen' : $row['game_name'])));
        $name = trim((string) $name);
        $vendor = !empty($row['vendor_cont']) && $row['vendor_cont'] !== '00000000';
        if ($row['custom_name'] === null && !$row['authored_name'] && !$row['stock_name'] && !$shipped) {
            $name = preg_replace('/(?<=\S) faction$/iu', '', $name);
            if ($vendor) {
                $name = preg_replace('/(?<=\S) (vendor )?services?$/iu', '', $name);
            }
        }
        $description = $row['custom_description'] ?? ($row['authored_description'] ?: ($row['stock_description'] ?? ''));
        $descriptionSource = match (true) {
            $row['custom_description'] !== null => 'Faction edit',
            !empty($row['authored_description']) => 'Your descriptions',
            default => 'Stock',
        };
        $technical = $name === '' || strcasecmp($name, $row['editor_id'] ?? '') === 0
            || preg_match('/(?:_|[a-z]Faction$|^[A-Z]{2,}\d)/u', $name)
            || preg_match('/\b(?:unknown faction|enemy|ally|dialogue|exclusion|player|vendor|quest)\b/iu', $name);
        $secret = preg_match('/\b(?:railroad|institute|infiltrators?|agents?|informants?|cult)\b/iu', $row['game_name'].' '.$name);
        $visibility = $row['visibility'] ?? ($technical ? 'hidden' : ($secret ? 'secret' : 'public'));
        $source = $row['visibility'] !== null ? 'user' : ($shipped && !$technical && !$secret ? 'shipped' : 'automatic');
        $nameSource = match (true) {
            $row['custom_name'] !== null => 'Faction edit',
            !empty($row['authored_name']) => 'Your descriptions',
            !empty($row['stock_name']) => 'Stock',
            $shipped => 'SYNTH',
            default => 'Game',
        };

        return [
            'label' => $name, 'description' => $description,
            'description_source' => $description === '' ? null : $descriptionSource, 'name_source' => $nameSource,
            'visibility' => $name === '' ? 'hidden' : $visibility, 'source' => $source,
            'vendor' => $vendor,
        ];
    }

    /** Use the stored owner, never the current occupant of an old runtime slot. */
    public static function prompt(array $snapshot, bool $nearby): array {
        return self::promptGroups([$snapshot], $nearby)['lines'][0] ?? [];
    }

    /** Resolve one scene in one query. Share only the visibility decision across matching keys. */
    public static function promptGroups(array $snapshots, bool $nearby): array {
        $memberships = [];
        $actors = [];
        foreach ($snapshots as $index => $snapshot) {
            foreach (self::memberships($snapshot) as $entry) {
                $key = strtolower($entry['plugin']).'|'.$entry['local_formid'];
                // Index by profile position because actor labels can also repeat.
                $memberships[] = $entry;
                $actors[$key][$index] = $entry;
            }
        }

        $lines = [];
        $descriptions = [];
        foreach ($memberships ? Faction::catalogue($memberships) : [] as $row) {
            $key = $row['owner'].'|'.$row['local_formid'];
            $visibility = $row['visibility'] ?? self::automaticVisibility($row);
            if ($visibility === 'hidden' || ($nearby && $visibility !== 'public')) {
                continue;
            }
            foreach ($actors[$key] as $index => $entry) {
                if (count($lines[$index] ?? []) >= ($nearby ? 3 : 8)) {
                    continue;
                }
                $item = self::resolve([
                    'game_name' => $row['world_name'] ?? $entry['game_name'],
                    'editor_id' => $entry['editor_id'],
                ] + $row);
                if ($item['label'] === '') {
                    continue;
                }
                $label = preg_replace('/[<>\p{Cc}]+/u', ' ', mb_substr($item['label'], 0, self::MAX_NAME_LENGTH));
                $line = ($visibility === 'secret' ? '[Secret] ' : '').$label;
                if ($item['description'] !== '') {
                    $description = preg_replace('/[<>\p{Cc}]+/u', ' ', mb_substr($item['description'], 0, $nearby ? 96 : 240));
                    if ($nearby) {
                        // Display names can collide across plugins, even when local IDs also match.
                        $descriptions[$key] ??= "## {$label}: {$description}";
                    } else {
                        $line .= ' — '.$description;
                    }
                }
                $lines[$index][] = $line;
            }
        }
        return ['lines' => $lines, 'descriptions' => $descriptions];
    }

    /**
     * Reject unavailable observations and conflicting owners before looking up any descriptions.
     * Derive the local ID from the slot format and check it against the recorded identity.
     */
    private static function memberships(array $snapshot): array {
        if (!in_array($snapshot['faction_observation'] ?? null, ['effective', 'base_only'], true)
            || (array_key_exists('faction_completeness', $snapshot)
                && !in_array($snapshot['faction_completeness'], ['complete', 'partial'], true))) {
            return [];
        }
        $entries = [];
        foreach (array_slice($snapshot['factions'] ?? [], 0, 32) as $entry) {
            $id = $entry['formid'] ?? '';
            if (!is_array($entry) || !is_string($id) || !preg_match('/\A(?!FF)[A-F0-9]{8}\z/', $id)
                || !is_string($entry['plugin'] ?? null) || !is_int($entry['rank'] ?? null) || $entry['rank'] < 0) {
                continue;
            }
            $local = str_pad(substr($id, str_starts_with($id, 'FE') ? -3 : -6), 8, '0', STR_PAD_LEFT);
            if (($entry['local_formid'] ?? '') !== $local
                || str_starts_with($id, '00') !== (strcasecmp($entry['plugin'], 'Fallout4.esm') === 0)
                || (array_key_exists('stable_key', $entry) && $entry['stable_key'] !== $entry['plugin'].'|'.$local)) {
                continue;
            }
            $entries[] = [
                'plugin' => $entry['plugin'], 'local_formid' => $local,
                'game_name' => $entry['name'] ?? '', 'editor_id' => $entry['editor_id'] ?? '',
            ];
        }
        return $entries;
    }
}

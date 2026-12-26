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

    /** Maximum noteworthy non-legendary weapon mod descriptors surfaced per weapon. */
    private const MAX_WEAPON_MOD_TAGS = 3;

    /** Maximum iconic uniform / faction attire cues surfaced on the player's equipment line. */
    private const MAX_ICONIC_ATTIRE_CUES = 2;

    /**
     * Canonical Fallout4.esm non-legendary tactical/visual weapon OMOD local FormIDs (8-hex uppercase),
     * verified directly against Fallout4.esm concrete OMOD records.
     * Each entry maps to [category_key, concise_descriptor].
     */
    private const KNOWN_WEAPON_MODS = [
        '001AC24C' => ['mirv', 'MIRV cluster launcher'],        // mod_Fatman_Barrel_MIRV
        '0005E6D2' => ['barrel', 'plasma flamer barrel'],       // mod_PlasmaGun_BarrelPlasma_Flamer
        '000D2A94' => ['suppressor', 'suppressed'],             // mod_10mm_Muzzle_Suppressor
        '001483F8' => ['suppressor', 'suppressed'],             // mod_CombatRifle_Muzzle_Suppressor
        '0004F47F' => ['suppressor', 'suppressed'],             // mod_HuntingRifle_Muzzle_Suppressor
        '00129DC5' => ['suppressor', 'suppressed'],             // mod_AssaultRifle_Muzzle_Suppressor
        '00148420' => ['scope', 'recon scope'],                 // mod_CombatRifle_Scope_ScopeLong_Recon
        '00187802' => ['scope', 'recon scope'],                 // mod_LaserGun_Scope_ScopeLong_Recon
        '00148415' => ['scope', 'recon scope'],                 // mod_HuntingRifle_Scope_ScopeLong_Recon
        '00188922' => ['scope', 'recon scope'],                 // mod_AssaultRifle_Scope_ScopeLong_Recon
        '001483F9' => ['bayonet', 'bayonet'],                   // mod_CombatShotgun_Muzzle_BayonetLarge
        '001483F4' => ['bayonet', 'bayonet'],                   // mod_CombatRifle_Muzzle_BayonetLarge
        '001483D5' => ['magazine', 'drum magazine'],            // mod_CombatShotgun_Mag_Large
        '001483DB' => ['magazine', 'drum magazine'],            // mod_CombatShotgun_Mag_LargeQuick
        '0018896C' => ['magazine', 'drum magazine'],            // mod_AssaultRifle_Mag_ExtraLarge
        '000BB016' => ['magazine', 'drum magazine'],            // mod_PipeGun_Mag_ExtraLarge
    ];

    /**
     * Display-name fallback rules for noteworthy Fallout 4 weapon attachments (Flat + VR + modded weapons).
     * Ordered by visual/tactical distinctiveness; at most one tag per category key.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const WEAPON_MOD_NAME_RULES = [
        ['mirv', '/\bmirv\b/i', 'MIRV cluster launcher'],
        ['barrel', '/\b(?:cryo(?:lizing|genic)?\s+barrel|crystallizing\s+barrel)\b/i', 'cryo barrel'],
        ['barrel', '/\bplasma\s+(?:flamer|thrower)\b/i', 'plasma flamer barrel'],
        ['barrel', '/\bflamer\s+barrel\b/i', 'flamer barrel'],
        ['barrel', '/\bplasma\s+barrel\b/i', 'plasma barrel'],
        ['suppressor', '/\b(?:suppressed|suppressor|silenced|silencer)\b/i', 'suppressed'],
        ['scope', '/\brecon\b/i', 'recon scope'],
        ['scope', '/\b(?:night[- ]vision\s+scope|sniper\s+scope|long\s+scope|medium\s+scope|short\s+scope|scoped|sniper)\b/i', 'sniper scope'],
        ['bayonet', '/\b(?:bayoneted|bayonet)\b/i', 'bayonet'],
        ['auto_receiver', '/(?<!semi-)(?<!semi\s)\b(?:automatic|full[- ]auto)\b/i', 'automatic receiver'],
        ['magazine', '/\bdrum(?:\s+mag(?:azine)?)?\b/i', 'drum magazine'],
        ['magazine', '/\b(?:extended\s+mag(?:azine)?|large\s+(?:quick\s+eject\s+)?mag(?:azine)?)\b/i', 'extended magazine'],
    ];

    /**
     * Iconic Fallout 4 uniforms, faction attire, and costumes recognized from worn equipment names.
     * Each entry is [category_key, regex, concise_grounded_cue].
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const ICONIC_ATTIRE_RULES = [
        ['vault_111', '/\bvault\s+111\s+jumpsuit\b/i', 'blue-and-gold Vault 111 jumpsuit'],
        ['vault_tec', '/\bvault\s+(\d+)\s+jumpsuit\b/i', 'blue-and-gold Vault $1 jumpsuit'],
        ['vault_tec', '/\bvault[- ]tec\s+jumpsuit\b/i', 'Vault-Tec jumpsuit'],
        ['vault_tec', '/\bvault[- ]tec\s+lab\s+coat\b/i', 'Vault-Tec lab coat'],
        ['vault_tec', '/\bvault[- ]tec\s+security\b/i', 'Vault-Tec security uniform'],
        ['silver_shroud', '/\bsilver\s+shroud\b/i', 'Silver Shroud costume from the pre-war radio serial'],
        ['mechanist', '/\bmechanist(?:\'s)?\s+(?:armor|helmet)\b/i', "the Mechanist's comic-book robot-villain armor"],
        ['bos_elder', '/\b(?:elder\s+)?maxson(?:\'s)?\s+battlecoat\b|\bbrotherhood(?:\s+of\s+steel)?\s+elder\b/i', "Brotherhood of Steel Elder's battlecoat"],
        ['bos', '/\b(?:brotherhood(?:\s+of\s+steel)?\s+(?:uniform|fatigues|knight|paladin|officer|soldier|scribe|recon)|bos\s+(?:uniform|officer|soldier|knight|paladin|scribe|hood)|(?:field|science)\s+scribe(?:\'s)?\s+(?:armor|hat))\b/i', 'Brotherhood of Steel uniform'],
        ['minutemen_general', '/\bminutem[ae]n\s+general(?:\'s)?\s+(?:uniform|coat|hat)\b/i', "Minutemen General's ceremonial coat and uniform"],
        ['minutemen', '/\b(?:minutem[ae]n\s+(?:outfit|uniform|hat)|colonial\s+duster)\b/i', 'Commonwealth Minutemen uniform'],
        ['railroad', '/\brailroad\s+armored\s+coat\b/i', 'Railroad armored coat'],
        ['courser', '/\bcourser\s+uniform\b/i', "Institute Courser's black tactical coat"],
        ['institute', '/\b(?:institute\s+(?:lab\s+coat|division\s+head\s+coat)|father(?:\'s)?\s+lab\s+coat)\b/i', 'Institute lab coat'],
        ['institute', '/\binstitute\s+jumper\b/i', 'Institute jumpsuit'],
        ['grognak', '/\bgrognak(?:\'s)?\s+costume\b/i', "Grognak the Barbarian's pre-war comic costume"],
        ['atom_cats', '/\batom\s+cats\s+jacket\b/i', 'Atom Cats greaser leather jacket'],
        ['children_of_atom', '/\b(?:robes\s+of\s+atom(?:\'s)?\s+devoted|child(?:ren)?\s+of\s+atom|inquisitor(?:\'s)?\s+cowl|zealot(?:\'s)?\s+marine\s+armor|atom(?:\'s)?\s+bulwark)\b/i', 'Children of Atom cultist attire'],
        ['nuka_raider_boss', '/\b(?:overboss\b|nuka[- ]world\s+raider\s+boss)\b/i', 'Nuka-World Raider Overboss armor'],
        ['nuka_raider_boss', '/\b(?:disciples\s+(?:metal|spiked|strapped|wrapped|cowl|armor|helmet|hood|mask)|operators\s+(?:heavy|armored|suit|armor)|pack\s+(?:elephant|buffalo|deer|jaguar|shawl|stuffed|masked|crown|armor))\b/i', 'Nuka-World raider gang armor'],
        ['nuka_girl', '/\bnuka[- ]girl\s+rocketsuit\b/i', 'retro-futuristic Nuka-Girl Rocketsuit'],
    ];

    /**
     * Extra text for one validated equipped inventory row of the current turn:
     * ['named_item' => ?array, 'effect' => ?array, 'mod_tags' => list<string>].
     */
    public static function forItem(array $item): array
    {
        $modTags = self::weaponModTags($item);
        $db = \Synth\Bootstrap::db();
        if (!is_object($db)) return ['named_item' => null, 'effect' => null, 'mod_tags' => $modTags];
        return [
            'named_item' => self::namedVariant($item['display_name'] ?? null, $item['form_id'] ?? null, $item['origin_plugin'] ?? null, $db),
            'effect' => self::effect($item['mod_form_ids'] ?? null, $db),
            'mod_tags' => $modTags,
        ];
    }

    /**
     * Collect all candidate uppercase catalogue IDs (named variants + fitted mods) for a list of equipped items
     * so the caller can fetch every item and mod row in a single batched DB query.
     *
     * @param list<array<string, mixed>> $items
     * @return list<string>
     */
    public static function collectCandidateIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $namedSpec = self::resolveNamedVariantSpec(
                $item['display_name'] ?? null,
                $item['form_id'] ?? null,
                $item['origin_plugin'] ?? null
            );
            if ($namedSpec !== null) {
                $ids[] = strtoupper($namedSpec['baseid']);
                $ids[] = strtoupper($namedSpec['constructor']);
                $runtime = strtoupper($namedSpec['constructor']);
                if (strcasecmp($namedSpec['plugin'], 'Fallout.esm') !== 0) {
                    $ids[] = str_starts_with($runtime, 'FE') ? 'FEXXX' . substr($runtime, -3) : 'XX' . substr($runtime, -6);
                }
            }
            foreach (self::parseModFormIds($item['mod_form_ids'] ?? null) as [$runtime, $local, $wildcard]) {
                $ids[] = $runtime;
                $ids[] = $local;
                $ids[] = $wildcard;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Resolve named_item, effect, and mod_tags for one item from a pre-fetched batch of catalogue rows
     * indexed by uppercase baseid (zero DB queries).
     *
     * @param array<string, mixed> $item
     * @param array<string, list<array{plugin:string,baseid:string,name:?string,description:?string,origin:string}>> $rowsByUpperId
     * @return array{named_item: ?array{name: string, description: string}, effect: ?array{name: string, description: string}, mod_tags: list<string>}
     */
    public static function forItemFromBatch(array $item, array $rowsByUpperId): array
    {
        $modTags = self::weaponModTags($item);
        $named = null;
        $namedSpec = self::resolveNamedVariantSpec(
            $item['display_name'] ?? null,
            $item['form_id'] ?? null,
            $item['origin_plugin'] ?? null
        );
        if ($namedSpec !== null) {
            $record = ItemDescriptionResolver::readMappedFromBatch(
                $namedSpec['plugin'],
                $namedSpec['baseid'],
                $namedSpec['constructor'],
                $rowsByUpperId
            );
            if ($record !== null) {
                $named = ['name' => $namedSpec['display_name'], 'description' => (string) $record['description']];
            }
        }

        $effect = null;
        $mods = self::parseModFormIds($item['mod_form_ids'] ?? null);
        if ($mods !== [] && function_exists('synthGetLoadedGamePluginByRuntimeFormId')) {
            foreach ($mods as [$runtime, $local, $wildcard]) {
                if (!isset($rowsByUpperId[$runtime]) && !isset($rowsByUpperId[$local]) && !isset($rowsByUpperId[$wildcard])) {
                    continue;
                }
                $owner = synthGetLoadedGamePluginByRuntimeFormId($runtime)['plugin_name'] ?? null;
                if (!is_string($owner) || $owner === '') {
                    continue;
                }
                $record = ItemDescriptionResolver::readMappedFromBatch($owner, $local, $runtime, $rowsByUpperId);
                if ($record === null) {
                    continue;
                }
                $text = trim((string) $record['description']);
                if (preg_match('/^.+?[.!?](?=\s|$)/su', $text, $sentence)) {
                    $text = $sentence[0];
                }
                $name = preg_replace('/\s*\(legendary [a-z ]+ effect\)$/iD', '', trim((string) ($record['name'] ?? ''))) ?? '';
                $effect = ['name' => $name, 'description' => $text];
                break;
            }
        }

        return [
            'named_item' => $named,
            'effect' => $effect,
            'mod_tags' => $modTags,
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function parseModFormIds(mixed $modFormIds): array
    {
        if (!is_array($modFormIds) || !array_is_list($modFormIds) || $modFormIds === [] || count($modFormIds) > 32) {
            return [];
        }
        $mods = [];
        foreach ($modFormIds as $formId) {
            if (!is_string($formId) || !preg_match('/^0x([0-9A-Fa-f]{8})$/D', $formId, $match)) {
                return [];
            }
            $runtime = strtoupper($match[1]);
            if (str_starts_with($runtime, 'FF') || $runtime === '00000000') {
                continue;
            }
            $light = str_starts_with($runtime, 'FE');
            $local = str_pad(substr($runtime, $light ? -3 : -6), 8, '0', STR_PAD_LEFT);
            $wildcard = $light ? 'FEXXX' . substr($runtime, -3) : 'XX' . substr($runtime, -6);
            $mods[] = [$runtime, $local, $wildcard];
        }
        return $mods;
    }

    /**
     * @return array{plugin: string, baseid: string, constructor: string, display_name: string}|null
     */
    private static function resolveNamedVariantSpec(mixed $displayName, mixed $formId, mixed $plugin): ?array
    {
        if (!is_string($displayName) || !is_string($formId) || !is_string($plugin)
            || !preg_match('/^0x([0-9A-Fa-f]{8})$/D', $formId, $match)
            || !function_exists('synthGetLoadedGamePluginByName') || !function_exists('synthComputeRuntimeFormIdFromPrefix')) {
            return null;
        }
        static $variants = null;
        if ($variants === null) {
            $variants = [];
            try {
                $pack = json_decode((string) file_get_contents(self::NAMED_FILE), true, 16, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $pack = [];
            }
            foreach (is_array($pack['items'] ?? null) ? $pack['items'] : [] as $row) {
                $carriers = [];
                foreach ($row['carriers'] ?? [] as $carrier) {
                    $carriers[strtolower($carrier['plugin']) . '|' . $carrier['baseid']] = true;
                }
                $variants[mb_strtolower($row['display_name'], 'UTF-8')][] = $row + ['carrier_keys' => $carriers];
            }
        }
        $runtime = strtoupper($match[1]);
        $local = str_pad(substr($runtime, str_starts_with($runtime, 'FE') ? -3 : -6), 8, '0', STR_PAD_LEFT);
        foreach ($variants[mb_strtolower(trim($displayName), 'UTF-8')] ?? [] as $row) {
            if (!isset($row['carrier_keys'][strtolower($plugin) . '|' . $local])) {
                continue;
            }
            $prefix = synthGetLoadedGamePluginByName($row['plugin'])['formid_prefix'] ?? null;
            $constructor = is_string($prefix) ? synthComputeRuntimeFormIdFromPrefix($prefix, $row['baseid']) : null;
            if ($constructor === null) {
                return null;
            }
            return [
                'plugin' => $row['plugin'],
                'baseid' => $row['baseid'],
                'constructor' => $constructor,
                'display_name' => $row['display_name'],
            ];
        }
        return null;
    }

    /**
     * Concise, capped natural descriptors for noteworthy non-legendary Fallout 4 weapon attachments, derived from
     * `mod_form_ids` and the weapon's display name (works on both Flat and VR with zero DB dependency).
     *
     * @return list<string>
     */
    public static function weaponModTags(array $item): array
    {
        if (isset($item['form_type']) && $item['form_type'] !== 43) {
            return [];
        }

        $tagsByCategory = [];
        $modFormIds = $item['mod_form_ids'] ?? null;
        if (is_array($modFormIds) && array_is_list($modFormIds)) {
            foreach (array_slice($modFormIds, 0, 32) as $formId) {
                if (!is_string($formId) || !preg_match('/^0x([0-9A-Fa-f]{8})$/D', $formId, $match)) {
                    continue;
                }
                $runtime = strtoupper($match[1]);
                // Match canonical Fallout4.esm OMOD FormIDs (master index 00).
                if (isset(self::KNOWN_WEAPON_MODS[$runtime])) {
                    [$category, $label] = self::KNOWN_WEAPON_MODS[$runtime];
                    $tagsByCategory[$category] ??= $label;
                }
            }
        }

        $displayName = is_string($item['display_name'] ?? null) ? trim($item['display_name']) : '';
        if ($displayName !== '') {
            foreach (self::WEAPON_MOD_NAME_RULES as [$category, $pattern, $label]) {
                if (isset($tagsByCategory[$category])) {
                    continue;
                }
                if (preg_match($pattern, $displayName) === 1) {
                    $tagsByCategory[$category] = $label;
                }
            }
        }

        if ($tagsByCategory === []) {
            return [];
        }

        // Order by tactical/visual distinctiveness and cap cleanly so prompts stay tight.
        $order = ['mirv', 'barrel', 'suppressor', 'scope', 'bayonet', 'auto_receiver', 'magazine'];
        $ordered = [];
        foreach ($order as $category) {
            if (isset($tagsByCategory[$category])) {
                $ordered[] = $tagsByCategory[$category];
                if (count($ordered) >= self::MAX_WEAPON_MOD_TAGS) {
                    break;
                }
            }
        }

        return $ordered;
    }

    /**
     * Recognizes iconic Fallout 4 uniforms, faction attire, and costumes from observed worn equipment.
     * Returns an empty list for ordinary armor/clothing so prompts stay bloat-free.
     *
     * @param array<int, mixed> $items Equipped item rows (form_type 29) or item display-name strings.
     * @return list<string>
     */
    public static function iconicAttireCues(array $items): array
    {
        $cuesByCategory = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $name = trim($item);
            } elseif (is_array($item)) {
                if (isset($item['form_type']) && $item['form_type'] !== 29) {
                    continue;
                }
                $name = is_string($item['display_name'] ?? null) ? trim($item['display_name']) : '';
            } else {
                continue;
            }
            if ($name === '') {
                continue;
            }

            foreach (self::ICONIC_ATTIRE_RULES as [$category, $pattern, $template]) {
                if (isset($cuesByCategory[$category])) {
                    continue;
                }
                if (preg_match($pattern, $name, $match) === 1) {
                    $cue = $template;
                    if (isset($match[1]) && str_contains($cue, '$1')) {
                        $cue = str_replace('$1', $match[1], $cue);
                    }
                    // More specific variants supersede generic ones regardless of inventory order.
                    if ($category === 'vault_tec' && isset($cuesByCategory['vault_111'])) {
                        break;
                    }
                    if ($category === 'vault_111') {
                        unset($cuesByCategory['vault_tec']);
                    }
                    if ($category === 'minutemen' && isset($cuesByCategory['minutemen_general'])) {
                        break;
                    }
                    if ($category === 'minutemen_general') {
                        unset($cuesByCategory['minutemen']);
                    }
                    if ($category === 'bos' && isset($cuesByCategory['bos_elder'])) {
                        break;
                    }
                    if ($category === 'bos_elder') {
                        unset($cuesByCategory['bos']);
                    }
                    $cuesByCategory[$category] = $cue;
                    break;
                }
            }
        }

        return array_slice(array_values($cuesByCategory), 0, self::MAX_ICONIC_ATTIRE_CUES);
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

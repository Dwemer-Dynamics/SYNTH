<?php

// PerkDescriptions: short generic descriptions of the perk ranks of the seven official Fallout 4 masters, keyed by plugin
// and local FormID (resources/perk-descriptions/fallout4.json). A world event comment on a perk the player took adds the
// rank's description. Rules: README.md.

declare(strict_types=1);

namespace Synth\Managers\Fallout4;

final class PerkDescriptions
{
    private const FILE = __DIR__ . '/../../resources/perk-descriptions/fallout4.json';

    /** @var array<string, string>|null */
    private static ?array $descriptions = null;

    /**
     * The shipped description of one perk rank, or null when the pack has none. $formId is the runtime ID
     * (0x and eight hex digits); every official master is a full plugin, so its local ID is the low six digits.
     */
    public static function describe(string $plugin, string $formId): ?string
    {
        if (self::$descriptions === null) {
            self::$descriptions = [];
            $document = json_decode((string) file_get_contents(self::FILE), true, 512, JSON_THROW_ON_ERROR);
            foreach ($document['perks'] as $perk) {
                self::$descriptions[strtolower($perk['plugin']) . '|' . $perk['local_formid']] = $perk['description'];
            }
        }
        return self::$descriptions[strtolower($plugin) . '|00' . strtoupper(substr($formId, -6))] ?? null;
    }
}

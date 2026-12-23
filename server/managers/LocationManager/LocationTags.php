<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

// LocationTags: the Fallout 4 tags the server derives from a location's keyword editor IDs (docs/LOCATION-CATALOG.md, 4.3).
//
// One closed table, so a prompt only ever sees words this file defines; an unknown keyword is stored with the record and
// produces no tag. The client sends keywords only, never a derived value. A location with a workshop marker is a workshop
// whatever its keywords say. The keyword list is the vanilla reading of the design and is to be confirmed against a real
// export; adding a keyword here needs no migration (tags are recomputed from the stored keywords on the next batch).

final class LocationTags
{
    public const TAGS = ['city', 'settlement', 'workshop', 'vault', 'dungeon', 'inhabited', 'military', 'raider', 'inn', 'shop'];

    // Keyword editor ID => tags, in the order a prompt names them.
    private const KEYWORDS = [
        'LocTypeCity' => ['city'],
        'LocTypeTown' => ['settlement'],
        'LocTypeSettlement' => ['settlement'],
        'LocTypeWorkshopSettlement' => ['settlement', 'workshop'],
        'LocTypeWorkshop' => ['workshop'],
        'LocTypeVault' => ['vault'],
        'LocTypeDungeon' => ['dungeon'],
        'LocTypeClearable' => [],
        'LocTypeInhabited' => ['inhabited'],
        'LocTypeMilitaryBase' => ['military'],
        'LocTypeMilitary' => ['military'],
        'LocTypeRaider' => ['raider'],
        'LocTypeRaiderOutpost' => ['raider'],
        'LocTypeInn' => ['inn'],
        'LocTypeBar' => ['inn'],
        'LocTypeStore' => ['shop'],
        'LocTypeShop' => ['shop'],
    ];

    // The words a tag reads as in a prompt sentence ("Diamond City is a city.").
    private const NOUNS = ['city' => 'a city', 'settlement' => 'a settlement', 'workshop' => 'a workshop settlement', 'vault' => 'a vault',
        'dungeon' => 'a dangerous place', 'inhabited' => 'inhabited', 'military' => 'a military site', 'raider' => 'a raider hideout',
        'inn' => 'an inn', 'shop' => 'a shop'];

    /**
     * The tags of a keyword list, in table order, without duplicates.
     *
     * @param list<string> $keywords
     * @return list<string>
     */
    public static function fromKeywords(array $keywords, bool $hasWorkshopMarker = false): array
    {
        $found = [];
        foreach ($keywords as $keyword) {
            foreach (self::KEYWORDS[$keyword] ?? [] as $tag) $found[$tag] = true;
        }
        if ($hasWorkshopMarker) $found['workshop'] = true;

        return array_values(array_filter(self::TAGS, static fn(string $tag): bool => isset($found[$tag])));
    }

    /** Whether a tag list makes the location a region anchor (a city or a settlement). @param list<string> $tags */
    public static function isRegion(array $tags): bool
    {
        return in_array('city', $tags, true) || in_array('settlement', $tags, true);
    }

    /**
     * The most telling description of a tag list for a prompt, or null. Workshop wins over settlement, a city over both.
     *
     * @param list<string> $tags
     */
    public static function noun(array $tags): ?string
    {
        foreach (['city', 'vault', 'workshop', 'settlement', 'military', 'raider', 'inn', 'shop', 'dungeon'] as $tag) {
            if (in_array($tag, $tags, true)) return self::NOUNS[$tag];
        }

        return null;
    }
}

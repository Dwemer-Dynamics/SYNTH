<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;
use Synth\Core\Entities\System\LocationOverride;
use Synth\Core\Entities\System\LocationPlace;

// LocationVicinity: the catalog lines a native turn's situation may carry (docs/LOCATION-CATALOG.md, section 5).
//
//   place  what the catalog adds to the ancestry line: the kind of the current place, or of the city or settlement it lies in
//          ("Diamond City is a city.").
//   near   the nearest places this playthrough has discovered or named, with a rough distance ("Known places nearby: Concord
//          (about 300 m).").
//   named  outdoors, the place the player named that the anchor lies in ("Red Rocket Camp is a place the player named."),
//          with its description (LocationPlaces: this playthrough's places and the shared ones).
//   about  the description the player gave the current game location ("Diamond City: ...", Locations page override).
//
// The player's game location overrides (core_location_override) apply to all of them: a shown name replaces the game's name,
// and a hidden location is never named, in these lines, in the current-location line ("names") or in the world location
// string ("world_location", worldLocation()).
//
// Both stay inside the current map worldspace: the Commonwealth, Far Harbor and Nuka-World never share a distance, and a
// region on another map is not named. The near line names discovered locations only, so an NPC is never told of a place the
// player has not found. Catalog text is untrusted game data, and a named place's name and description are the player's own text:
// both are length-bounded here and reach the prompt only as values of the JSON situation object, never as instructions.
// Read-only; any failure leaves the lines out.

final class LocationVicinity
{
    // Fallout 4 units per metre (one unit is 1.428 cm).
    private const UNITS_PER_METRE = 70.0;
    // Places further than this from the anchor are not "nearby", unless LOCATION_NEAR_METRES says otherwise.
    private const NEAR_METRES = 1200;
    public const NEAR_LIMIT = 3;
    private const NAME_BYTES = 80;
    private const NAMED_BYTES = 200;
    private const ABOUT_BYTES = 200;

    /**
     * The place note, near line, named-place line and location_about line for a context payload, each '' when there is
     * nothing to say, with the overrides of the current location and its ancestry ("names": key "<plugin>|<local id>" => the
     * shown name, or null when hidden) and the world location string to use ("world_location": null keeps the payload's).
     *
     * @return array{place: string, near: string, named: string, about: string, names: array<string, ?string>, world_location: ?string}
     */
    public static function lines(array $payload, object $db): array
    {
        $none = ['place' => '', 'near' => '', 'named' => '', 'about' => '', 'names' => [], 'world_location' => null];
        $world = is_array($payload['world'] ?? null) ? $payload['world'] : null;
        $playthrough = $payload['playthrough_id'] ?? null;
        if ($world === null || !is_string($playthrough) || $playthrough === '') return $none;
        try {
            $locations = LocationDao::current($db);
            $place = null;
            $ref = self::localRef($world['location_ref'] ?? null);
            if ($ref !== null) $place = $locations->placeFacts($ref[0], $ref[1], $playthrough);
            $currentMap = self::currentMap($world, $place, $db);
            $anchor = $currentMap === null ? null : self::anchor($payload, $world, $place, $currentMap);
            $named = $anchor === null ? [] : self::namedNear($db, $playthrough, $currentMap, $anchor);
            // Outdoors only: the anchor stands inside the nearest named place whose radius reaches it.
            $inside = null;
            foreach (($world['interior'] ?? null) === false ? $named : [] as $candidate) {
                if ($candidate['distance'] <= $candidate['radius']) { $inside = $candidate; break; }
            }

            $overrides = self::overrides($world, $db);
            $names = [];
            foreach ($overrides as $key => $override) {
                if ($override['hidden'] || $override['shown_name'] !== null) $names[$key] = $override['hidden'] ? null : self::name($override['shown_name']);
            }
            $refKey = $ref === null ? null : $ref[0].'|'.$ref[1];

            return ['place' => self::placeNote($place, $currentMap),
                'near' => self::nearLine($place, $currentMap, $anchor, $named, $inside, $playthrough, $locations),
                'named' => $inside === null ? '' : self::namedLine($inside),
                'about' => self::aboutLine($place),
                'names' => $names,
                'world_location' => self::shownLocation(is_string($world['location'] ?? null) ? $world['location'] : '',
                    $refKey === null ? null : ($overrides[$refKey] ?? null))];
        } catch (\Throwable) {
            return $none;
        }
    }

    /**
     * The world location string with the player's override of the current catalog location applied (data_location.php,
     * WorldManager): its shown name, or '' when it is hidden, but only when the string is that location's game name. Unchanged
     * without a catalog location, an override, the `location.vicinity` setting or a database.
     */
    public static function worldLocation(?array $world, string $location, ?object $db): string
    {
        $ref = self::localRef($world['location_ref'] ?? null);
        if ($world === null || $db === null || $ref === null || trim($location) === '' || !self::enabled($db)) return $location;
        $key = $ref[0].'|'.$ref[1];
        try {
            $override = LocationOverride::forKeys($db, [$key])[$key] ?? null;
        } catch (\Throwable) {
            return $location;
        }

        return self::shownLocation($location, $override) ?? $location;
    }

    /** The overrides of the current location and its ancestry, keyed "<lowercase plugin>|<local id>"; [] on any failure. */
    private static function overrides(array $world, object $db): array
    {
        $keys = [];
        $ref = self::localRef($world['location_ref'] ?? null);
        if ($ref !== null) $keys[] = $ref[0].'|'.$ref[1];
        $chain = $world['location_ancestry']['chain'] ?? null;
        foreach (is_array($chain) ? array_slice($chain, 0, 8) : [] as $entry) {
            if (is_array($entry) && is_string($entry['origin_plugin'] ?? null) && is_string($entry['local_form_id'] ?? null)
                && preg_match('/^0x[0-9A-F]{6}$/D', $entry['local_form_id']) === 1) {
                $keys[] = strtolower($entry['origin_plugin']).'|'.hexdec(substr($entry['local_form_id'], 2));
            }
        }
        if ($keys === []) return [];
        try {
            return LocationOverride::forKeys($db, $keys);
        } catch (\Throwable) {
            return [];
        }
    }

    /** $location with $override applied when it is the overridden location's game name: shown name, '' when hidden; else null. */
    private static function shownLocation(string $location, ?array $override): ?string
    {
        if ($override === null || trim($location) === '' || mb_strtolower(trim($location)) !== mb_strtolower(trim($override['name']))) return null;
        if ($override['hidden']) return '';

        return $override['shown_name'] === null ? null : self::name($override['shown_name']);
    }

    /** Whether the setting `location.vicinity` (LOCATION_VICINITY) allows the lines; on unless stored or configured off. */
    public static function enabled(?object $db): bool
    {
        $layers = [\Synth\Bootstrap::config('LOCATION_VICINITY') ?? null];
        if ($db !== null) {
            try {
                require_once dirname(__DIR__, 2).'/core/dbmanager/dao/GeneralSettingsDao.php';
                $layers[] = (new \Synth\Core\DbManager\Dao\GeneralSettingsDao($db))->value('LOCATION_VICINITY');
            } catch (\Throwable) {
                $layers[] = null;
            }
        }
        foreach ($layers as $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) continue;
            return !in_array(is_string($value) ? strtolower(trim($value)) : $value, [false, 0, '0', 'false', 'off', 'no'], true);
        }

        return true;
    }

    /** The plugin-local key of a scene reference ([plugin, local id]); null for runtime (FF) forms. @return array{0: string, 1: int}|null */
    public static function localRef($reference): ?array
    {
        if (!is_array($reference) || !is_string($reference['form_id'] ?? null) || !is_string($reference['origin_plugin'] ?? null)
            || preg_match('/^0x[0-9A-Fa-f]{8}$/D', $reference['form_id']) !== 1) return null;
        $runtime = (int) hexdec(substr($reference['form_id'], 2));
        $prefix = $runtime >> 24;
        if ($prefix === 0xFF) return null;
        $local = $prefix === 0xFE ? $runtime & 0xFFF : $runtime & 0xFFFFFF;

        return $local === 0 ? null : [strtolower($reference['origin_plugin']), $local];
    }

    /** The map the player is on: the exterior worldspace's map, else the current place's. */
    public static function currentMap(array $world, ?array $place, object $db): ?int
    {
        if (($world['interior'] ?? null) === false) {
            $worldspace = self::localRef($world['scene']['worldspace'] ?? null);
            if ($worldspace !== null) return WorldspaceDao::current($db)->mapOfRef($worldspace[0], $worldspace[1]);
        }

        return $place['map_worldspace_id'] ?? null;
    }

    /** The kind of the current place or of its region on the same map, as one sentence. */
    private static function placeNote(?array $place, ?int $currentMap): string
    {
        // A location the player hid is never named, so nothing is said of it or of the region it lies in.
        if ($place === null || ($place['hidden'] ?? false)) return '';
        $sentences = [];
        $shown = $place['shown_name'] ?? $place['name'];
        $own = LocationTags::noun($place['tags']);
        if ($own !== null) $sentences[] = self::name($shown).' is '.$own.'.';
        $regionOnMap = $place['region_map_worldspace_id'] !== null && $place['region_map_worldspace_id'] === ($currentMap ?? $place['map_worldspace_id']);
        if ($place['region_id'] !== null && $place['region_id'] !== $place['location_id'] && $place['region_name'] !== null && $regionOnMap
            && !($place['region_hidden'] ?? false)) {
            $noun = LocationTags::noun($place['region_tags']);
            $sentences[] = self::name($shown).' lies within '.self::name($place['region_shown_name'] ?? $place['region_name']).($noun === null ? '.' : ', '.$noun.'.');
        }

        return implode(' ', $sentences);
    }

    /**
     * Where the player is taken to be on the current map: the current place's catalog position, else outdoors the nearest
     * observed actor within 2000 units (the context carries no exact player position). @return array{0: float, 1: float}|null
     */
    private static function anchor(array $payload, array $world, ?array $place, int $currentMap): ?array
    {
        $anchor = null;
        if ($place !== null && $place['map_x'] !== null && $place['map_worldspace_id'] === $currentMap) {
            $anchor = [$place['map_x'], $place['map_y']];
        } elseif (($world['interior'] ?? null) === false) {
            // Outdoors with no placed location: the nearest observed actor stands beside the player, in the same worldspace.
            $best = null;
            foreach (is_array($payload['actor_states'] ?? null) ? $payload['actor_states'] : [] as $state) {
                $position = is_array($state) ? ($state['position'] ?? null) : null;
                if (!is_array($position) || !is_numeric($position['x'] ?? null) || !is_numeric($position['y'] ?? null)) continue;
                $distance = is_numeric($state['distance'] ?? null) ? (float) $state['distance'] : INF;
                if ($best === null || $distance < $best[2]) $best = [(float) $position['x'], (float) $position['y'], $distance];
            }
            if ($best !== null && $best[2] <= 2000.0) $anchor = [$best[0], $best[1]];
        }

        return $anchor;
    }

    /**
     * Up to three discovered or named places near the anchor, nearest first, on the current map only. The named place the
     * anchor stands in has its own line and is left out here.
     */
    private static function nearLine(?array $place, ?int $currentMap, ?array $anchor, array $named, ?array $inside, string $playthrough, LocationDao $locations): string
    {
        if ($currentMap === null || $anchor === null) return '';
        $exclude = $place === null ? [] : array_values(array_filter([$place['location_id'], $place['region_id']], 'is_int'));
        $candidates = [];
        $reach = self::nearUnits();
        // Hidden Places leaves names out, so more places are read to still fill the line.
        $hidden = array_filter(array_map('trim', explode(',', mb_strtolower((string) self::setting('LOCATION_BLACKLIST')))), static fn (string $name): bool => $name !== '');
        foreach ($locations->nearestDiscovered($currentMap, $anchor[0], $anchor[1], $playthrough, $exclude, $hidden === [] ? self::NEAR_LIMIT : 8) as $near) {
            if ($near['distance'] <= $reach) $candidates[] = [$near['distance'], $near['name']];
        }
        foreach ($named as $near) {
            if ($inside === null || $near['place_id'] !== $inside['place_id']) $candidates[] = [$near['distance'], $near['name']];
        }
        foreach ($hidden as $name) {
            $candidates = array_filter($candidates, static fn (array $near): bool => !str_contains(mb_strtolower($near[1]), $name));
        }
        usort($candidates, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $parts = [];
        $beside = (float) self::setting('LOCATION_BESIDE_METRES') * self::UNITS_PER_METRE;
        foreach (array_slice($candidates, 0, self::NEAR_LIMIT) as [$distance, $name]) {
            if ($beside > 0 && $distance <= $beside) {
                $parts[] = self::name($name).' (right here)';
                continue;
            }
            $metres = (int) max(50, round($distance / self::UNITS_PER_METRE / 50) * 50);
            $parts[] = self::name($name).' (about '.($metres >= 1000 ? number_format($metres / 1000, 1).' km' : $metres.' m').')';
        }

        return $parts === [] ? '' : 'Known places nearby: '.implode(', ', $parts).'.';
    }

    /** How far a nearby place may be, in game units (LOCATION_NEAR_METRES). */
    private static function nearUnits(): float
    {
        return (self::setting('LOCATION_NEAR_METRES') ?? self::NEAR_METRES) * self::UNITS_PER_METRE;
    }

    /** A setting's value, or null when it cannot be read. */
    private static function setting(string $key): mixed
    {
        try {
            return \Synth\Managers\ConfigManager\ConfigManager::shared()->effective($key);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The named places the playthrough sees within reach of the anchor, nearest first; [] when they cannot be read. */
    private static function namedNear(object $db, string $playthrough, int $currentMap, array $anchor): array
    {
        try {
            return LocationPlace::near($db, $playthrough, $currentMap, $anchor[0], $anchor[1], self::nearUnits());
        } catch (\Throwable) {
            return [];
        }
    }

    /** "<shown name>: <description>" for the current game location the player described and did not hide, at most 200 bytes. */
    private static function aboutLine(?array $place): string
    {
        if ($place === null || ($place['hidden'] ?? false)) return '';
        $description = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) ($place['description'] ?? '')));
        if ($description === '') return '';

        return rtrim(mb_strcut(self::name($place['shown_name'] ?? $place['name']).': '.$description, 0, self::ABOUT_BYTES, 'UTF-8'));
    }

    /** "<name> is a place the player named (camp, home)." with its types and description, on one line of at most 200 bytes. */
    private static function namedLine(array $place): string
    {
        $description = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) ($place['description'] ?? '')));
        // Types are only ever LocationPlaces::CUSTOM_TAGS, the server's own words.
        $types = array_values(array_intersect(LocationPlaces::CUSTOM_TAGS, $place['tags'] ?? []));
        $line = self::name($place['name']).' is a place the player named'.($types === [] ? '' : ' ('.implode(', ', $types).')').'.'
            .($description === '' ? '' : ' '.$description);

        return rtrim(mb_strcut($line, 0, self::NAMED_BYTES, 'UTF-8'));
    }

    /** A catalog name bounded for a prompt, without control characters. */
    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));

        return mb_strcut($name, 0, self::NAME_BYTES, 'UTF-8');
    }
}

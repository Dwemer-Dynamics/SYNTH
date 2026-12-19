<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;
use Synth\Core\Entities\System\LocationPlace;

// LocationVicinity: the catalog lines a native turn's situation may carry (docs/LOCATION-CATALOG.md, section 5).
//
//   place  what the catalog adds to the ancestry line: the kind of the current place, or of the city or settlement it lies in
//          ("Diamond City is a city.").
//   near   the nearest places this playthrough has discovered or named, with a rough distance ("Known places nearby: Concord
//          (about 300 m).").
//   named  outdoors, the place the player named that the anchor lies in ("Red Rocket Camp is a place the player named."),
//          with its description (LocationPlaces).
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
    // Places further than this from the anchor are not "nearby" (about 1.2 km).
    public const NEAR_UNITS = 84000.0;
    public const NEAR_LIMIT = 3;
    private const NAME_BYTES = 80;
    private const NAMED_BYTES = 200;

    /**
     * The place note, near line and named-place line for a context payload, each '' when there is nothing to say.
     *
     * @return array{place: string, near: string, named: string}
     */
    public static function lines(array $payload, object $db): array
    {
        $none = ['place' => '', 'near' => '', 'named' => ''];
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

            return ['place' => self::placeNote($place, $currentMap),
                'near' => self::nearLine($place, $currentMap, $anchor, $named, $inside, $playthrough, $locations),
                'named' => $inside === null ? '' : self::namedLine($inside)];
        } catch (\Throwable) {
            return $none;
        }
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
        if ($place === null) return '';
        $sentences = [];
        $own = LocationTags::noun($place['tags']);
        if ($own !== null) $sentences[] = self::name($place['name']).' is '.$own.'.';
        $regionOnMap = $place['region_map_worldspace_id'] !== null && $place['region_map_worldspace_id'] === ($currentMap ?? $place['map_worldspace_id']);
        if ($place['region_id'] !== null && $place['region_id'] !== $place['location_id'] && $place['region_name'] !== null && $regionOnMap) {
            $noun = LocationTags::noun($place['region_tags']);
            $sentences[] = self::name($place['name']).' lies within '.self::name($place['region_name']).($noun === null ? '.' : ', '.$noun.'.');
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
        foreach ($locations->nearestDiscovered($currentMap, $anchor[0], $anchor[1], $playthrough, $exclude, self::NEAR_LIMIT) as $near) {
            if ($near['distance'] <= self::NEAR_UNITS) $candidates[] = [$near['distance'], $near['name']];
        }
        foreach ($named as $near) {
            if ($inside === null || $near['place_id'] !== $inside['place_id']) $candidates[] = [$near['distance'], $near['name']];
        }
        usort($candidates, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $parts = [];
        foreach (array_slice($candidates, 0, self::NEAR_LIMIT) as [$distance, $name]) {
            $metres = (int) max(50, round($distance / self::UNITS_PER_METRE / 50) * 50);
            $parts[] = self::name($name).' (about '.($metres >= 1000 ? number_format($metres / 1000, 1).' km' : $metres.' m').')';
        }

        return $parts === [] ? '' : 'Known places nearby: '.implode(', ', $parts).'.';
    }

    /** The playthrough's named places within NEAR_UNITS of the anchor, nearest first; [] when they cannot be read. */
    private static function namedNear(object $db, string $playthrough, int $currentMap, array $anchor): array
    {
        try {
            return LocationPlace::near($db, $playthrough, $currentMap, $anchor[0], $anchor[1], self::NEAR_UNITS, LocationPlace::MAX_PER_PLAYTHROUGH);
        } catch (\Throwable) {
            return [];
        }
    }

    /** "<name> is a place the player named." and its description, on one line of at most 200 bytes. */
    private static function namedLine(array $place): string
    {
        $description = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) ($place['description'] ?? '')));
        $line = self::name($place['name']).' is a place the player named.'.($description === '' ? '' : ' '.$description);

        return rtrim(mb_strcut($line, 0, self::NAMED_BYTES, 'UTF-8'));
    }

    /** A catalog name bounded for a prompt, without control characters. */
    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));

        return mb_strcut($name, 0, self::NAME_BYTES, 'UTF-8');
    }
}

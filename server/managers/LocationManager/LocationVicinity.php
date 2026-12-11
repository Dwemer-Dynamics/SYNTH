<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\DbManager\Dao\LocationDao;
use Synth\Core\DbManager\Dao\WorldspaceDao;

// LocationVicinity: the two catalog lines a native turn's situation may carry (docs/LOCATION-CATALOG.md, section 5).
//
//   place  what the catalog adds to the ancestry line: the kind of the current place, or of the city or settlement it lies in
//          ("Diamond City is a city.").
//   near   the nearest places this playthrough has discovered, with a rough distance ("Known places nearby: Concord (about
//          300 m).").
//
// Both stay inside the current map worldspace: the Commonwealth, Far Harbor and Nuka-World never share a distance, and a
// region on another map is not named. The near line names discovered locations only, so an NPC is never told of a place the
// player has not found. Catalog text is untrusted game data: it is length-bounded here and reaches the prompt only as values
// of the JSON situation object, never as instructions. Read-only; any failure leaves the lines out.

final class LocationVicinity
{
    // Fallout 4 units per metre (one unit is 1.428 cm).
    private const UNITS_PER_METRE = 70.0;
    // Places further than this from the anchor are not "nearby" (about 1.2 km).
    public const NEAR_UNITS = 84000.0;
    public const NEAR_LIMIT = 3;
    private const NAME_BYTES = 80;

    /**
     * The place note and near line for a context payload, each '' when there is nothing to say.
     *
     * @return array{place: string, near: string}
     */
    public static function lines(array $payload, object $db): array
    {
        $none = ['place' => '', 'near' => ''];
        $world = is_array($payload['world'] ?? null) ? $payload['world'] : null;
        $playthrough = $payload['playthrough_id'] ?? null;
        if ($world === null || !is_string($playthrough) || $playthrough === '') return $none;
        try {
            $locations = LocationDao::current($db);
            $place = null;
            $ref = self::localRef($world['location_ref'] ?? null);
            if ($ref !== null) $place = $locations->placeFacts($ref[0], $ref[1], $playthrough);
            $currentMap = self::currentMap($world, $place, $db);

            return ['place' => self::placeNote($place, $currentMap), 'near' => self::nearLine($payload, $world, $place, $currentMap, $playthrough, $locations)];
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
    private static function currentMap(array $world, ?array $place, object $db): ?int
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

    /** Up to three discovered places near the anchor, on the current map only. */
    private static function nearLine(array $payload, array $world, ?array $place, ?int $currentMap, string $playthrough, LocationDao $locations): string
    {
        if ($currentMap === null) return '';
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
        if ($anchor === null) return '';
        $exclude = $place === null ? [] : array_values(array_filter([$place['location_id'], $place['region_id']], 'is_int'));
        $parts = [];
        foreach ($locations->nearestDiscovered($currentMap, $anchor[0], $anchor[1], $playthrough, $exclude, self::NEAR_LIMIT) as $near) {
            if ($near['distance'] > self::NEAR_UNITS) break;
            $metres = (int) max(50, round($near['distance'] / self::UNITS_PER_METRE / 50) * 50);
            $parts[] = self::name($near['name']).' (about '.($metres >= 1000 ? number_format($metres / 1000, 1).' km' : $metres.' m').')';
        }

        return $parts === [] ? '' : 'Known places nearby: '.implode(', ', $parts).'.';
    }

    /** A catalog name bounded for a prompt, without control characters. */
    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));

        return mb_strcut($name, 0, self::NAME_BYTES, 'UTF-8');
    }
}

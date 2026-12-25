<?php

// The flat menu's Background Life map (CHIM 4 parity: chevo's bgl/map and bgl/positions for the in-game Map tab). It reads
// BglMap::view for the playthrough of the menu's acknowledged context and keeps only what the in-game map draws: the maps,
// the catalog places on them and one point per enrolled NPC that has one. Read-only.
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglHistory;

final class BglPageMap
{
    // The answer, as synthApiSend writes it, stays under this; the native decoder takes the same ceiling.
    public const MAX_BYTES = 262144;
    // Coordinates past this are not a real place in any Fallout 4 worldspace; the native decoder takes the same range.
    private const MAX_COORDINATE = 1000000;
    // The place kinds the map draws, most telling first (LocationTags::TAGS); a place with none of them is a plain place.
    private const KINDS = ['city', 'vault', 'workshop', 'settlement', 'military', 'raider', 'inn', 'shop', 'dungeon'];

    /**
     * The map of the roster the page shows, bound to the exact context and opening like bgl.page.v1. NPCs are named by their
     * form id, which the page matches to its roster rows; no actor handle is needed.
     *
     * @return array{ok: true, type: string, request: array<string, mixed>, maps: list<array<string, mixed>>,
     *     places: list<array<string, mixed>>, npcs: list<array<string, mixed>>}
     */
    public static function read(array $input): array
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['context_request_id', 'context_sequence', 'generation', 'opening', 'playthrough_id', 'request_id',
            'session_id', 'type'] || $input['type'] !== 'bgl.map.v1') {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id', 'opening'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }

        return BglHistory::nativePage($input, static function () use ($input): array {
            $pt = $input['playthrough_id'];
            // The map needs where each NPC is, not its inner life, letters or meetings.
            $view = BglMap::view($pt, BglRoster::overview($pt, false, false));
            $inside = static fn (float $value): bool => abs($value) <= self::MAX_COORDINATE;
            $clamp = static fn (float $value): int => (int) max(-self::MAX_COORDINATE, min(self::MAX_COORDINATE, $value));
            $maps = [];
            foreach ($view['maps'] as $map) {
                $bounds = $map['bounds'];
                $name = trim(mb_strcut($map['name'], 0, 128, 'UTF-8'));
                $grid = is_array($map['grid'] ?? null) ? $map['grid'] : ['x0' => 0, 'y0' => 0];
                $maps[] = ['id' => $map['id'], 'name' => $name === '' ? $map['id'] : $name, 'x0' => $clamp(floor($bounds['x0'])),
                    'y0' => $clamp(floor($bounds['y0'])), 'x1' => $clamp(ceil($bounds['x1'])), 'y1' => $clamp(ceil($bounds['y1'])),
                    'gridX' => (int) ($grid['x0'] ?? 0), 'gridY' => (int) ($grid['y0'] ?? 0)];
            }
            $npcs = [];
            foreach ($view['markers'] as $marker) {
                $point = $marker['position'];
                if ($point === null || !$inside((float) $point['x']) || !$inside((float) $point['y'])) {
                    continue;
                }
                $place = is_string($point['place'] ?? null) ? trim($point['place']) : '';
                $entry = ['form' => $marker['form_id'], 'map' => $point['map'], 'x' => (int) round($point['x']), 'y' => (int) round($point['y']),
                    'exact' => $point['precision'] === 'exact', 'place' => $place === '' ? null : mb_strcut($place, 0, 128, 'UTF-8'),
                    'placeId' => $marker['place_id'], 'dead' => $marker['dead'] === true];
                if (is_array($marker['route'] ?? null) && count($marker['route']) >= 2) {
                    $route = [];
                    foreach (array_slice($marker['route'], 0, 64) as $routePoint) {
                        if (is_array($routePoint) && count($routePoint) === 2 && $inside((float) $routePoint[0]) && $inside((float) $routePoint[1])) {
                            $route[] = [(int) round((float) $routePoint[0]), (int) round((float) $routePoint[1])];
                        }
                    }
                    if (count($route) >= 2) {
                        $entry['route'] = $route;
                    }
                }
                $npcs[] = $entry;
            }
            $playerInfo = BglMap::player($pt);
            $playerPos = is_array($playerInfo['position'] ?? null) ? $playerInfo['position'] : null;
            if ($playerPos !== null && $inside((float) $playerPos['x']) && $inside((float) $playerPos['y'])) {
                foreach ($maps as &$m) {
                    if ($m['id'] === $playerPos['map']) {
                        $m['playerX'] = (int) round((float) $playerPos['x']);
                        $m['playerY'] = (int) round((float) $playerPos['y']);
                        break;
                    }
                }
                unset($m);
            }
            $places = [];
            foreach ($view['places'] as $place) {
                $name = trim(mb_strcut($place['name'], 0, 128, 'UTF-8'));
                if ($name === '' || !$inside((float) $place['x']) || !$inside((float) $place['y'])) {
                    continue;
                }
                $kind = 'place';
                foreach (self::KINDS as $candidate) {
                    if (in_array($candidate, $place['tags'], true)) {
                        $kind = $candidate;
                        break;
                    }
                }
                $places[] = ['id' => $place['id'], 'map' => $place['map'], 'name' => $name,
                    'x' => (int) round($place['x']), 'y' => (int) round($place['y']), 'kind' => $kind, 'found' => $place['discovered'],
                    'parent' => $place['parent'], 'own' => $place['own']];
            }
            $reply = ['ok' => true, 'type' => 'bgl.map.v1.result', 'request' => $input, 'maps' => $maps, 'places' => $places,
                'npcs' => $npcs];
            // Match synthApiSend including its trailing newline. Inherited points come last (LocationDao::mapPlaces), so a
            // catalog too large for one answer loses them first.
            $size = strlen(json_encode($reply, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) + 1;
            while ($size >= self::MAX_BYTES && $reply['places'] !== []) {
                $last = array_pop($reply['places']);
                $size -= strlen(json_encode($last, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) + 1;
            }
            if ($size >= self::MAX_BYTES) {
                throw new \DomainException();
            }

            return $reply;
        });
    }
}

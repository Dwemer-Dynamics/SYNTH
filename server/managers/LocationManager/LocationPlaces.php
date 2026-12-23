<?php
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\Location;
use Synth\Core\Entities\System\LocationPlace;
use Synth\Managers\BglManager\BglTracker;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;

// LocationPlaces: places the player named (CHIM 4 parity: chevo's player-kind custom locations, LocationPlaceInput's checks).
//
// The Locations page names the spot the player stands on: the server asks the running flat game where the player is (one
// actors.positions call, BglTracker::player, never stored) and keeps the outdoor point with its map worldspace, a name and a
// radius (core_location_place). A place belongs to the playthrough, not to a save, or is shared by every playthrough
// (core_location_place_shared); sharing is one-way. Names and descriptions are the player's own text: checked here, and in a prompt only as bounded JSON values (LocationVicinity). Nothing calls a model.

final class LocationPlaces
{
    public const MAX_NAME_LENGTH = 80;
    public const MAX_DESCRIPTION_LENGTH = 1000;
    public const MIN_RADIUS = 256.0;
    public const MAX_RADIUS = 20000.0;
    public const DEFAULT_RADIUS = 2048.0;
    // A short wait: the page waits for the answer.
    public const POSITION_TIMEOUT_MS = 2000;
    // The types a player may give a place (CHIM 4's Custom Location types, in Fallout words), stored lowercase in this order.
    public const CUSTOM_TAGS = ['home', 'camp', 'settlement', 'city', 'bar', 'shop', 'farm', 'landmark'];
    // The game reports positions far below this; a larger value is a broken reading.
    private const MAX_COORDINATE = 1000000.0;
    private const STAMP = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/';

    /** The playthrough's own places and the shared ones, or only the shared ones for null. @return list<array<string, mixed>> */
    public static function all(?string $playthroughId): array
    {
        return LocationPlace::all(null, $playthroughId);
    }

    /**
     * Names the spot the player stands on. Returns the stored place, or an error code: bad_body, no_game (no running game is
     * bound to this playthrough), no_position (the game did not answer for the player, or its worldspace is not in the
     * catalog), interior, name_taken, limit or shared_limit. tags are optional place types (tags()); shared gives the
     * place to every playthrough. $client replaces the bound game (for probes).
     *
     * @return array<string, mixed>|string
     */
    public static function here(string $playthroughId, array $body, ?GameRpcClient $client = null): array|string
    {
        if (array_diff(array_keys($body), ['name', 'radius', 'description', 'tags', 'shared']) !== [] || !array_key_exists('name', $body)
            || !is_bool($body['shared'] ?? false)) {
            return 'bad_body';
        }
        $name = self::name($body['name']);
        $radius = array_key_exists('radius', $body) ? self::radius($body['radius']) : self::DEFAULT_RADIUS;
        $description = array_key_exists('description', $body) ? self::description($body['description']) : null;
        $tags = array_key_exists('tags', $body) ? self::tags($body['tags']) : [];
        if ($name === null || $radius === null || $description === false || $tags === null) {
            return 'bad_body';
        }
        $spot = self::position($playthroughId, $client);
        if (is_string($spot)) {
            return $spot;
        }

        return LocationPlace::create(null, $playthroughId, $name, $description, $radius, $spot['map'], $spot['x'], $spot['y'], $tags, $body['shared'] ?? false);
    }

    /**
     * The playthrough's own place whose radius holds the player's spot (the nearest centre when several do), null when none
     * does, or the error code of position(). $client replaces the bound game (for probes).
     *
     * @return array<string, mixed>|string|null
     */
    public static function at(string $playthroughId, ?GameRpcClient $client = null): array|string|null
    {
        $spot = self::position($playthroughId, $client);
        if (is_string($spot)) {
            return $spot;
        }
        $near = LocationPlace::near(null, $playthroughId, $spot['map'], $spot['x'], $spot['y'], self::MAX_RADIUS);
        foreach ($near as $candidate) {
            if ($candidate['shared'] || $candidate['distance'] > $candidate['radius']) continue;
            foreach (self::all($playthroughId) as $place) {
                if ($place['place_id'] === $candidate['place_id']) return $place;
            }
        }

        return null;
    }

    /**
     * Changes a place's name, radius, description or types, or shares it (shared: true). Returns the changed place, or
     * bad_body, one_way (shared: false), not_found, stale, name_taken or shared_limit. The Locations page
     * names the revision it read; the game ($fromGame) names none and changes only the playthrough's own places.
     *
     * @return array<string, mixed>|string
     */
    public static function update(string $playthroughId, int $placeId, array $body, bool $fromGame = false): array|string
    {
        $expected = $body['expected_updated_at'] ?? null;
        unset($body['expected_updated_at']);
        // The game's Custom Location card holds no revision: its change applies to the place as it is now.
        $revisionOk = $fromGame ? $expected === null : is_string($expected) && preg_match(self::STAMP, $expected) === 1;
        if (!$revisionOk || $body === [] || !is_bool($body['shared'] ?? false)
            || array_diff(array_keys($body), ['name', 'radius', 'description', 'tags', ...($fromGame ? [] : ['shared'])]) !== []) {
            return 'bad_body';
        }
        if (($body['shared'] ?? null) === false) {
            return 'one_way';
        }
        $changes = [];
        if (array_key_exists('name', $body)) {
            $changes['name'] = self::name($body['name']) ?? 'bad_body';
        }
        if (array_key_exists('radius', $body)) {
            $changes['radius'] = self::radius($body['radius']) ?? 'bad_body';
        }
        if (array_key_exists('description', $body)) {
            $description = self::description($body['description']);
            $changes['description'] = $description === false ? 'bad_body' : $description;
        }
        if (array_key_exists('tags', $body)) {
            $changes['tags'] = self::tags($body['tags']) ?? 'bad_body';
        }
        if (in_array('bad_body', $changes, true)) {
            return 'bad_body';
        }

        return LocationPlace::update(null, $playthroughId, $placeId, $changes, $expected, $body['shared'] ?? false);
    }

    public static function delete(string $playthroughId, int $placeId, bool $fromGame = false): bool
    {
        return LocationPlace::delete(null, $playthroughId, $placeId, $fromGame);
    }

    /** A place name with runs of spaces made one, 1 to 80 characters, no control characters; null when unusable. */
    public static function name(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name) === 1) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $clean === '' || mb_strlen($clean, 'UTF-8') > self::MAX_NAME_LENGTH ? null : $clean;
    }

    /**
     * Place types: a list of CUSTOM_TAGS (any case, as the Locations page may send them), returned lowercase in CUSTOM_TAGS
     * order without repeats; null when unusable or longer than the list of types.
     *
     * @return list<string>|null
     */
    public static function tags(mixed $tags): ?array
    {
        if (!is_array($tags) || !array_is_list($tags) || count($tags) > count(self::CUSTOM_TAGS)) {
            return null;
        }
        $chosen = [];
        foreach ($tags as $tag) {
            $key = is_string($tag) ? strtolower($tag) : null;
            if (!in_array($key, self::CUSTOM_TAGS, true)) return null;
            $chosen[$key] = true;
        }

        return array_values(array_filter(self::CUSTOM_TAGS, static fn (string $tag): bool => isset($chosen[$tag])));
    }

    /** A finite radius in game units within range; null otherwise. */
    public static function radius(mixed $radius): ?float
    {
        if ((!is_int($radius) && !is_float($radius)) || !is_finite((float) $radius)) {
            return null;
        }
        $value = (float) $radius;

        return $value < self::MIN_RADIUS || $value > self::MAX_RADIUS ? null : $value;
    }

    /** A description of at most 1000 characters (line breaks allowed), null for none or empty; false when unusable. */
    public static function description(mixed $description): string|false|null
    {
        if ($description === null) {
            return null;
        }
        if (!is_string($description) || !mb_check_encoding($description, 'UTF-8')
            || preg_match('/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}\p{Cf}]/u', $description) === 1) {
            return false;
        }
        $clean = trim(str_replace("\r\n", "\n", $description));
        if (mb_strlen($clean, 'UTF-8') > self::MAX_DESCRIPTION_LENGTH) {
            return false;
        }

        return $clean === '' ? null : $clean;
    }

    /**
     * Where the player stands, asked of the running game (never stored): the map worldspace and the outdoor point, or
     * no_game, no_position or interior.
     *
     * @return array{map: int, x: float, y: float}|string
     */
    private static function position(string $playthroughId, ?GameRpcClient $client): array|string
    {
        $client ??= self::boundClient($playthroughId);
        if ($client === null) {
            return 'no_game';
        }
        try {
            $sample = BglTracker::supported($client) ? BglTracker::player($client, $playthroughId, self::POSITION_TIMEOUT_MS) : null;
        } catch (\Throwable) {
            $sample = null;
        }
        if ($sample === null) {
            return 'no_position';
        }
        if ($sample['interior'] === true) {
            return 'interior';
        }
        $worldspace = $sample['worldspace'] ?? null;
        $ref = is_array($worldspace) ? LocationVicinity::localRef(['form_id' => $worldspace['form_id'], 'origin_plugin' => $worldspace['plugin']]) : null;
        $map = $ref === null ? null : Location::mapOfWorldspace(null, $ref[0], $ref[1]);
        $x = (float) $sample['x'];
        $y = (float) $sample['y'];
        if ($map === null || ($x === 0.0 && $y === 0.0) || abs($x) > self::MAX_COORDINATE || abs($y) > self::MAX_COORDINATE) {
            return 'no_position';
        }

        return ['map' => $map, 'x' => $x, 'y' => $y];
    }

    // The running flat game bound to the channel for this playthrough, or null when none is.
    private static function boundClient(string $playthroughId): ?GameRpcClient
    {
        foreach (array_slice(RpcLoopback::boundSessions(), 0, RpcBridge::MAX_SESSIONS) as $sessionId) {
            if (BglEnrollment::playthroughOfSession(null, $sessionId) === $playthroughId) {
                return new NotifyGameRpcClient($sessionId);
            }
        }

        return null;
    }
}

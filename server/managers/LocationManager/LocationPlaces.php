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
// radius (core_location_place). A place belongs to the playthrough, not to a save. Names and descriptions are the player's own
// text: checked here, and in a prompt only as bounded JSON values (LocationVicinity). Nothing calls a model.

final class LocationPlaces
{
    public const MAX_NAME_LENGTH = 80;
    public const MAX_DESCRIPTION_LENGTH = 1000;
    public const MIN_RADIUS = 256.0;
    public const MAX_RADIUS = 20000.0;
    public const DEFAULT_RADIUS = 2048.0;
    // A short wait: the page waits for the answer.
    public const POSITION_TIMEOUT_MS = 2000;
    // The game reports positions far below this; a larger value is a broken reading.
    private const MAX_COORDINATE = 1000000.0;
    private const STAMP = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/';

    /** @return list<array<string, mixed>> */
    public static function all(string $playthroughId): array
    {
        return LocationPlace::all(null, $playthroughId);
    }

    /**
     * Names the spot the player stands on. Returns the stored place, or an error code: bad_body, no_game (no running game is
     * bound to this playthrough), no_position (the game did not answer for the player, or its worldspace is not in the
     * catalog), interior, name_taken or limit. $client replaces the bound game (for probes).
     *
     * @return array<string, mixed>|string
     */
    public static function here(string $playthroughId, array $body, ?GameRpcClient $client = null): array|string
    {
        if (array_diff(array_keys($body), ['name', 'radius', 'description']) !== [] || !array_key_exists('name', $body)) {
            return 'bad_body';
        }
        $name = self::name($body['name']);
        $radius = array_key_exists('radius', $body) ? self::radius($body['radius']) : self::DEFAULT_RADIUS;
        $description = array_key_exists('description', $body) ? self::description($body['description']) : null;
        if ($name === null || $radius === null || $description === false) {
            return 'bad_body';
        }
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

        return LocationPlace::create(null, $playthroughId, $name, $description, $radius, $map, $x, $y);
    }

    /**
     * Changes a place's name, radius or description. Returns the changed place, or bad_body, not_found, stale or name_taken.
     *
     * @return array<string, mixed>|string
     */
    public static function update(string $playthroughId, int $placeId, array $body): array|string
    {
        $expected = $body['expected_updated_at'] ?? null;
        unset($body['expected_updated_at']);
        if (!is_string($expected) || preg_match(self::STAMP, $expected) !== 1 || $body === []
            || array_diff(array_keys($body), ['name', 'radius', 'description']) !== []) {
            return 'bad_body';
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
        if (in_array('bad_body', $changes, true)) {
            return 'bad_body';
        }

        return LocationPlace::update(null, $playthroughId, $placeId, $changes, $expected);
    }

    public static function delete(string $playthroughId, int $placeId): bool
    {
        return LocationPlace::delete(null, $playthroughId, $placeId);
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

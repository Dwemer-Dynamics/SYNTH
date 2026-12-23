<?php

/**
 * `/place <name> | <description>` from the in-game SYNTH chat and the Utilities Custom Location card
 * (protocol/v2/schemas/place-name.schema.json): names the spot the player stands on exactly as the Locations page's "Name this
 * spot" does (LocationPlaces::here), and for the card also says which place holds the spot, changes it or removes it.
 *
 * The command needs game RPC to read the player's position, so it rides the rpc.game capability (the v2 capability list is
 * full) and the init status grants it as place_names together with the RPC token; place_editor grants the card's actions. It
 * is not bound to a turn: the session must be active at the event's generation, and its playthrough owns the place.
 * - No action (`/place`): one status line, place_named with the stored name, or place_refused with the reason. A repeated
 *   request is refused as name_taken.
 * - action look, create, update or remove (the card): place_result with the outcome as its detail and place_state (the place
 *   at the spot afterwards, and how many places the playthrough holds of how many), or place_refused with the reason.
 * The game names, shows and changes the playthrough's own places only; shared ones are managed on the Locations page.
 * Nothing calls a model.
 */
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use DomainException;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Core\Entities\System\LocationPlace;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcLoopback;

final class LocationPlaceWire
{
    public const CAPABILITY = 'rpc.game';
    public const NAMED = 'place_named';
    public const REFUSED = 'place_refused';
    public const RESULT = 'place_result';
    public const ACTIONS = ['look', 'create', 'update', 'remove'];

    /** The v2 lane that listed game RPC; the place command reads the position over it. */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Trust-boundary shape of a place_name payload, checked as the page checks it: `/place` sends a name and an optional
     * description; the card sends an action with the fields that action takes (place-name.schema.json).
     *
     * @throws DomainException With the issue code.
     */
    public static function validatePayload(array $payload): array
    {
        $action = $payload['action'] ?? null;
        $allowed = match ($action) {
            null => ['name', 'description'],
            'look' => ['action'],
            'create' => ['action', 'name', 'description', 'radius', 'tags'],
            'update' => ['action', 'place_id', 'name', 'description', 'radius', 'tags'],
            'remove' => ['action', 'place_id'],
            default => throw new DomainException('invalid_action'),
        };
        if (array_diff(array_keys($payload), $allowed) !== []
            || (($action === null || $action === 'create') && !array_key_exists('name', $payload))
            || ($action === 'update' && count($payload) < 3)) {
            throw new DomainException('unknown_or_missing_field');
        }
        if (in_array($action, ['update', 'remove'], true)
            && (!is_int($payload['place_id'] ?? null) || $payload['place_id'] < 1)) throw new DomainException('invalid_place_id');
        if (array_key_exists('name', $payload) && LocationPlaces::name($payload['name']) === null) throw new DomainException('invalid_name');
        if (array_key_exists('description', $payload) && LocationPlaces::description($payload['description']) === false) {
            throw new DomainException('invalid_description');
        }
        if (array_key_exists('radius', $payload) && LocationPlaces::radius($payload['radius']) === null) throw new DomainException('invalid_radius');
        if (array_key_exists('tags', $payload) && LocationPlaces::tags($payload['tags']) === null) throw new DomainException('invalid_tags');

        return $payload;
    }

    /**
     * Runs one validated event. $client replaces the session's bound game (for probes).
     *
     * @return array{0: string, 1: string, 2?: array<string, mixed>} the status code, its detail (the stored name, the
     *         outcome or the refusal reason) and, for place_result, the place_state
     */
    public static function handle(object $db, array $event, ?GameRpcClient $client = null): array
    {
        $sessionId = (string) $event['session_id'];
        $sessions = RuntimeSessionDao::current($db);
        $playthrough = $sessions->playthroughOf($sessionId);
        $row = $playthrough === null ? null : $sessions->activeInPlaythrough($sessionId, $playthrough);
        if ($row === null || (int) ($row['active_generation'] ?? 0) !== (int) $event['generation']) {
            return [self::REFUSED, 'unavailable'];
        }
        $client ??= in_array($sessionId, RpcLoopback::boundSessions(), true) ? new NotifyGameRpcClient($sessionId) : null;
        if ($client === null) return [self::REFUSED, 'no_game'];
        $payload = $event['payload'];
        $action = $payload['action'] ?? null;
        unset($payload['action'], $payload['place_id']);
        if ($action === null) {
            $result = LocationPlaces::here($playthrough, $payload, $client);
            if (is_string($result)) return [self::REFUSED, $result];
            \Logger::info('[location_place] named place_id=' . (int) $result['place_id']);

            return [self::NAMED, (string) $result['name']];
        }

        $placeId = (int) ($event['payload']['place_id'] ?? 0);
        if ($action === 'look') {
            $here = LocationPlaces::at($playthrough, $client);
            $outcome = $here === null ? 'none' : 'found';
        } elseif ($action === 'create') {
            $here = LocationPlaces::here($playthrough, $payload, $client);
            $outcome = 'created';
        } elseif ($action === 'update') {
            $here = LocationPlaces::update($playthrough, $placeId, $payload, true);
            $outcome = 'updated';
        } else {
            if (!LocationPlaces::delete($playthrough, $placeId, true)) return [self::REFUSED, 'not_found'];
            // The answer names the place at the spot now, if another one holds it; a failed reading names none.
            $here = LocationPlaces::at($playthrough, $client);
            $here = is_string($here) ? null : $here;
            $outcome = 'removed';
        }
        if (is_string($here)) return [self::REFUSED, $here];
        if ($action !== 'look') \Logger::info('[location_place] ' . $outcome . ' place_id=' . (int) ($here['place_id'] ?? $placeId));

        return [self::RESULT, $outcome, [
            'outcome' => $outcome,
            'here' => $here === null ? null : ['place_id' => (int) $here['place_id'], 'name' => (string) $here['name'],
                'tags' => array_values(array_intersect(LocationPlaces::CUSTOM_TAGS, $here['tags'])),
                'description' => $here['description'], 'radius' => (float) $here['radius']],
            'count' => count(array_filter(LocationPlaces::all($playthrough), static fn (array $place): bool => !$place['shared'])),
            'limit' => LocationPlace::MAX_PER_PLAYTHROUGH,
        ]];
    }
}

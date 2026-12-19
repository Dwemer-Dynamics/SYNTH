<?php

/**
 * `/place <name> | <description>` from the in-game SYNTH chat (protocol/v2/schemas/place-name.schema.json): names the spot the
 * player stands on exactly as the Locations page's "Name this spot" does (LocationPlaces::here).
 *
 * The command needs game RPC to read the player's position, so it rides the rpc.game capability (the v2 capability list is
 * full) and the init status grants it as place_names together with the RPC token. It is not bound to a turn: the session must
 * be active at the event's generation, and its playthrough owns the place. The answer is one status line, place_named with the
 * stored name, or place_refused with the reason. A repeated request is refused as name_taken. Nothing calls a model.
 */
declare(strict_types=1);

namespace Synth\Managers\LocationManager;

use DomainException;
use Synth\Core\DbManager\Dao\RuntimeSessionDao;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcLoopback;

final class LocationPlaceWire
{
    public const CAPABILITY = 'rpc.game';
    public const NAMED = 'place_named';
    public const REFUSED = 'place_refused';

    /** The v2 lane that listed game RPC; the place command reads the position over it. */
    public static function supported(array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2 && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    /**
     * Trust-boundary shape of a place_name payload: a name and an optional description, checked as the page checks them.
     *
     * @throws DomainException With the issue code.
     */
    public static function validatePayload(array $payload): array
    {
        if (array_diff(array_keys($payload), ['name', 'description']) !== [] || !array_key_exists('name', $payload)) {
            throw new DomainException('unknown_or_missing_field');
        }
        if (LocationPlaces::name($payload['name']) === null) throw new DomainException('invalid_name');
        if (array_key_exists('description', $payload) && LocationPlaces::description($payload['description']) === false) {
            throw new DomainException('invalid_description');
        }

        return $payload;
    }

    /**
     * Names the spot for one validated event. $client replaces the session's bound game (for probes).
     *
     * @return array{0: string, 1: string} the status code and its detail: the stored name, or the refusal reason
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
        $result = LocationPlaces::here($playthrough, $event['payload'], $client);
        if (is_string($result)) return [self::REFUSED, $result];
        \Logger::info('[location_place] named place_id=' . (int) $result['place_id']);

        return [self::NAMED, (string) $result['name']];
    }
}

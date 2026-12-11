<?php

// ActiveQuests: the live `quests.active` read behind the local Active Quests view and narrator quest comments. The client echoes
// the session, playthrough and request ids; an answer whose echo does not match what was asked is discarded, so a reply from
// another session or an older playthrough can never be shown as this one's quests.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;

/** One active-quests read for one session. */
final class ActiveQuests
{
    public const TIMEOUT_MS = 2000;

    /** @param Closure(string): GameRpcClient $clientFor */
    public function __construct(private readonly Closure $clientFor)
    {
    }

    public static function live(): self
    {
        return new self(GameRpc::forSession(...));
    }

    /**
     * The game's active quests, checked against the echoed ids.
     *
     * @return array{session_id: string, playthrough_id: string, request_id: string, quests: list<array<string, mixed>>,
     *     active_quests_observation: string, truncated: bool}
     * @throws GameNotConnectedException when no game of this session is connected, or it does not advertise quests.active
     * @throws GameTimeoutException when the game does not answer in time
     * @throws GameRpcException for any other failure, including a mismatched echo
     */
    public function read(string $sessionId, ?string $playthroughId = null, ?string $requestId = null, int $timeoutMs = self::TIMEOUT_MS): array
    {
        $client = ($this->clientFor)($sessionId);
        if (!(new AdvertisedMethods($client))->supports(GameRpcMethods::QUESTS_ACTIVE)) {
            throw new GameNotConnectedException('The connected game does not offer its active quests.');
        }
        $requestId ??= bin2hex(random_bytes(8));
        $params = ['request_id' => $requestId];
        if ($playthroughId !== null) {
            $params['playthrough_id'] = $playthroughId;
        }
        $result = $client->call(GameRpcMethods::QUESTS_ACTIVE, $params, $timeoutMs);
        $echoedPlaythrough = $result['playthrough_id'] ?? null;
        if (($result['session_id'] ?? null) !== $sessionId || ($result['request_id'] ?? null) !== $requestId
            || !is_string($echoedPlaythrough) || ($playthroughId !== null && $echoedPlaythrough !== $playthroughId)
            || !is_array($result['quests'] ?? null) || !array_is_list($result['quests'])) {
            throw new GameRpcException('The game answered for another session, playthrough or request.');
        }

        return [
            'session_id' => $sessionId,
            'playthrough_id' => $echoedPlaythrough,
            'request_id' => $requestId,
            'quests' => array_values(array_filter($result['quests'], 'is_array')),
            'active_quests_observation' => is_string($result['active_quests_observation'] ?? null) ? $result['active_quests_observation'] : 'partial',
            'truncated' => ($result['truncated'] ?? false) === true,
        ];
    }
}

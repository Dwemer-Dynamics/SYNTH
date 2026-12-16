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

    /** Verify one unambiguous live load within a single deadline, including discovery and the game-thread capture. */
    public static function verifiesLoad(string $sessionId, string $playthroughId, int $generation): bool
    {
        $deadline = microtime(true) + self::TIMEOUT_MS / 1000;
        if ($generation < 1 || $generation > 9007199254740991 || !RpcLoopback::isOnlyBoundSession($sessionId, $deadline)) {
            return false;
        }
        $reader = new self(static fn (string $id): GameRpcClient => new NotifyGameRpcClient($id, $deadline));
        try {
            $reader->read($sessionId, $playthroughId, expectedGeneration: $generation);
        } catch (GameRpcException) {
            return false;
        }

        return RpcLoopback::isOnlyBoundSession($sessionId, $deadline);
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
    public function read(
        string $sessionId,
        ?string $playthroughId = null,
        ?string $requestId = null,
        int $timeoutMs = self::TIMEOUT_MS,
        ?int $expectedGeneration = null
    ): array {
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
            || ($expectedGeneration !== null && ($result['generation'] ?? null) !== $expectedGeneration)
            || !is_string($echoedPlaythrough) || ($playthroughId !== null && $echoedPlaythrough !== $playthroughId)
            || !is_array($result['quests'] ?? null) || !array_is_list($result['quests'])) {
            throw new GameRpcException('The game answered for another session, generation, playthrough or request.');
        }

        // Destructive confirmation requires the full reply envelope. Ordinary journal reads retain legacy defaults.
        if ($expectedGeneration !== null && (!is_bool($result['truncated'] ?? null)
            || !in_array($result['active_quests_observation'] ?? null, ['complete', 'partial', 'cached', 'unavailable'], true)
            || array_diff(array_keys($result), ['session_id', 'playthrough_id', 'request_id', 'generation',
                'quests', 'active_quests_observation', 'truncated']) !== []
            || count($result['quests']) > 64)) {
            throw new GameRpcException('The game returned an invalid active quest snapshot.');
        }

        if ($expectedGeneration !== null) {
            foreach ($result['quests'] as $quest) {
                if (!is_array($quest) || !self::validQuest($quest)) {
                    throw new GameRpcException('The game returned an invalid active quest entry.');
                }
            }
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

    /** Check quest-state.schema.json without invoking the HTTP ingress error handler. */
    private static function validQuest(array $quest): bool
    {
        $fields = ['form_id', 'origin_plugin', 'display_name', 'editor_id', 'current_stage', 'active_objectives',
            'objectives', 'tracked', 'objectives_observation'];
        if (array_diff(array_keys($quest), $fields) !== []
            || !is_string($quest['form_id'] ?? null) || preg_match('/^0x[0-9a-fA-F]{8}$/D', $quest['form_id']) !== 1
            || !is_string($quest['origin_plugin'] ?? null) || mb_strlen($quest['origin_plugin'], 'UTF-8') > 255
            || preg_match('~^[^/\\\\]+\.(esm|esp|esl)$~D', $quest['origin_plugin']) !== 1
            || !is_string($quest['display_name'] ?? null) || trim($quest['display_name']) === ''
            || mb_strlen($quest['display_name'], 'UTF-8') > 255
            || !is_string($quest['editor_id'] ?? null) || mb_strlen($quest['editor_id'], 'UTF-8') > 255
            || (array_key_exists('tracked', $quest) && !is_bool($quest['tracked']))
            || (array_key_exists('objectives_observation', $quest)
                && !in_array($quest['objectives_observation'], ['complete', 'partial', 'unavailable'], true))) {
            return false;
        }
        foreach (['current_stage', 'active_objectives'] as $field) {
            if (!is_int($quest[$field] ?? null) || $quest[$field] < 0 || $quest[$field] > 65535) {
                return false;
            }
        }
        $objectives = $quest['objectives'] ?? null;
        if (!is_array($objectives) || !array_is_list($objectives) || count($objectives) > 8
            || (($quest['objectives_observation'] ?? null) === 'unavailable'
                && ($objectives !== [] || $quest['active_objectives'] !== 0))) {
            return false;
        }
        foreach ($objectives as $objective) {
            if (!is_string($objective) || $objective === '' || mb_strlen($objective, 'UTF-8') > 255) {
                return false;
            }
        }

        return count(array_unique($objectives)) === count($objectives);
    }
}

<?php

// NotifyGameRpcClient: GameRpcClient over the notify-server's game RPC bridge. It calls the running game of one session through
// the loopback listener; the bridge forwards the call on the session's bound plugin connection and waits for the answer.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;

/** Calls to the game of one session, optionally sharing a dialogue deadline. */
final class NotifyGameRpcClient implements GameRpcClient
{
    public function __construct(private readonly string $sessionId, private readonly ?float $deadline = null)
    {
    }

    public function call(string $method, array $params = [], int $timeoutMs = 3000): array
    {
        return $this->start($method, $params, $timeoutMs)();
    }

    /**
     * Send one validated call. The bridge timeout starts now, even if the reply is collected later.
     * @return Closure(): array
     */
    public function start(string $method, array $params, int $timeoutMs): Closure
    {
        $clean = GameRpcMethods::cleanParams($method, $params);
        if ($clean === null) {
            throw new GameRpcException('The method or its parameters are not allowed.');
        }
        $timeout = GameRpcMethods::clampTimeout($timeoutMs);
        if ($this->deadline !== null) {
            $timeout = min($timeout, (int) floor(($this->deadline - microtime(true)) * 1000));
            if ($timeout < GameRpcMethods::MIN_TIMEOUT_MS) {
                throw new GameTimeoutException('The dialogue game-read budget is exhausted.');
            }
        }
        if ($method === GameRpcMethods::ACTORS_POSITIONS_SNAPSHOT && ($clean['session_id'] !== $this->sessionId
            || !RpcBridge::snapshotFits($clean, $timeout))) {
            throw new GameRpcException('Snapshot does not fit the bound transport.');
        }
        $collect = RpcLoopback::startPost('/rpc/call', ['session_id' => $this->sessionId, 'method' => $method, 'params' => (object) $clean,
            'timeout_ms' => $timeout], $timeout / 1000 + 0.75, $this->deadline);

        return static fn (): array => self::result($collect(), $method);
    }

    /** Keep the same exception mapping for immediate and deferred calls. */
    private static function result(?array $reply, string $method): array
    {
        // Lost loopback replies, a failed write and a disconnect after forwarding are all ambiguous.
        if ($method === GameRpcMethods::CHARACTER_SPAWN && ($reply === null ||
            (($reply['body']['error'] ?? null) === 'not_connected' && ($reply['body']['not_forwarded'] ?? null) !== true))) {
            throw new GameRpcException('Placement delivery is unknown.');
        }
        if ($reply === null) {
            throw new GameNotConnectedException('The game RPC channel is not reachable.');
        }
        if ($reply['status'] !== 200) {
            throw new GameRpcException('The game RPC channel refused the call.');
        }
        $body = $reply['body'];
        if (($body['ok'] ?? false) === true && is_array($body['result'] ?? null)) {
            return $body['result'];
        }
        $error = is_string($body['error'] ?? null) ? $body['error'] : 'failed';
        if ($error === 'not_connected') {
            throw new GameNotConnectedException('No game is connected for this session.');
        }
        if ($error === 'timeout') {
            throw new GameTimeoutException('The game did not answer in time.');
        }
        if ($error === 'busy' || $error === 'invalid') {
            throw new GameRpcException('The game RPC channel could not take the call ('.$error.').');
        }

        throw new GameCallFailedException(in_array($error, GameRpcMethods::ERRORS, true) ? $error : 'failed');
    }
}

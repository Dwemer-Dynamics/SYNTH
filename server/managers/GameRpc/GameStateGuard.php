<?php

// GameStateGuard: lets a long-running worker wait while the player's game is paused (`game.state`). It asks every game bound to
// the channel; one running game is enough to run. A game that is paused, or that does not answer within the timeout, counts as
// paused. A game whose client does not advertise game.state, a failed call, a channel that is not running and no bound game are
// all `unknown`, and an unknown state never holds work back: without the channel the server behaves exactly as before.

declare(strict_types=1);

namespace Synth\Managers\GameRpc;

use Closure;

/** Running, paused or unknown, from the games bound to the channel. */
final class GameStateGuard
{
    public const RUNNING = 'running';
    public const PAUSED = 'paused';
    public const UNKNOWN = 'unknown';
    public const TIMEOUT_MS = 500;

    /**
     * @param Closure(): list<string> $sessions the bound session ids
     * @param Closure(string): GameRpcClient $clientFor the client of one bound session
     */
    public function __construct(private readonly Closure $sessions, private readonly Closure $clientFor)
    {
    }

    /** The guard over the real channel. */
    public static function live(): self
    {
        return new self(RpcLoopback::boundSessions(...), static fn (string $session): GameRpcClient => new NotifyGameRpcClient($session));
    }

    /** Whether a worker should leave its work for the next run: true only when every game that answered is paused. */
    public function shouldWait(): bool
    {
        try {
            return $this->state() === self::PAUSED;
        } catch (\Throwable) {
            return false; // The guard only ever holds work back on a clear answer.
        }
    }

    public function state(): string
    {
        $state = self::UNKNOWN;
        foreach (array_slice(($this->sessions)(), 0, RpcBridge::MAX_SESSIONS) as $session) {
            $one = $this->sessionState(($this->clientFor)($session));
            if ($one === self::RUNNING) {
                return self::RUNNING;
            }
            if ($one === self::PAUSED) {
                $state = self::PAUSED;
            }
        }

        return $state;
    }

    private function sessionState(GameRpcClient $client): string
    {
        if (!(new AdvertisedMethods($client, self::TIMEOUT_MS))->supports(GameRpcMethods::GAME_STATE)) {
            return self::UNKNOWN; // An unknown method counts as running: nothing is held back.
        }
        try {
            $result = $client->call(GameRpcMethods::GAME_STATE, [], self::TIMEOUT_MS);
        } catch (GameTimeoutException) {
            return self::PAUSED; // A game that cannot answer in time is not running frames.
        } catch (GameRpcException) {
            return self::UNKNOWN;
        }

        return match ($result['state'] ?? null) {
            'running' => self::RUNNING,
            'paused' => self::PAUSED,
            default => self::UNKNOWN,
        };
    }
}

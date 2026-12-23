<?php

/**
 * Keeps the Background Life roster and its positions current for every game connected on the channel (chevo's bgl-enroll
 * and bgl-track workers in one, managers/BglManager). It calls no LLM and runs only while BGL_ENABLED is on.
 *
 * Each run first lets automatic enrolment add companions and NPCs the player met (BGL_AUTO_ENROLL, once per connected
 * playthrough). A unit is then one actors.positions call to one connected game for at most 20 roster NPCs whose newest
 * position is older than BGL_TRACK_MINUTES. A game that is paused, does not list the method (VR, an older client) or is not
 * connected costs nothing. A failed call or a malformed answer stops the run, so the supervisor backs off. After a read that
 * stored samples, BGL_ENCOUNTERS records the meetings they show (BglEncounters, no LLM).
 */
declare(strict_types=1);

namespace Synth\Workers\BglTrack;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglPosition;
use Synth\Managers\BglManager\BglEncounters;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\BglManager\BglTracker;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;
use Synth\Workers\RuntimeWorker;

final class BglTrackWorker extends RuntimeWorker
{
    public const NAME = 'bgl-track';

    /** @var array<string, true> playthroughs automatic enrolment already ran for in this process */
    private array $enrolled = [];

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Background Life: adds companions and NPCs the player met to the roster and reads where roster NPCs are from the connected game (no LLM).';
    }

    protected function countPending(object $db): int
    {
        if (!BglRoster::enabled()) {
            return 0;
        }
        $due = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due += count(BglTracker::due($playthroughId));
        }

        return $due;
    }

    protected function runUnit(object $db): int
    {
        if (!BglRoster::enabled()) {
            return 0;
        }
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            if (!isset($this->enrolled[$playthroughId])) {
                $this->enrolled[$playthroughId] = true;
                BglRoster::autoEnroll($sessionId, $playthroughId);
            }
            $guard = BglPosition::trackGuard(null, $sessionId, $playthroughId);
            if ($guard === null) {
                continue;
            }
            $due = BglTracker::due($playthroughId);
            if ($due === []) {
                continue;
            }
            $client = new NotifyGameRpcClient($sessionId);
            if (!BglTracker::supported($client) || $this->paused($sessionId, $client)) {
                continue;
            }
            $stored = BglTracker::read($client, $sessionId, $playthroughId, $due, $guard);
            \Logger::info("[bgl-track] stored {$stored} of " . count($due) . " roster positions for playthrough {$playthroughId}.");
            if ($stored > 0 && BglEncounters::enabled()) {
                try {
                    $met = BglEncounters::detect($sessionId, $playthroughId);
                    if ($met > 0) {
                        \Logger::info("[bgl-track] stored {$met} encounters for playthrough {$playthroughId}.");
                    }
                } catch (\Throwable $error) {
                    // The positions are stored; a failed encounter pass waits for the next read and never holds tracking back.
                    \Logger::info('[bgl-track] encounters skipped (' . $error::class . ').');
                }
            }

            return 1;
        }

        return 0;
    }

    /**
     * The games bound to the channel now, with their playthroughs. @return list<array{0: string, 1: string}>
     */
    private function games(): array
    {
        $games = [];
        foreach (array_slice(RpcLoopback::boundSessions(), 0, RpcBridge::MAX_SESSIONS) as $sessionId) {
            $playthroughId = BglEnrollment::playthroughOfSession(null, $sessionId);
            if ($playthroughId !== null && $playthroughId !== '') {
                $games[] = [$sessionId, $playthroughId];
            }
        }

        return $games;
    }

    /** Whether that one game is paused (game.state); its reads would only wait. */
    private function paused(string $sessionId, GameRpcClient $client): bool
    {
        $guard = new GameStateGuard(static fn (): array => [$sessionId], static fn (string $session): GameRpcClient => $client);

        return $guard->shouldWait();
    }
}

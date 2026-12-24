<?php

/**
 * Gives Background Life roster NPCs an inner life while the player is elsewhere (chevo's bgl-life worker,
 * managers/BglManager/BglInnerLife): a thought each game-time slot, the day's diary entry, and a companion's letter to the
 * player; a driven NPC's run may also answer one action (BglDrive: work, trade, trip, visit), checked and stored with it, no
 * extra call. With BGL_CONVERSATIONS on, it also writes what two roster NPCs that met said (BglConversation), one model call each,
 * once no NPC's inner life is due. It runs only while BGL_ENABLED and BGL_LIFE_ENABLED are on and a connector is set.
 *
 * A unit is one NPC: one model call, with no transaction open while the model is asked, then one short transaction that
 * stores the run and what it wrote. Only games bound to the channel and not paused (game.state) are served, and only their
 * enrolled NPCs that are not near the player. A Run now request from the roster page (core_bgl_run_request) is served
 * first, whatever the slot and the player's presence, and its run or failure claims it. A run handles at most
 * BGL_LIFE_NPCS_PER_RUN NPCs, and no call is made once BGL_LIFE_CALLS_PER_HOUR runs were started in the last real hour. A
 * failed answer is recorded, holds that NPC back and stops the run, so the supervisor backs off.
 */
declare(strict_types=1);

namespace Synth\Workers\BglLife;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglConversation;
use Synth\Managers\BglManager\BglInnerLife;
use Synth\Managers\GameRpc\GameRpcClient;
use Synth\Managers\GameRpc\GameStateGuard;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;
use Synth\Workers\RuntimeWorker;

final class BglLifeWorker extends RuntimeWorker
{
    public const NAME = 'bgl-life';

    private int $runs = 0;

    /** @var array<string, bool> sessions found paused in this process */
    private array $paused = [];

    private ?BglInnerLife $life = null;

    private ?BglConversation $conversation = null;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Background Life: thoughts, diary entries, letters, drive-mode travel/rest/trade actions (including daily travel and exhausted-sleep fallback), private BGL history events, and conversations between NPCs that met (LLM, capped per run and per hour).';
    }

    protected function countPending(object $db): int
    {
        if (!$this->ready()) {
            return 0;
        }
        $due = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due += count(BglInnerLife::due($sessionId, $playthroughId, BglInnerLife::npcsPerRun())['npcs'] ?? []);
            $due += BglConversation::enabled() && BglConversation::due($sessionId, $playthroughId) !== null ? 1 : 0;
        }

        return min($due, BglInnerLife::budgetLeft());
    }

    protected function runUnit(object $db): int
    {
        if ($this->runs >= BglInnerLife::npcsPerRun() || !$this->ready()) {
            return 0;
        }
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due = BglInnerLife::due($sessionId, $playthroughId, 1);
            $npc = $due['npcs'][0] ?? null;
            $talk = $npc === null && BglConversation::enabled() ? BglConversation::due($sessionId, $playthroughId) : null;
            if (($npc === null && $talk === null) || $this->paused($sessionId)) {
                continue;
            }
            if ($talk !== null) {
                $this->runs++;
                $outcome = $this->conversation()->run($playthroughId, $talk['load'], $talk['encounter']);
                if ($outcome === 'no_connector') {
                    return 0;
                }
                \Logger::info("[bgl-life] {$talk['encounter']['npc_name']} and {$talk['encounter']['other_name']}: conversation {$outcome}.");

                return 1;
            }
            $this->runs++;
            $outcome = $this->life()->run($playthroughId, $due['load'], $due['slot'], $npc,
                static fn (\Closure $write): bool => (bool) $db->withManagementTransaction(static fn (): bool => $write()), $due['schedule']);
            if ($outcome === 'no_connector') {
                return 0;
            }
            $for = isset($npc['request_id']) ? "Run now request {$npc['request_id']}" : "slot {$due['slot']}";
            \Logger::info("[bgl-life] {$npc['npc_name']} ({$npc['npc_form_id']}): {$outcome} for {$for}.");

            return 1;
        }

        return 0;
    }

    /** Switched on, a connector set and calls left in this hour. */
    private function ready(): bool
    {
        return BglInnerLife::enabled() && BglInnerLife::connectorId() !== null && BglInnerLife::budgetLeft() > 0;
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

    /** Whether that game is paused (game.state), asked once per run; a paused game's NPCs wait. */
    private function paused(string $sessionId): bool
    {
        if (!isset($this->paused[$sessionId])) {
            $client = new NotifyGameRpcClient($sessionId);
            $guard = new GameStateGuard(static fn (): array => [$sessionId], static fn (string $session): GameRpcClient => $client);
            $this->paused[$sessionId] = $guard->shouldWait();
        }

        return $this->paused[$sessionId];
    }

    private function life(): BglInnerLife
    {
        return $this->life ??= new BglInnerLife();
    }

    private function conversation(): BglConversation
    {
        return $this->conversation ??= new BglConversation();
    }
}

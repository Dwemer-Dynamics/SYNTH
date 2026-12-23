<?php

/**
 * Checks the armed triggers and moves the running scripts of the loaded save, once a second, while a game that supports
 * automations is connected. With nothing armed or running it asks the game nothing and ends at once.
 */
declare(strict_types=1);

namespace Synth\Workers\Automations;

use Synth\Core\Entities\System\AutomationFeed;
use Synth\Core\Entities\System\AutomationLibrary;
use Synth\Core\Entities\System\AutomationRun;
use Synth\Managers\AutomationManager\AutomationGame;
use Synth\Managers\AutomationManager\PluginAutomations;
use Synth\Managers\AutomationManager\ScriptInterpreter;
use Synth\Managers\AutomationManager\Scripts;
use Synth\Managers\AutomationManager\ScriptTriggers;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Workers\RuntimeWorker;

final class AutomationsWorker extends RuntimeWorker
{
    public const NAME = Scripts::WORKER;
    private const PASS_SECONDS = 1.0;
    // One pass over every script; the triggers may take half of it.
    private const PASS_LIMIT = 4.0;
    private const RUNS = Scripts::MAX_ACTIVE * 2;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Automations: starts scripts when their trigger fires and moves the running ones (no LLM).';
    }

    protected function countPending(object $db): int
    {
        $playthrough = Scripts::playthrough();

        return $playthrough === null ? 0 : count(AutomationRun::pending($playthrough, self::RUNS)) + count(AutomationLibrary::armed($playthrough));
    }

    /** One pass, then a wait for the next second. 0 ends the run: nothing to do, or the game does not answer. */
    protected function runUnit(object $db): int
    {
        $started = microtime(true);
        $playthrough = Scripts::playthrough();
        if ($playthrough !== null) {
            PluginAutomations::keepInStep($playthrough);
        }
        if ($this->countPending($db) === 0) {
            return 0;
        }
        try {
            $game = AutomationGame::connect();
            if (is_string($game)) {
                return 0;
            }
            $this->pass($game, $started);
        } catch (GameRpcException $lost) {
            \Logger::info('[automations] the game did not answer ('.$lost::class.').');

            return 0;
        }
        usleep((int) (max(0.05, self::PASS_SECONDS - (microtime(true) - $started)) * 1_000_000));

        return 1;
    }

    private function pass(AutomationGame $game, float $started): void
    {
        foreach (AutomationRun::endStale($game->playthrough, $game->session, Scripts::STALE_SECONDS) as $run) {
            Scripts::announce($run);
        }
        AutomationFeed::pruneHappenings();
        if ($game->paused()) {
            return;
        }
        ScriptTriggers::pass($game, $started + self::PASS_LIMIT / 2);
        $interpreter = new ScriptInterpreter($game);
        foreach (AutomationRun::pending($game->playthrough, self::RUNS) as $run) {
            if (microtime(true) - $started > self::PASS_LIMIT || $interpreter->advance((string) $run['id']) === 'game_unconfirmed') {
                return;
            }
        }
    }
}

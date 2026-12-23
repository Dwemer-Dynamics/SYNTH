<?php

/**
 * The Background Life courier (chevo's bgl-letters worker and courier pass, managers/BglManager/BglLetters): hands the letters
 * roster NPCs wrote to the player to the running game once they have travelled, and stores the `delivered` and `read`
 * receipts the game reports. No LLM. It runs only while BGL_ENABLED and BGL_LIFE_LETTERS are on, and only for games bound to
 * the channel that list `bgl.letter.deliver` (a flat client; VR never lists it).
 *
 * It also has the game collect the courier's fee (BGL_COURIER_FEE) for the letters the player sends, with
 * `bgl.letter.collect`, whatever BGL_LIFE_LETTERS says: a letter with a fee leaves only once that is settled.
 *
 * One run makes at most LETTERS_PER_RUN calls of each kind, one per letter, oldest letter first. A run counts as work only
 * when it stored a receipt; a letter that waits to be shown, read or paid is asked again on the worker's 5-second cadence.
 */
declare(strict_types=1);

namespace Synth\Workers\BglLetters;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglLetters;
use Synth\Managers\BglManager\BglRoster;
use Synth\Managers\GameRpc\GameCallFailedException;
use Synth\Managers\GameRpc\GameRpcException;
use Synth\Managers\GameRpc\NotifyGameRpcClient;
use Synth\Managers\GameRpc\RpcBridge;
use Synth\Managers\GameRpc\RpcLoopback;
use Synth\Workers\RuntimeWorker;

final class BglLettersWorker extends RuntimeWorker
{
    public const NAME = 'bgl-letters';
    public const LETTERS_PER_RUN = 5;

    private bool $ran = false;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Background Life: the courier hands roster NPCs\' letters to the player in a flat game and records delivery and reading, and collects its fee for the player\'s letters (no LLM).';
    }

    protected function countPending(object $db): int
    {
        if (!BglRoster::enabled()) {
            return 0;
        }
        $carries = BglLetters::courierEnabled();
        $due = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due += count(BglLetters::unpaid($sessionId, $playthroughId, self::LETTERS_PER_RUN)['letters'] ?? []);
            $due += !$carries ? 0 : count(BglLetters::due($sessionId, $playthroughId, self::LETTERS_PER_RUN)['letters'] ?? []);
        }

        return $due;
    }

    protected function runUnit(object $db): int
    {
        if ($this->ran || !BglRoster::enabled()) {
            return 0;
        }
        $this->ran = true;
        $stored = $this->collectFees();
        if (!BglLetters::courierEnabled()) {
            return $stored;
        }
        $calls = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due = BglLetters::due($sessionId, $playthroughId, self::LETTERS_PER_RUN - $calls);
            if (($due['letters'] ?? []) === []) {
                continue;
            }
            $client = new NotifyGameRpcClient($sessionId);
            if (!BglLetters::supported($client)) {
                continue;
            }
            foreach ($due['letters'] as $letter) {
                $calls++;
                try {
                    $state = BglLetters::carry($client, $playthroughId, $due['load'], $letter);
                } catch (GameCallFailedException $error) {
                    // `busy` or a load in progress: the letter is asked again on a later run.
                    \Logger::info("[bgl-letters] letter {$letter['id']}: the game answered {$error->errorCode}.");
                    continue;
                }
                $changed = $state === 'read' || ($state === 'delivered' && !$letter['delivered']);
                $stored += $changed ? 1 : 0;
                if ($changed) {
                    \Logger::info("[bgl-letters] letter {$letter['id']} from {$letter['npc_name']}: {$state}.");
                }
            }
            if ($calls >= self::LETTERS_PER_RUN) {
                break;
            }
        }

        return $stored;
    }

    /** Has each game ask for the courier's fee of the player's waiting letters; returns how many fees were settled. */
    private function collectFees(): int
    {
        $settled = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $unpaid = BglLetters::unpaid($sessionId, $playthroughId, self::LETTERS_PER_RUN);
            $client = new NotifyGameRpcClient($sessionId);
            foreach ($unpaid['letters'] ?? [] as $letter) {
                try {
                    $state = BglLetters::collect($client, $playthroughId, $unpaid['load'], $letter);
                } catch (GameRpcException $error) {
                    // `busy`, a load in progress or no answer: asked again on a later run, and it must not hold up the
                    // letters of NPCs.
                    \Logger::info("[bgl-letters] fee of letter {$letter['id']}: no answer (" . $error->getMessage() . ').');
                    continue;
                }
                if ($state !== null) {
                    $settled++;
                    \Logger::info("[bgl-letters] fee of letter {$letter['id']} to {$letter['npc_name']}: {$state}.");
                }
            }
        }

        return $settled;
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
}

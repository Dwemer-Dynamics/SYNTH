<?php

/**
 * The Background Life courier (chevo's bgl-letters worker and courier pass, managers/BglManager/BglLetters): hands the letters
 * roster NPCs wrote to the player to the running game once they have travelled, and stores the `delivered` and `read`
 * receipts the game reports. No LLM. It runs only while BGL_ENABLED and BGL_LIFE_LETTERS are on, and only for games bound to
 * the channel that list `bgl.letter.deliver` (a flat client; VR never lists it).
 *
 * One run makes at most LETTERS_PER_RUN calls, one per letter, oldest letter first. A run counts as work only when it stored
 * a receipt, so a letter that waits to be shown or read is asked again on the supervisor's idle back-off, not in a loop.
 */
declare(strict_types=1);

namespace Synth\Workers\BglLetters;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\BglManager\BglLetters;
use Synth\Managers\GameRpc\GameCallFailedException;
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
        return 'Background Life: the courier hands roster NPCs\' letters to the player in a flat game and records delivery and reading (no LLM).';
    }

    protected function countPending(object $db): int
    {
        if (!BglLetters::courierEnabled()) {
            return 0;
        }
        $due = 0;
        foreach ($this->games() as [$sessionId, $playthroughId]) {
            $due += count(BglLetters::due($sessionId, $playthroughId, self::LETTERS_PER_RUN)['letters'] ?? []);
        }

        return $due;
    }

    protected function runUnit(object $db): int
    {
        if ($this->ran || !BglLetters::courierEnabled()) {
            return 0;
        }
        $this->ran = true;
        $calls = 0;
        $stored = 0;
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

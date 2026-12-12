<?php

// The save rollback's view of saved history (managers/SaveState/SaveRollback): the loaded save's history frontier, the history
// recorded after it in other generations, and the player's Keep or Delete of that history. No mapped row.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\HistoryRollbackDao;

/** History recorded after a loaded save. */
final class HistoryRollback
{
    /** The loaded save's history frontier (raised by earlier Keeps), or null without an active saved anchor. */
    public static function frontier(string $sessionId, int $generation, string $playthroughId): ?int
    {
        return HistoryRollbackDao::current()->frontier($sessionId, $generation, $playthroughId);
    }

    /** @return array{events: int, through: int} */
    public static function after(string $sessionId, int $generation, string $playthroughId, int $frontier, ?int $through = null): array
    {
        return HistoryRollbackDao::current()->after($sessionId, $generation, $playthroughId, $frontier, $through);
    }

    public static function keep(string $playthroughId, int $through): void
    {
        HistoryRollbackDao::current()->keep($playthroughId, $through);
    }

    /** @return array<string, int>|null rows deleted per table; null when the delete is too large and nothing changed */
    public static function delete(string $sessionId, int $generation, string $playthroughId, int $frontier, int $through): ?array
    {
        return HistoryRollbackDao::current()->delete($sessionId, $generation, $playthroughId, $frontier, $through);
    }
}

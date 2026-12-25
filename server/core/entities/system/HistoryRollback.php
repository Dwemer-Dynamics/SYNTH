<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\HistoryRollbackDao;

/** A saved load's one offer and the decision made against it. No mapped row. */
final class HistoryRollback
{
    /** @return array{status: string, events?: int, through?: int, days?: float, memories?: int, deleted?: array<string, int>} */
    public static function resolve(string $sessionId, int $generation, string $playthroughId, string $runtimeVariant,
        string $decision, ?int $through): array
    {
        return HistoryRollbackDao::current()->resolve($sessionId, $generation, $playthroughId, $runtimeVariant, $decision, $through);
    }

    /** The abandoned lines of play past the newest $keep of each playthrough, oldest first (TimelineBranchDao::surplus). */
    public static function surplus(int $keep): array
    {
        return \Synth\Core\DbManager\Dao\TimelineBranchDao::current()->surplus($keep);
    }

    /** Deletes one of them, unless something changed (HistoryRollbackDao::prune). @return array{status: string, deleted?: array<string, int>} */
    public static function prune(string $playthroughId, string $runtimeVariant, string $line, int $keep): array
    {
        return HistoryRollbackDao::current()->prune($playthroughId, $runtimeVariant, $line, $keep);
    }

    /** Marks one specific abandoned timeline line as kept in Control Panel > Other Timelines. */
    public static function keepTimeline(string $playthroughId, string $runtimeVariant, string $line): array
    {
        return HistoryRollbackDao::current()->keepTimeline($playthroughId, $runtimeVariant, $line);
    }

    /** Deletes one specific abandoned timeline line from Control Panel > Other Timelines. */
    public static function deleteTimeline(string $playthroughId, string $runtimeVariant, string $line): array
    {
        return HistoryRollbackDao::current()->deleteTimeline($playthroughId, $runtimeVariant, $line);
    }
}

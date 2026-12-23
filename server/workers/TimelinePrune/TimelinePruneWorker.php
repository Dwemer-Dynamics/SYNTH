<?php

/**
 * Deletes the oldest lines of play an older save left behind, past SAVED_TIMELINES_KEPT per playthrough; no LLM call.
 *
 * NPCs already do not know these lines (TimelineBranchDao). A line the player chose to keep, or that has a history bookmark,
 * stays. Deletion is the save rollback's own (HistoryRollbackDao), one line per transaction. A line in use is tried again on
 * the next run.
 */
declare(strict_types=1);

namespace Synth\Workers\TimelinePrune;

use Synth\Core\Entities\System\HistoryRollback;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Workers\RuntimeWorker;

final class TimelinePruneWorker extends RuntimeWorker
{
    public const NAME = 'timeline-prune';

    // Lines tried in one run.
    private const PER_RUN = 20;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Deletes the oldest unanswered timelines past Saved Timelines Per Playthrough.';
    }

    protected function countPending(object $db): int
    {
        $keep = self::keep();

        return $keep === 0 ? 0 : count(HistoryRollback::surplus($keep));
    }

    protected function runUnit(object $db): int
    {
        $keep = self::keep();
        $lines = $keep === 0 ? [] : array_slice(HistoryRollback::surplus($keep), 0, self::PER_RUN);
        foreach ($lines as $line) {
            $result = HistoryRollback::prune($line['playthrough_id'], $line['runtime_variant'], $line['id'], $keep);
            if ($result['status'] === 'deleted') {
                \Logger::info('[timeline_prune] deleted playthrough=' . $line['playthrough_id'] . ' line=' . $line['id']
                    . ' rows=' . json_encode($result['deleted']));

                return 1;
            }
            \Logger::info('[timeline_prune] left playthrough=' . $line['playthrough_id'] . ' line=' . $line['id'] . ' reason=' . $result['status']);
        }

        return 0;
    }

    // Lines kept per playthrough; 0 keeps every one.
    private static function keep(): int
    {
        return max(0, min(100, (int) (ConfigManager::shared()->effective('SAVED_TIMELINES_KEPT') ?? 0)));
    }
}

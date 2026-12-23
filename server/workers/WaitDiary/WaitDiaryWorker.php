<?php

/**
 * Writes queued diaries (manual, after sleep and after wait), the jobs synth_diary_dispatch_jobs() runs.
 *
 * This dispatch used to run at the end of the dynamicprofile task. It keeps
 * every rule of the diary jobs: admission must have completed, each attempt
 * has its own lease token, and a result is published only for the save and
 * profile it was frozen from. Upgraded NPC diary jobs receive full profile (including identity and factions), previous diary page,
 * recollections since the last page, up to 60 history lines, private first-person framing, and no-date/no-heading rules.
 */
declare(strict_types=1);

namespace Synth\Workers\WaitDiary;

use Synth\Core\Entities\System\WorkerJob;
use Synth\Workers\RuntimeWorker;

final class WaitDiaryWorker extends RuntimeWorker
{
    public const NAME = 'wait-diary';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Writes queued diaries: manual, after sleep and after wait.';
    }

    protected function runtimeOptions(): array
    {
        return parent::runtimeOptions() + ['load_player_name' => true, 'load_narrator' => true];
    }

    protected function loadNative(string $enginePath): void
    {
        \Logger::setCustomLog($enginePath . 'log/manager.log');
        \Synth\Managers\PromptManager\TurnPrompts::commandPromptsOnce();
        require_once $enginePath . 'lib/chat_helper_functions.php';
        require_once $enginePath . 'lib/data_functions.php';
        require_once $enginePath . 'workers/Profiles/Native/dynamic_update_util.php';
        require_once $enginePath . 'workers/Memory/Native/synth_diary_jobs.php';
    }

    /**
     * Counts the jobs a dispatch would take now (at most five, the dispatch's own page).
     */
    protected function countPending(object $db): int
    {
        return WorkerJob::dispatchableDiaryJobCount();
    }

    /** Maximum history events an automatic or manual NPC diary job may read. */
    public static function maxHistoryEvents(): int
    {
        return \Synth\Managers\Diary\DiaryPage::MAX_HISTORY_EVENTS;
    }

    protected function runUnit(object $db): int
    {
        return \synth_diary_dispatch_jobs($db);
    }
}

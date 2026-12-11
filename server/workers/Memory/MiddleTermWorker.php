<?php

/**
 * Writes the per-NPC middle-term narratives (digests), then runs the legacy store's middle-term pass.
 *
 * A unit is one synth_middleterm_dispatch() call, run here: it keeps its
 * core_worker_job lease, fencing token and save-visibility checks. After the
 * units, the legacy half of the former "middleterm" manager task (legacy
 * narratives and compaction of core_memory) runs once in a fresh process,
 * `workers/Legacy/task_dispatch.php middleterm-legacy`, as before.
 */
declare(strict_types=1);

namespace Synth\Workers\Memory;

use Closure;
use Synth\Workers\Legacy\LegacyDispatchWorker;
use Synth\Workers\RuntimeWorker;
use Synth\Workers\WorkerLimits;
use Synth\Workers\WorkerReport;

final class MiddleTermWorker extends RuntimeWorker
{
    public const NAME = 'middleterm';

    /** @var Closure(string, list<string>): array{0: int, 1: string} */
    private readonly Closure $launcher;

    /**
     * @param Closure(): object|null $runtime Replaces the runtime boot; used by tests.
     * @param array<string, string|true> $options Command-line options; none are used.
     * @param Closure(string, list<string>): array{0: int, 1: string}|null $launcher Replaces the legacy-pass process launcher; used by tests.
     */
    public function __construct(?Closure $runtime = null, array $options = [], ?Closure $launcher = null)
    {
        parent::__construct($runtime, $options);
        $this->launcher = $launcher ?? LegacyDispatchWorker::launchProcess(...);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Writes middle-term narratives and compacts old events into memory summaries.';
    }

    protected function runtimeOptions(): array
    {
        return parent::runtimeOptions() + ['load_player_name' => true, 'load_narrator' => true];
    }

    protected function loadNative(string $enginePath): void
    {
        \Logger::setCustomLog($enginePath . 'log/manager.log');
        require_once $enginePath . 'workers/Memory/Native/synth_middleterm_jobs.php';
    }

    /**
     * Returns 1: discovery reserves an owner, so it cannot count without writing.
     */
    protected function countPending(object $db): int
    {
        return 1;
    }

    protected function runUnit(object $db): int
    {
        return \synth_middleterm_dispatch($db) === null ? 0 : 1;
    }

    public function run(WorkerLimits $limits): WorkerReport
    {
        $report = parent::run($limits);
        [$exitCode, $output] = ($this->launcher)(dirname(__DIR__, 2) . '/workers/Legacy/task_dispatch.php', ['middleterm-legacy']);
        if ($exitCode !== 0) {
            $report->addFailure('middleterm-legacy', "exit code {$exitCode}");
        }

        return $report->finish($report->unitsPending);
    }
}

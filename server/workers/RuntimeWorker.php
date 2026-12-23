<?php

/**
 * Base of a native worker: it runs its work in the `bin/worker.php` process instead of launching a dispatch script.
 *
 * The supervisor already starts every run as a fresh PHP process, so the
 * runtime (settings and one database connection) is booted here once, on
 * first use, and shared by every unit of the run. A unit is whatever one call
 * of the wrapped Native function does; the function keeps its own leases,
 * fencing and save-visibility checks, so this class only counts and bounds.
 * Nothing a provider returned reaches the report: a failed unit is recorded
 * by its exception class only.
 */
declare(strict_types=1);

namespace Synth\Workers;

use Closure;
use Throwable;

abstract class RuntimeWorker implements WorkerInterface
{
    /** @var Closure(): object Returns the booted database handle; replaced by tests. */
    private readonly Closure $runtime;

    private ?object $db = null;

    /**
     * @param Closure(): object|null $runtime Replaces the runtime boot; used by tests.
     * @param array<string, string|true> $options Options of the command line; native workers take none.
     */
    public function __construct(?Closure $runtime = null, protected readonly array $options = [])
    {
        $this->runtime = $runtime ?? fn (): object => $this->bootRuntime();
    }

    /**
     * Counts what is waiting now without calling a provider or writing anything.
     */
    abstract protected function countPending(object $db): int;

    /**
     * Does one unit of work; returns how many units it completed, 0 when nothing was waiting.
     */
    abstract protected function runUnit(object $db): int;

    /**
     * Returns the options passed to synthRuntimeBootstrap() for this worker.
     *
     * @return array<string, bool>
     */
    protected function runtimeOptions(): array
    {
        return ['load_general_settings' => true, 'load_stt_connector' => false];
    }

    /**
     * Loads the legacy files the wrapped functions need, after the runtime is booted.
     */
    protected function loadNative(string $enginePath): void
    {
    }

    public function pendingUnits(): int
    {
        return $this->countPending($this->db());
    }

    public function run(WorkerLimits $limits): WorkerReport
    {
        $report = new WorkerReport($this->name());
        $db = $this->db();
        $attempted = 0;
        $limitReached = false;
        while (true) {
            if ($limits->reached($attempted)) {
                $limitReached = true;
                break;
            }
            $attempted++;
            try {
                $done = \Synth\Drivers\Llm\ModelSlot::during(\Synth\Drivers\Llm\ModelSlot::WORKER, fn () => $this->runUnit($db));
            } catch (\Synth\Drivers\Llm\ModelBusy) {
                // Keep the unit pending for the next scheduled pass without a provider failure.
                $report->unitsSkipped++;
                return $report->finish(1);
            } catch (\SYNTHProtocolCancelled) {
                // A save, load or newer request made this unit stale; the Native function already discarded it.
                $report->unitsSkipped++;
                break;
            } catch (Throwable $error) {
                $report->addFailure($this->name(), $error::class);
                break;
            }
            if ($done < 1) {
                break;
            }
            $report->unitsDone += $done;
        }

        return $report->finish($limitReached && $report->unitsDone > 0 ? 1 : 0);
    }

    /**
     * Returns the database handle, booting the runtime on first use.
     */
    protected function db(): object
    {
        return $this->db ??= ($this->runtime)();
    }

    /**
     * Boots the server runtime the way `workers/Legacy/task_dispatch.php` does and returns its database handle.
     */
    private function bootRuntime(): object
    {
        $enginePath = dirname(__DIR__) . DIRECTORY_SEPARATOR;
        \Synth\Bootstrap::set('ENGINE_ROOT', $enginePath);
        require_once $enginePath . 'lib/runtime_bootstrap.php';
        // An unreachable database throws (exit 1) instead of the legacy connection's plaintext exit, which bin/worker.php
        // would otherwise report as "nothing pending".
        synthRuntimeBootstrap($enginePath, ['throw_db_connection_errors' => true] + $this->runtimeOptions());
        \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);
        $this->loadNative($enginePath);

        return \Synth\Bootstrap::db();
    }
}

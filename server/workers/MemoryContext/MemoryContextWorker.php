<?php

/**
 * Turns completed native dialogue turns into memory summaries (core_memory_summary), one frozen batch per unit.
 *
 * It wraps synth_memory_dispatch() unchanged: discovery reserves one session
 * briefly, the job keeps its core_worker_job lease and fencing token, and a
 * summary made stale by a save or load is never published. The embedding is
 * no longer fetched inside the job; memory-embedding adds it afterwards.
 */
declare(strict_types=1);

namespace Synth\Workers\MemoryContext;

use Synth\Workers\RuntimeWorker;

class MemoryContextWorker extends RuntimeWorker
{
    public const NAME = 'memory-context';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Creates NPC memory summaries from completed dialogue turns.';
    }

    /**
     * Returns 0 when automatic summaries are off, else 1: discovery reserves a session, so it cannot count without writing.
     */
    protected function countPending(object $db): int
    {
        return self::automaticSummaries() ? 1 : 0;
    }

    protected function runUnit(object $db): int
    {
        return \synth_memory_dispatch($db) === null ? 0 : 1;
    }

    protected function loadNative(string $enginePath): void
    {
        require_once $enginePath . 'workers/Memory/Native/synth_memory_dispatch.php';
    }

    /**
     * Reads the AUTO_CREATE_SUMMARYS feature setting the way synth_memory_dispatch() does.
     */
    private static function automaticSummaries(): bool
    {
        $automatic = (\Synth\Bootstrap::config('FEATURES')['MEMORY_EMBEDDING'] ?? [])['AUTO_CREATE_SUMMARYS'] ?? true;

        return $automatic !== false && !in_array(strtolower(trim(strval($automatic))), ['0', 'false', 'off', 'no'], true);
    }
}

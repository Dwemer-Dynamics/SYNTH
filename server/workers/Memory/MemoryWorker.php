<?php

/**
 * Keeps the former "memory" worker name working: it is memory-context under its old name.
 *
 * It is in no lane, so the supervisor never runs both; `bin/worker.php memory` and older launch scripts still work.
 */
declare(strict_types=1);

namespace Synth\Workers\Memory;

use Synth\Workers\MemoryContext\MemoryContextWorker;

final class MemoryWorker extends MemoryContextWorker
{
    public const NAME = 'memory';

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Former name of memory-context; creates NPC memory summaries from completed dialogue turns.';
    }
}

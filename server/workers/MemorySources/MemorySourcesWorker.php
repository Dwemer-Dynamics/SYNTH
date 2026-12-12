<?php

/**
 * Copies published diaries into memory (core_memory, source_type='diary') with no LLM call.
 *
 * Each published diary is copied once, owned by its author alone (companions
 * is the author's name), and marked by its tags so a repeated or interrupted
 * run copies only what is missing. Native recall reads diaries from their own
 * save-checked store and is unchanged; the copy is what the legacy Memories
 * page and the legacy store's readers see. Background Life diary entries
 * (core_bgl_entry, managers/BglManager) are copied the same way, tagged
 * `Bgl-diary,<id>`, after the native diaries.
 */
declare(strict_types=1);

namespace Synth\Workers\MemorySources;

use Synth\Core\Entities\System\BglLife;
use Synth\Core\Entities\System\DiaryResult;
use Synth\Workers\RuntimeWorker;

final class MemorySourcesWorker extends RuntimeWorker
{
    public const NAME = 'memory-sources';

    // Diaries copied per unit; one statement copies them all.
    private const BATCH = 50;

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Copies published diaries into memory without an LLM call.';
    }

    protected function countPending(object $db): int
    {
        return DiaryResult::countUncopiedToMemory() + BglLife::countUncopiedDiaries(null);
    }

    protected function runUnit(object $db): int
    {
        // One short transaction holds the copy lock; no provider is called inside it.
        $copied = (int) $db->withManagementTransaction(static fn (): int => DiaryResult::copyToMemory(self::BATCH));

        return $copied > 0 ? $copied : (int) $db->withManagementTransaction(static fn (): int => BglLife::copyDiariesToMemory(null, self::BATCH));
    }
}

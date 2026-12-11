<?php

declare(strict_types=1);

namespace Synth\Tests\DecisionManager;

use Synth\Drivers\Llm\Logging\LlmRequestRecorder;

/** Keeps every request-log row a decision writes, so tests can read what would be stored. */
final class RecordingRecorder implements LlmRequestRecorder
{
    /** @var list<array<string, mixed>> */
    public array $begun = [];
    /** @var list<array<string, mixed>> */
    public array $ended = [];

    public function begin(array $entry): ?int
    {
        $this->begun[] = $entry;

        return count($this->begun);
    }

    public function end(?int $id, array $result): void
    {
        $this->ended[] = ['id' => $id] + $result;
    }
}

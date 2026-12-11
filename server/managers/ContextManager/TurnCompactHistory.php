<?php

namespace Synth\Managers\ContextManager;

// What TurnHistoryCompaction leaves for the rest of a legacy turn: the world context and history messages the model
// call uses, and the compact history block the system prompt carries ('' when the history is not compacted).
final class TurnCompactHistory
{
    public function __construct(public readonly mixed $contextDataFull, public readonly mixed $compactHistoryBlock)
    {
    }
}

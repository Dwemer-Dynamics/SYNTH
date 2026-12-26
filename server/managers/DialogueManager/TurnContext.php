<?php

namespace Synth\Managers\DialogueManager;

// The explicit state of one admitted legacy dialogue turn, passed to the turn classes moved out of
// api/v2/pipeline.php instead of having them read the pipeline's globals. $gameRequest and $inventoryPromptText
// are references to the pipeline's variables: the legacy code that still runs at global scope (and reads them through
// the Bootstrap accessors) sees every change a turn class makes, and the other way round. They are untyped (mixed) because a typed
// property would also type-check the pipeline's own writes to them.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnContext
{
    public mixed $gameRequest;
    public mixed $inventoryPromptText;
    public ?\Closure $pendingPerception = null;
    // The addressed character and world at prompt time, only for a registered reply listener.
    public ?array $extensionReplyContext = null;

    public function __construct(public readonly object $db, array &$gameRequest, public readonly array $wireEvent,
        public readonly mixed $transcript, public readonly bool $autoChat, mixed &$inventoryPromptText,
        public readonly mixed $startTime)
    {
        $this->gameRequest = &$gameRequest;
        $this->inventoryPromptText = &$inventoryPromptText;
    }
}

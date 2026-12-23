<?php

namespace Synth\Managers\DialogueManager;

// The model call's per-turn state that call_llm(), the LLM drivers and the speech output used to read from the
// pipeline's globals by name: the context messages, the call overrides, the spoken lines and sent actions so far, and
// the error flag. TurnRequestSetup::begin() starts one per turn; the pipeline keeps its own variables as references
// to these properties, so both sides see every change. Outside a turn (workers, tools, UI previews) current() is an
// empty state, as the missing globals were.
// Untyped (mixed) and no strict_types: legacy code assigns the same loosely typed values as before.
final class TurnState
{
    public bool $toastRequested = false;
    // Narration can leave the server before an NPC line is recorded.
    public bool $replyStarted = false;
    public ?DialogueStageTiming $timing = null;
    public mixed $contextData = null;
    public mixed $overrideParameters = [];
    public mixed $talkedSoFar = [];
    public mixed $alreadySent = [];
    public mixed $errorTriggered = false;

    private static ?self $current = null;

    /** A fresh state for a new turn; it becomes current(). */
    public static function begin(): self
    {
        return self::$current = new self();
    }

    public static function current(): self
    {
        return self::$current ??= new self();
    }
}

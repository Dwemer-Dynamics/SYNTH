<?php

namespace Synth\Managers\ContextManager;

// What TurnHistoryLoader::load() leaves for the rest of the legacy dialogue pipeline: the speaker's historic context,
// the world (location and nearby) context and the memory offered for this turn.
final class TurnHistory
{
    public $contextDataHistoric = null;
    public $contextDataWorld = null;
    public $memoryInjectionCtx = null;
}

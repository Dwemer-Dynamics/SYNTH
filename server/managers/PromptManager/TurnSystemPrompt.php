<?php

namespace Synth\Managers\PromptManager;

// What TurnPromptBuilder::build() leaves for the rest of the legacy dialogue pipeline: the system message ($head, with
// the compact history appended), the prompt sections it logs, and the captured actor and equipment observations the
// pipeline appends to the call's context afterwards.
final class TurnSystemPrompt
{
    public $head = null;
    public $promptCompositionSections = null;
    public $turnActorStates = null;
    public $equipmentActorStates = null;
    public $equipmentPrompt = null;
    public $playerIdentity = null;
    public $targetIdentity = null;
}

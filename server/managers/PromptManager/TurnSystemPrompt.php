<?php

namespace Synth\Managers\PromptManager;

use Synth\Managers\ContextManager\TurnPartyContext;

// What TurnPromptBuilder::build() leaves for the rest of the legacy dialogue pipeline: the system message ($head, with
// the compact history appended), the prompt sections it logs, the player-first Adventuring Party block, and the captured
// actor and equipment observations the pipeline appends to the call's context afterwards.
final class TurnSystemPrompt
{
    public $head = null;
    public string $volatileSystemPrompt = '';
    /** @var array<string, string> Ordered, formatted volatile core sections keyed by anchor/section tag. */
    public array $volatileSections = [];
    public ?bool $markdownEnabled = null;
    public ?array $compactHistoryMessage = null;
    public $promptCompositionSections = null;
    public $turnActorStates = null;
    public $equipmentActorStates = null;
    public $equipmentPrompt = null;
    public $playerIdentity = null;
    public $targetIdentity = null;
    public ?string $adventuringParty = null;

    /** Empty core sections keep their anchor position without emitting blank lines. */
    public static function joinSections(array $sections): string
    {
        $parts = array_filter($sections, static fn (string $part): bool => $part !== '');
        return $parts === [] ? '' : implode("\n\n", $parts) . "\n";
    }

    /**
     * Renders the <adventuring_party> section with the player named first, or '' when solo.
     *
     * @param array<int, mixed> $companions
     */
    public static function partySection(array $companions, string $playerName = 'Sole Survivor'): string
    {
        $lines = TurnPartyContext::partyLines($companions, $playerName);
        if ($lines === '') {
            return '';
        }

        return "<adventuring_party>\n{$lines}\n</adventuring_party>";
    }
}

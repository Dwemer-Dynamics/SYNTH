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
    /** @var array<string,string> Profile keys before the live context, including empty anchors. */
    public array $profileSections = [];
    public bool $compactHistoryEnabled = true;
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

    // Return the messages before and after history. In standard mode each core section
    // and its additions form one user message. Compact mode splits only when history exists.
    public function layoutWithSections(array $sections, bool $hasHistory): array
    {
        $join = static fn(array $parts): string => implode("\n\n", array_filter($parts, static fn(string $s): bool => $s !== ''));
        $system = static fn(string $text): array => ['role' => 'system', 'content' => $text];
        if ($this->compactHistoryEnabled) {
            $split = count($sections);
            if ($hasHistory) {
                foreach (array_keys($sections) as $index => $key) {
                    if (isset($this->volatileSections[$key]) || $key === '_volatile') {
                        $split = $index;
                        break;
                    }
                }
            }
            $live = $join(array_slice($sections, $split));
            return [[$system($join(array_slice($sections, 0, $split)))], $live === '' ? [] : [$system($live)]];
        }

        $groups = [];
        foreach ($sections as $key => $part) {
            if (!str_starts_with($key, 'extension:')) $anchor = $key;
            $groups[$anchor][] = $part;
        }
        $head = [$system($join($groups['roleplay_instructions']))];
        unset($groups['roleplay_instructions']);
        foreach (['character' => $groups['character']] + $groups as $parts) {
            $text = $join($parts);
            if ($text !== '') $head[] = ['role' => 'user', 'content' => $text];
        }
        if ($hasHistory) {
            $head[] = ['role' => 'user', 'content' => $this->markdownEnabled
                ? "## Historic context\nThe events and dialogue so far, oldest first."
                : "<historic_context>\nThe events and dialogue so far, oldest first.\n</historic_context>"];
        }
        return [$head, []];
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

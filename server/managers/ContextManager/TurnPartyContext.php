<?php

namespace Synth\Managers\ContextManager;

use Synth\Managers\DialogueManager\TurnContext;

// Caches the current party for an admitted legacy dialogue turn, marks whether the speaker is outside it (IS_NPC),
// and builds the player-first Adventuring Party lines (<PlayerName> (the player), then companions; empty when solo).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnPartyContext
{
    public static function prepare(TurnContext $turn): void
    {
        $gameRequest = &$turn->gameRequest;

        \Logger::phaseStart("party_context_prepare", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        \Synth\Bootstrap::set('CACHE_PARTY', DataGetCurrentPartyConf());
        $currentParty = json_decode(\Synth\Bootstrap::config("CACHE_PARTY"), true);
        if (is_array($currentParty)) {
            if (in_array(\Synth\Bootstrap::config("SYNTH_NAME"), array_keys($currentParty))) {
                \Synth\Bootstrap::set('IS_NPC', false);
            } else {
                \Synth\Bootstrap::set('IS_NPC', true);
            }
        } else {
            \Synth\Bootstrap::set('IS_NPC', false);
        }

        $companions = is_array($currentParty) ? array_keys($currentParty) : [];
        $playerName = trim((string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? 'Sole Survivor'));
        \Synth\Bootstrap::set('CACHE_PARTY_LINES', self::partyLines($companions, $playerName));

        \Logger::phaseEnd("party_context_prepare", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "party_count" => is_array($currentParty) ? count($currentParty) : 0,
            "is_npc" => !empty(\Synth\Bootstrap::config('IS_NPC')) ? 1 : 0,
        ], "info");
    }

    /**
     * Returns the Adventuring Party one name per line: the player first as "<PlayerName> (the player)",
     * followed by each companion. Returns '' when no companions are present (omitting the section when solo).
     *
     * @param array<int, mixed> $companions
     */
    public static function partyLines(array $companions, string $playerName = 'Sole Survivor'): string
    {
        $cleanCompanions = [];
        foreach ($companions as $name) {
            if (!is_string($name)) {
                continue;
            }
            $trimmed = trim($name);
            if ($trimmed === '' || $trimmed === '<no name>') {
                continue;
            }
            $cleanCompanions[] = $trimmed;
        }
        $cleanCompanions = array_values(array_unique($cleanCompanions));
        if ($cleanCompanions === []) {
            return '';
        }

        $player = trim($playerName);
        if ($player === '') {
            $player = 'Sole Survivor';
        }

        return implode("\n", [$player . ' (the player)', ...$cleanCompanions]);
    }
}

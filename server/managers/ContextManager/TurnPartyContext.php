<?php

namespace Synth\Managers\ContextManager;

use Synth\Managers\DialogueManager\TurnContext;

// Caches the current party for an admitted legacy dialogue turn and marks whether the speaker is outside it (IS_NPC).
// Moved unchanged from main_synth_pipeline.php (R07b).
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
        $currentParty=json_decode(\Synth\Bootstrap::config("CACHE_PARTY"),true);
        if (is_array($currentParty)) {
            if (in_array(\Synth\Bootstrap::config("SYNTH_NAME"),array_keys($currentParty))) {
                \Synth\Bootstrap::set('IS_NPC', false);
            } else
                \Synth\Bootstrap::set('IS_NPC', true);
        } else
            \Synth\Bootstrap::set('IS_NPC', false);
        \Logger::phaseEnd("party_context_prepare", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "party_count" => is_array($currentParty) ? count($currentParty) : 0,
            "is_npc" => !empty(\Synth\Bootstrap::config('IS_NPC')) ? 1 : 0,
        ], "info");
    }
}

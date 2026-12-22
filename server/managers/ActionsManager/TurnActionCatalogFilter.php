<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\DialogueManager\TurnContext;

// The action catalog of an admitted legacy turn after its history loaded: a rechat or narration with actions allowed
// keeps only the canonical rechat actions, the action enforcement prompts are cleared, and a Rolemaster-controlled NPC
// is marked. Moved unchanged from main_synth_pipeline.php (R07b); the pipeline's global $FUNCTIONS_ARE_ENABLED is
// written through Bootstrap, which is the same variable.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnActionCatalogFilter
{
    // $currentNpcData is the speaker's NPC row as the prompt includes left it.
    public static function apply(TurnContext $turn, $currentNpcData): void
    {
        $gameRequest = &$turn->gameRequest;
        $startTime = $turn->startTime;

        // Rechat case
        if (in_array($gameRequest[0],["rechat","narration"]) ) {
            // CHAOS mode

            $rechatAllowsActions = filter_var(\Synth\Bootstrap::config("RECHAT_ALLOW_ACTIONS") ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($rechatAllowsActions) {
                \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);

                \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
                \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");

                // Plugin action prompts can break rechat actor addressing: "Respond to #target# as #synth_name#".
                \Synth\Bootstrap::set('action_prompts', []);
                \Synth\Bootstrap::set('ENABLED_FUNCTIONS', function_exists('synthFilterCanonicalActionCodeList')
                    ? synthFilterCanonicalActionCodeList(\Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? [])
                    : (\Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? []));

                $rechatEnabledFunctionSet = array_fill_keys(\Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? [], true);
                $rechatActionAllowed = function ($functionCode) use ($rechatEnabledFunctionSet) {
                    return synth_rechat_action_code_allowed($functionCode) && isset($rechatEnabledFunctionSet[$functionCode]);
                };

                \Synth\Bootstrap::set('ENABLED_FUNCTIONS', array_values(array_unique(array_filter(
                    \Synth\Bootstrap::config("ENABLED_FUNCTIONS") ?? [],
                    function ($functionCode) use ($rechatActionAllowed) {
                        return $rechatActionAllowed($functionCode);
                    }
                ))));

                \Synth\Bootstrap::set('FUNCTIONS', array_values(array_filter(
                    \Synth\Bootstrap::config("FUNCTIONS") ?? [],
                    function ($functionEntry) use ($rechatActionAllowed) {
                        if (!is_array($functionEntry) || empty($functionEntry["name"])) {
                            return false;
                        }
                        $functionCode = function_exists('getFunctionCodeName')
                            ? getFunctionCodeName($functionEntry["name"])
                            : $functionEntry["name"];
                        return $functionCode !== false && $rechatActionAllowed($functionCode);
                    }
                )));

                \Logger::info("[RECHAT_ACTIONS] Restricted rechat action catalog to: " . implode(",", \Synth\Bootstrap::config("ENABLED_FUNCTIONS")));

            }
        }

        // Instruction reinforcement
        if (in_array($gameRequest[0],["instruction"]) ) {

            \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
            \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");

        }

        // Enforce actions
        \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
        \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");

        // Rolemaster stuff
        if (synthResolveNpcRolemasterState(\Synth\Bootstrap::config("SYNTH_NAME") ?? '', [
            'npc_data' => $currentNpcData ?? null,
        ])) {
            \Synth\Bootstrap::set('is_rolemastered', true);
            \Synth\Bootstrap::set('NPC_ROLEMASTERED', true);
            error_log((\Synth\Bootstrap::config('SYNTH_NAME') . " is_rolemastered"));
            \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
            \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");
        }

        error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

        if (!empty(\Synth\Bootstrap::config('DIRECT_NARRATOR_DIALOGUE'))) {
            \Synth\Bootstrap::set('PATCH_PROMPT_ENFORCE_ACTIONS', false);
            \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', "");
        }

        // When PerformSong is offered on a music-capable turn, buffer the spoken intro until PerformSong resolves.
        if (PerformSongAction::isOfferedInBootstrap()) {
            \Synth\Bootstrap::set('SYNTH_RESPONSE_STREAMING', false);
        }
    }
}

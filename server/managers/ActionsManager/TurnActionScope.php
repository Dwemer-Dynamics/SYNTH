<?php

namespace Synth\Managers\ActionsManager;

use Synth\Managers\DialogueManager\TurnContext;

// Whether an admitted legacy dialogue turn may offer actions (FUNCTIONS_ARE_ENABLED), by request type, and the speaker
// prefix removed from instructions and suggestions. Moved unchanged from main_synth_pipeline.php (R07b); the pipeline's
// global $FUNCTIONS_ARE_ENABLED is written through Bootstrap, which is the same variable.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnActionScope
{
    public static function enable(TurnContext $turn): void
    {
        $gameRequest = &$turn->gameRequest;

        // Only allow actions for explicit action-capable requests. Normal NPC chat is
        // explicit player input, so it must opt in before prompt/includes build the
        // JSON action schema and available action list.
        $rechatAllowsActionsForPrompt = filter_var(\Synth\Bootstrap::config("RECHAT_ALLOW_ACTIONS") ?? false, FILTER_VALIDATE_BOOLEAN);
        $actionCapableRequestTypes = ["inputtext","inputtext_s","narrator_inputtext","instruction","welcome","cheatmode"];
        if ($rechatAllowsActionsForPrompt) {
            $actionCapableRequestTypes[] = "rechat";
            $actionCapableRequestTypes[] = "narration";
        }
        if (in_array($gameRequest[0], $actionCapableRequestTypes, true)) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
        } else {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
        }

        // Direct narrator dialogue is an explicit action-capable request path.
        // Keep DB-backed narrator actions enabled so narrator_inputtext exposes
        // the current Fallout action catalog instead of speech-only JSON.
        if ($gameRequest[0] === "narrator_inputtext") {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
        }

        // Force actions when instruction issued
        if (in_array($gameRequest[0],["instruction"])) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
            // Remove any "SpeakerName:" prefix to prevent player/NPC attribution in instructions
            $gameRequest[3] = preg_replace('/^[^:]+:\s*/', '', $gameRequest[3]);
        }

        // An object NPC (NpcRegistration\ObjectNpcWire) is an item that can only hear and talk: it is never offered an action.
        if (!empty((\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? [])['object_binding'] ?? null)) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
        }

        if (in_array($gameRequest[0],["suggestion"])) {
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', false);
            // Remove any "SpeakerName:" prefix to prevent player/NPC attribution in suggestions
            $gameRequest[3] = preg_replace('/^[^:]+:\s*/', '', $gameRequest[3]);
        }
    }

    /**
     * True when the addressed NPC or turn context reports an active quest scene (dialogue travel is refused then).
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $context
     */
    public static function inQuestScene(array $event, array $context = []): bool
    {
        if ($context === [] && function_exists('synth_protocol_current_context')) {
            $db = \Synth\Bootstrap::db() ?? null;
            if (is_object($db) && isset($event['session_id'])) {
                $liveContext = \synth_protocol_current_context($db, $event);
                if (is_array($liveContext)) {
                    $context = $liveContext;
                }
            }
        }
        if (($event['payload']['in_quest_scene'] ?? null) === true
            || ($event['payload']['quest_scene_active'] ?? null) === true
            || ($context['payload']['world']['quest_scene_active'] ?? null) === true) {
            return true;
        }
        $target = $context['target'] ?? $context['payload']['target'] ?? null;
        $targetForm = is_array($target) ? strtoupper(strval($target['form_id'] ?? '')) : '';
        foreach ($context['payload']['actor_states'] ?? [] as $state) {
            if (!is_array($state)) {
                continue;
            }
            $stateForm = strtoupper(strval($state['actor']['form_id'] ?? ''));
            if (($targetForm === '' || $stateForm === $targetForm)
                && (($state['in_quest_scene'] ?? null) === true || ($state['quest_scene_active'] ?? null) === true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * TravelTo is offered to any managed NPC (with or without Background Life), starting anywhere (including
     * interiors and walled settlements like Diamond City, Goodneighbor or Vaults), replacing active orders,
     * and refusing only while the NPC is in an active quest scene.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $context
     */
    public static function travelToAllowed(array $event, array $context = []): bool
    {
        return !self::inQuestScene($event, $context);
    }

    /**
     * Withholds single-companion order offers when a group decision failed on an unaimed line.
     */
    public static function withholdOrderActions(): void
    {
        $withheld = ['FollowPlayer', 'StopFollowing', 'TakeASeat', 'SetPace', 'WaitHere', 'ReleaseWait', 'Sleep', 'Follow',
            'EnterPowerArmor', 'ExitPowerArmor'];
        $enabled = \Synth\Bootstrap::config('ENABLED_FUNCTIONS');
        if (is_array($enabled)) {
            \Synth\Bootstrap::set('ENABLED_FUNCTIONS', array_values(array_diff($enabled, $withheld)));
        }
        $functions = \Synth\Bootstrap::config('FUNCTIONS');
        if (is_array($functions) && function_exists('getFunctionCodeName')) {
            \Synth\Bootstrap::set('FUNCTIONS', array_values(array_filter(
                $functions,
                static fn ($entry): bool => !in_array(\getFunctionCodeName($entry['name'] ?? ''), $withheld, true)
            )));
        }
    }
}

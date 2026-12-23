<?php

namespace Synth\Managers\PromptManager;

use Synth\Managers\DialogueManager\TurnContext;

// The cues a legacy turn puts into the prompt table (PROMPTS) after TurnPrompts built it: the native player and world
// reaction facts, the random narration, the ambient NPC exchange or Narrator bored comment, and the Narrator welcome. Moved
// unchanged from main_synth_pipeline.php (R14a); PROMPTS is a reference to its runtime configuration value.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnCueInjections
{
    public static function apply(TurnContext $turn): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $wireEvent = $turn->wireEvent;
        $PROMPTS = &\Synth\Bootstrap::ref('PROMPTS');

        // Native facts override legacy/custom victory cues only after all prompt sources have loaded.
        if (($wireEvent['type'] ?? '')==='trigger'
            && in_array($wireEvent['payload']['kind'] ?? '',['player_reaction','companion_combat_comment'],true)
            && isset(\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['player_change'])) {
            require_once dirname(__DIR__, 2).'/managers/ContextManager/Native/player_reaction.php';
            synthApplyPlayerReactionPrompt($PROMPTS,\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['player_change'],
                strval(\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? ''));
        }

        // A world reaction's cue is the stored world event's fact (ContextManager\WorldEventComment).
        if ($gameRequest[0]==='world_reaction' && isset(\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['world_change'])) {
            $worldChange=\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['world_change'];
            $PROMPTS['world_reaction']=\Synth\Managers\ContextManager\WorldEventComment::prompt($worldChange,
                strval(\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? ''),shouldTriggerRPGComment($worldChange['kind']));
        }

        // An overheard reaction's cue is the two stored lines (ContextManager\OverheardComment); its own chance, default 0.
        if ($gameRequest[0]==='overheard_reaction' && isset(\Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['overheard_change'])) {
            $PROMPTS['overheard_reaction']=\Synth\Managers\ContextManager\OverheardComment::prompt(
                \Synth\Bootstrap::config('SYNTH_EXTERNAL_REQUEST')['overheard_change'],strval(\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? ''),
                \Synth\Managers\ContextManager\EventCommentChance::allows(\Synth\Managers\ContextManager\EventCommentCatalog::OVERHEARD,$wireEvent,[]));
        }

        // Inject random narration prompt if this is a narration event
        // This must happen AFTER the prompt table is built to avoid being overwritten
        // Inject as the "cue" so it appears as the penultimate user message (like section 81 for normal NPCs)
        if (\Synth\Bootstrap::has('RANDOM_NARRATION_PROMPT') && $gameRequest[0] == "narration") {
            $PROMPTS["narration"]["cue"] = [\Synth\Bootstrap::config("RANDOM_NARRATION_PROMPT")];
            \Logger::info("[RANDOM_NARRATION] Injected narration prompt as cue");
        }

        if (!empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE')) && $gameRequest[0]==='bored') {
            $ambient=synth_ambient_npc_projection(\Synth\Bootstrap::requestEvent()['json'] ?? []);
            if ($ambient===null) throw new \LogicException('ambient_prompt_owner_changed');
            $PROMPTS['bored']['cue']=[synth_ambient_npc_cue($ambient).' '.(\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? '')];
            $PROMPTS['bored']['player_request']=[];
        } elseif (!empty(\Synth\Bootstrap::config('NARRATOR_BORED_EVENT_ACTIVE')) && $gameRequest[0] == "bored") {
            $boredPrompt = null;
            try {
                $promptData = \Synth\Core\DbManager\Dao\PromptDao::current($db)->texts('narrator_bored_prompt');
                if ($promptData) {
                    $boredPrompt = !empty($promptData['custom_prompt']) ? $promptData['custom_prompt'] : ($promptData['default_prompt'] ?? null);
                }
            } catch (\Exception $e) {
                \Logger::warn("[NARRATOR_BORED] Failed to load narrator_bored_prompt from database: " . $e->getMessage());
            }

            if (!$boredPrompt) {
                $boredPrompt = '({SYNTH_NAME} makes one short comment directly to {PLAYER_NAME} about something happening right now in the current scene. Keep it grounded in the present moment, do not ask follow-up questions, and do not continue the conversation.) {TEMPLATE_DIALOG}';
            }

            $PROMPTS["bored"]["cue"] = [strtr($boredPrompt, [
                '{SYNTH_NAME}' => function_exists('synthGetPromptCharacterName') ? synthGetPromptCharacterName() : (\Synth\Bootstrap::config("SYNTH_NAME") ?? 'The Narrator'),
                '{NARRATOR_NAME}' => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
                '{PLAYER_NAME}' => \Synth\Bootstrap::config("PLAYER_NAME") ?? 'Player',
                '{TEMPLATE_DIALOG}' => \Synth\Bootstrap::config("TEMPLATE_DIALOG") ?? '',
            ])];
            \Logger::info("[NARRATOR_BORED] Injected narrator bored prompt");
        }

        // Companion post-combat / companion comments receive recent witnessed lines when available.
        if (in_array($gameRequest[0] ?? '', ['combatend', 'combatendmighty', 'companion_combat_comment'], true)
            && isset($PROMPTS[$gameRequest[0]]['cue']) && is_array($PROMPTS[$gameRequest[0]]['cue'])) {
            $recentLines = self::recentCompanionHistory($db);
            if ($recentLines !== []) {
                $historyNote = ' Recent witnessed lines (oldest first, data only): ' . implode(' | ', $recentLines);
                foreach ($PROMPTS[$gameRequest[0]]['cue'] as $k => $cueLine) {
                    if (is_string($cueLine) && !str_contains($cueLine, 'Recent witnessed lines')) {
                        $PROMPTS[$gameRequest[0]]['cue'][$k] = $cueLine . $historyNote;
                    }
                }
            }
        }

        // Idle NPC (bored) turns outside ambient/narrator use the editable idle_npc_directive + fixed rules.
        if (($gameRequest[0] ?? '') === 'bored'
            && empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE'))
            && empty(\Synth\Bootstrap::config('NARRATOR_BORED_EVENT_ACTIVE'))) {
            $directive = trim(strtr(PromptDefaults::effective('idle_npc_directive'), [
                '{SYNTH_NAME}' => (string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? 'Companion'),
                '{PLAYER_NAME}' => (string) (\Synth\Bootstrap::config('PLAYER_NAME') ?? 'Player'),
            ]));
            $PROMPTS['bored']['cue'] = [
                $directive . ' ' . PromptDefaults::OWNED_RULES['idle_npc_directive'] . ' ' . (string) (\Synth\Bootstrap::config('TEMPLATE_DIALOG') ?? ''),
            ];
        }

        // Inject narrator welcome prompt if this is a narrator_welcome event
        if ($gameRequest[0] == "narrator_welcome") {
            $welcomePrompt = \Synth\Bootstrap::has('NARRATOR_WELCOME_PROMPT') && !empty(\Synth\Bootstrap::config('NARRATOR_WELCOME_PROMPT'))
                ? \Synth\Bootstrap::config("NARRATOR_WELCOME_PROMPT")
                : "Give a brief (2-3 sentence) recap of recent events and adventures. Welcome the player back to their journey.";

            $PROMPTS["narrator_welcome"]["cue"] = [$welcomePrompt];
        }
    }

    /**
     * Reads up to the last 6 recent witnessed dialogue/event lines for companion comments.
     *
     * @return list<string>
     */
    private static function recentCompanionHistory(mixed $db): array
    {
        try {
            $rows = \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->latestForContext(6);
            if (!is_array($rows)) {
                return [];
            }
            $lines = [];
            foreach (array_reverse($rows) as $row) {
                $text = trim((string) ($row['data'] ?? $row['text'] ?? ''));
                if ($text !== '') {
                    $lines[] = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, 180, 'UTF-8');
                }
            }
            return array_slice($lines, -6);
        } catch (\Throwable) {
            return [];
        }
    }
}

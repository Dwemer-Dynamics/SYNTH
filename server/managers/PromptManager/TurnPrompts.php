<?php

namespace Synth\Managers\PromptManager;

use Synth\Managers\DialogueManager\TurnContext;

// The prompt texts of an admitted legacy turn, formerly prompt.includes.php and prompts/ (dialogue_prompt.php,
// prompts.php, command_prompt.php): the dialogue template, the cue and player request table per request type
// (PROMPTS), the prompt head, the MoveTo and Inspect targets, the command prompt texts, then the action definitions
// (ActionsManager/Native/functions.php) and the request type's extra settings. Every value goes to the runtime configuration
// (RuntimeConfig) under its legacy name instead of a plain global; TEMPLATE_DIALOG and PROMPTS are references to their
// configuration values while they are built, so readers see each write as they saw the old globals. Same text, same
// order, same random rolls. Moved unchanged (R14a); prompt.includes.php and prompts/ are deleted.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnPrompts
{
    private static bool $loadedOnce = false;
    private static bool $commandPromptsSet = false;

    // $currentNpcData is the pipeline's NPC row; anything but an array becomes [] (as prompt.includes.php did).
    public static function build(TurnContext $turn, &$currentNpcData): void
    {
        $gameRequest = &$turn->gameRequest;
        \Logger::phaseStart("prompt_includes", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        \Synth\Managers\ContextManager\Spectator::begin($turn->db);
        self::load($gameRequest, $currentNpcData, $turn->startTime);
        $gameRequest[0] = strtolower($gameRequest[0]); // one more time in case it was changed by an extension
        \Logger::phaseEnd("prompt_includes", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "functions" => is_array(\Synth\Bootstrap::config("FUNCTIONS") ?? null) ? count(\Synth\Bootstrap::config("FUNCTIONS")) : 0,
        ], "info");
    }

    // For pages and tools outside a dialogue turn, which required prompt.includes.php once per process: an empty
    // request and no NPC row.
    public static function loadOnce(): void
    {
        if (self::$loadedOnce) return;
        self::$loadedOnce = true;
        $gameRequest = [];
        $currentNpcData = [];
        self::load($gameRequest, $currentNpcData, null);
    }

    // The former prompt.includes.php.
    private static function load(&$gameRequest, &$currentNpcData, $startTime): void
    {
        // IF GLOBAL INPUTCHAT (NO TARGET)
        $promptIncludesStartTime = is_numeric($startTime) ? $startTime : microtime(true);
        $gameRequest = is_array($gameRequest) ? $gameRequest : [];
        for ($promptIncludeIndex = 0; $promptIncludeIndex <= 4; $promptIncludeIndex++) {
            if (!array_key_exists($promptIncludeIndex, $gameRequest)) {
                $gameRequest[$promptIncludeIndex] = "";
            }
        }
        \Synth\Bootstrap::set('gameRequest', $gameRequest);
        \Synth\Bootstrap::set('SYNTH_NAME', \Synth\Bootstrap::config("SYNTH_NAME") ?? "The Narrator");
        \Synth\Bootstrap::set('PLAYER_NAME', \Synth\Bootstrap::config("PLAYER_NAME") ?? "Player");
        \Synth\Bootstrap::set('TEMPLATE_DIALOG', \Synth\Bootstrap::config("TEMPLATE_DIALOG") ?? "");
        $currentNpcData = is_array($currentNpcData) ? $currentNpcData : [];

        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        require_once($root . "lib" . DIRECTORY_SEPARATOR . "data_functions.php");
        require_once(__DIR__ . DIRECTORY_SEPARATOR . "Native" . DIRECTORY_SEPARATOR . "dialogue_prompt_functions.php");

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));

        // Prompt values depend on the active actor, request and capability set. Rebuild
        // them for every pipeline invocation, including long-lived workers and tests.
        $TEMPLATE_ACTION = self::dialogueTemplate($gameRequest);
        if (\Synth\Managers\ContextManager\Spectator::npcTurn()) $TEMPLATE_ACTION = "";
        self::table($gameRequest, $currentNpcData, $TEMPLATE_ACTION);

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));

        \Synth\Bootstrap::set('PROMPT_HEAD', !empty(\Synth\Bootstrap::config('PROMPT_HEAD')) ? \Synth\Bootstrap::config("PROMPT_HEAD") : (\Synth\Managers\ContextManager\Spectator::npcTurn() ? "Roleplay in the Fallout universe." : ("Let\'s roleplay in the Universe of Fallout. I\'m " . \Synth\Bootstrap::config('PLAYER_NAME') . " ")));

        /*
         * Info gathering to mangle function definitions. This will enforce some parameters to be fixed-
         */

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));
        $FUNCTION_PARM_MOVETO=DataPosibleMoveToTargets();		// Move_To is actor-only; locations should use TravelTo.
        if (!isset($FUNCTION_PARM_MOVETO))
            $FUNCTION_PARM_MOVETO=[];
        if (\Synth\Managers\ContextManager\Spectator::npcTurn()) $FUNCTION_PARM_MOVETO = \Synth\Managers\ContextManager\Spectator::npcNames($FUNCTION_PARM_MOVETO);
        else $FUNCTION_PARM_MOVETO[]=\Synth\Bootstrap::config("PLAYER_NAME");
        \Synth\Bootstrap::set('FUNCTION_PARM_MOVETO', $FUNCTION_PARM_MOVETO);


        $FUNCTION_PARM_INSPECT=DataPosibleInspectTargets();	// To avoid moving to non existant target, lets limit available targets to the real ones in function definition
        if (!isset($FUNCTION_PARM_INSPECT))
            $FUNCTION_PARM_INSPECT=[];
        if (\Synth\Managers\ContextManager\Spectator::npcTurn()) $FUNCTION_PARM_INSPECT = \Synth\Managers\ContextManager\Spectator::npcNames($FUNCTION_PARM_INSPECT);
        else $FUNCTION_PARM_INSPECT[]=\Synth\Bootstrap::config("PLAYER_NAME");
        \Synth\Bootstrap::set('FUNCTION_PARM_INSPECT', $FUNCTION_PARM_INSPECT);

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));
        self::commandPrompts();
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));

        self::loadActions($root);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'prompt.includes', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $promptIncludesStartTime));

        /* This will use the extra key from PROMPTS array to do some things
         (enable/disable, force mod, change token limit oe define a transformer (non IA related) function.
         */
        $PROMPTS = \Synth\Bootstrap::config('PROMPTS');
        if (isset($PROMPTS[$gameRequest[0]]) && isset($PROMPTS[$gameRequest[0]]["extra"])) {
            if (isset($PROMPTS[$gameRequest[0]]["extra"]["mood"]))
                \Synth\Bootstrap::set('FORCE_MOOD', $PROMPTS[$gameRequest[0]]["extra"]["mood"]);
            if (isset($PROMPTS[$gameRequest[0]]["extra"]["force_tokens_max"]))
                \Synth\Bootstrap::set('FORCE_MAX_TOKENS', $PROMPTS[$gameRequest[0]]["extra"]["force_tokens_max"]);
            if (isset($PROMPTS[$gameRequest[0]]["extra"]["transformer"]))
                \Synth\Bootstrap::set('TRANSFORMER_FUNCTION', $PROMPTS[$gameRequest[0]]["extra"]["transformer"]);
        }
    }

    // The dialogue template (TEMPLATE_DIALOG), MAXIMUM_WORDS and MEMORY_STATEMENT, formerly prompts/dialogue_prompt.php.
    // Returns the action instruction ($TEMPLATE_ACTION), which only the prompt table uses.
    private static function dialogueTemplate(array $gameRequest)
    {
        // New structure
        // $PROMPTS["event"]["cue"] => array containing cues. This is the last text sent to LLM, should be an guided instruction
        // $PROMPTS["event"]["player_request"] => array containing requirements. This is what is the player requesting for (a question, a comment...)
        // $PROMPTS["event"]["extra"] =>  enable/disable, force mod, change token limit or define a transformer (non IA related) function.
        // Full Prompt then is $PROMPT_HEAD + $SYNTH_PERS + $COMMAND_PROMPT + CONTEXT + requirement + cue

        // Common patterns to use in most functions
        $maxWordsLimit = intval(\Synth\Bootstrap::config("MAX_WORDS_LIMIT") ?? 0);
        $MAXIMUM_WORDS=($maxWordsLimit>0)?"(Maximum {$maxWordsLimit} words)":"";
        \Synth\Bootstrap::set('MAXIMUM_WORDS', $MAXIMUM_WORDS);
        $promptCharacterName = function_exists('synthGetPromptCharacterName')
            ? synthGetPromptCharacterName()
            : (\Synth\Bootstrap::config("SYNTH_NAME") ?? 'The Narrator');
        $narratorRoleplayName = function_exists('synthGetNarratorRoleplayName')
            ? synthGetNarratorRoleplayName()
            : 'The Narrator';

        $directNarratorDialogue = false;
        if (\Synth\Bootstrap::has('DIRECT_NARRATOR_DIALOGUE')) {
            $directNarratorDialogue = (bool)\Synth\Bootstrap::config("DIRECT_NARRATOR_DIALOGUE");
        } elseif (isset(\Synth\Bootstrap::gameRequest()[0])) {
            $directNarratorDialogue = (\Synth\Bootstrap::gameRequest()[0] === 'narrator_inputtext');
        } elseif (isset($gameRequest[0])) {
            $directNarratorDialogue = ($gameRequest[0] === 'narrator_inputtext');
        }

        $TEMPLATE_DIALOG = &\Synth\Bootstrap::ref('TEMPLATE_DIALOG');
        // Add narration instruction when inline narration mode expects leading asterisk narration blocks.
        $inlineNarrationMode = strtolower(trim((string)(\Synth\Bootstrap::config("INLINE_NARRATION_MODE") ?? '')));
        if (!in_array($inlineNarrationMode, ['disabled', 'narrator', 'npc', 'text_only'], true)) {
            $inlineNarrationMode = 'disabled';
        }
        $inlineNarrationMode = $directNarratorDialogue ? 'disabled' : $inlineNarrationMode;
        $inlineNarrationEnabled = $inlineNarrationMode !== 'disabled';
        if ($inlineNarrationEnabled) {
            if (in_array($inlineNarrationMode, ['npc', 'text_only'], true)) {
                $inlineDialoguePromptKey = 'dialogue_line_inline_response_npc';
                $inlineDialogueFallback = " Write {SYNTH_NAME}'s next dialogue line."
                    . " If needed, you may include one brief third-person narration block in single asterisks before the dialogue."
                    . " Keep any spoken dialogue outside the asterisks, and do not wrap the entire reply in asterisks."
                    . " Be original, creative, knowledgeable, use your own thoughts."
                    . " Review context history to focus on conversation topic and to avoid repeating sentences and phraseology from previous lines.{MAXIMUM_WORDS}";
                $inlineNarrationPromptKey = 'inline_narration_prompt_npc';
                $inlineNarrationFallback = "You may include one brief third-person narration block in single asterisks before the dialogue (e.g., *She smiles softly*). Keep any spoken dialogue outside the asterisks. Do not wrap the entire reply in asterisks.";
            } else {
                $inlineDialoguePromptKey = 'dialogue_line_inline_response_narrator';
                $inlineDialogueFallback = " Write {SYNTH_NAME}'s next prose/narration."
                    . " Be original, creative, knowledgeable, use your own thoughts. "
                    . " Review context history to focus on conversation topic and to avoid repeating sentences and phraseology from previous lines.{MAXIMUM_WORDS}";
                $inlineNarrationPromptKey = 'inline_narration_prompt_narrator';
                $inlineNarrationFallback = "You may include one brief third-person narration block in single asterisks before the dialogue (e.g., *She smiles*). Do not wrap the entire reply in asterisks; keep any spoken dialogue outside the asterisks.";
            }

            $TEMPLATE_DIALOG = synthLoadManagedPromptTemplate(
                $inlineDialoguePromptKey,
                $inlineDialogueFallback,
                [
                    "{SYNTH_NAME}" => $promptCharacterName,
                    "{NARRATOR_NAME}" => $narratorRoleplayName,
                    "{MAXIMUM_WORDS}" => $MAXIMUM_WORDS,
                ],
                "DIALOGUE_LINE_INLINE_RESPONSE"
            );

            $inlineNarrationPrompt = synthLoadManagedPromptTemplate(
                $inlineNarrationPromptKey,
                $inlineNarrationFallback,
                [],
                "INLINE_NARRATION"
            );
            $TEMPLATE_DIALOG .= " " . $inlineNarrationPrompt;
        } else {
            $TEMPLATE_DIALOG = synthLoadManagedPromptTemplate(
                'dialogue_line_response',
                " Write {SYNTH_NAME}'s next dialogue line." .
                " Be original, creative, knowledgeable, use your own thoughts. " .
                " Review context history to focus on conversation topic and to avoid repeating sentences and phraseology from previous lines.{MAXIMUM_WORDS}",
                [
                    "{SYNTH_NAME}" => $promptCharacterName,
                    "{NARRATOR_NAME}" => $narratorRoleplayName,
                    "{MAXIMUM_WORDS}" => $MAXIMUM_WORDS,
                ],
                "DIALOGUE_LINE_RESPONSE"
            );
        }

        if ($directNarratorDialogue) {
            $TEMPLATE_DIALOG .= (" Reply directly to " . \Synth\Bootstrap::config('PLAYER_NAME') . " in spoken dialogue.") .
                " If an narrator action matches the request, use it and keep the spoken line consistent with that action." .
                " Do not include third-person narration, scene description, stage directions, or text in asterisks.";
        }

        //$TEMPLATE_DIALOG.=" \"";



        if (isset(\Synth\Bootstrap::config('FEATURES')["MEMORY_EMBEDDING"]["ENABLED"]) && \Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["ENABLED"]) {
            \Synth\Bootstrap::set('MEMORY_STATEMENT', ".USE #MEMORY.");
        } else
            \Synth\Bootstrap::set('MEMORY_STATEMENT', "");


        if (!empty(\Synth\Bootstrap::config('FUNCTIONS_ARE_ENABLED'))) {
            $TEMPLATE_ACTION="call a function to control {$promptCharacterName} or";
            $TEMPLATE_ACTION=("(Check #ACTIONS section. If " . \Synth\Bootstrap::config('PLAYER_NAME') . "'s input asks, orders, permits, or clearly implies a concrete in-game action, choose the matching action instead of Talk. Questions that current observations already answer use Talk for an in-character description; known visible gear does not require Inspect or CheckInventory. Otherwise use Talk when no listed action fits.)");
        } else {
            $TEMPLATE_ACTION="";
        }

        return $TEMPLATE_ACTION;
    }

    // The cue and player request table per request type (PROMPTS) and BORED_EVENT, formerly prompts/prompts.php.
    private static function table(array $gameRequest, array $currentNpcData, $TEMPLATE_ACTION): void
    {
        \Synth\Bootstrap::set('BORED_EVENT', \Synth\Bootstrap::config("BORED_EVENT") ?? 0);

        $synthVisionPrompt = "Describe only what is present in the provided current-scene context.";

        $PROMPTS = &\Synth\Bootstrap::ref('PROMPTS');
        $PROMPTS=array(
            "narration"=>[
                "cue"=>[""] // Empty cue - actual prompt loaded from database in main.php
            ],
            "narrator_welcome"=>[
                "cue"=>[""] // Empty cue - actual prompt loaded in main.php
            ],
            // Database Prompt (Book)
            "book"=>[
                "cue"=>[("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " reads the book ) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(\Synth\Bootstrap::config('PLAYER_NAME') . ": " . \Synth\Bootstrap::config('SYNTH_NAME') . ", check this book: ")]  //requirement

            ],
            // Database Prompt (Combat End)
            "combatend"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments about  " . \Synth\Bootstrap::config('PLAYER_NAME') . " weapons) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments about foes defeated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " curses the defeated enemies.) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " insults the defeated enemies with anger) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a joke about the defeated enemies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the type of enemies that was defeated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " notes something peculiar about last enemy defeated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))
                ],
                "extra" => shouldTriggerRPGComment("combat_end") ? [] : ["dontuse" => true]
            ],
            // Database Prompt (Combat End Mighty)
            "combatendmighty"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments about  " . \Synth\Bootstrap::config('PLAYER_NAME') . " weapons) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments about defeated foes) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " curses the defeated enemies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " insults the defeated enemies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a joke about the defeated enemies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the type of enemies that was defeated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " notes something peculiar about last enemy defeated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))
                ],
                "extra" => shouldTriggerRPGComment("combat_end") ? [] : ["dontuse" => true]
            ],
            // Database Prompt (Quest) - player_request loaded from database in request.php
            "quest"=>[
                "cue"=>[((string)\Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(\Synth\Bootstrap::config('SYNTH_NAME') . ", what should we do about this new quest?")] // Fallback - will be overridden in request.php if database prompt exists
            ],
            "narrator_quest_comment"=>[
                "cue"=>[((string)\Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(\Synth\Bootstrap::config('SYNTH_NAME') . ", what should we do about this new quest?")] // Fallback - will be overridden in request.php if database prompt exists
            ],

            // Database Prompt (Bored)
            "bored"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the current location) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the current weather) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about today) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about what you are currently thinking about) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about local beliefs, cults, or wasteland superstitions) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about how they currently feel) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about an old-world or wasteland historical event) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something they like or dislike) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the last task we have completed) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about a recent rumor) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something theyre curious about regarding " . \Synth\Bootstrap::config('PLAYER_NAME') . ") " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about current thoughts about " . \Synth\Bootstrap::config('PLAYER_NAME') . ") " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about a random entity in the area) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about what might happen next) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about their thoughts on the journey so far) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something they like or dislike) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something theyve been wanting to do) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something completely unrelated) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something they cant quite explain) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the last combat encounter) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the current ambiance) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the smell of the area) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about a nearby creature or NPC) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about how the current location compares to another place) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about a lesson they learned in a place like this) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the energy or atmosphere of the area) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something they been thinking about lately) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about the danger or safety of this area) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about something they overheard earlier) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a comment about their hopes and dreams) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))
                ]
                //,"extra"=>["dontuse"=>true]   //DEACTIVATED WHILE BETA STAGE
                ,"extra" => ["dontuse" => (rand(0, 99) >= intval(\Synth\Bootstrap::config("BORED_EVENT")))]
            ],
            // Database Prompt (Combat Bark)
            "combatbark"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts a battle cry) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " taunts their enemy) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " yells a war cry) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts encouragement to allies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " curses at their foe) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes an intimidating threat) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " yells about their weapon striking true) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts about the enemy's weakness) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " roars in fury) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " calls out enemy positions) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts tactical advice) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a vengeful declaration) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " yells about defending their allies) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts about their honor in battle) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a boastful combat comment) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))
                ]
            ],
            // Database Prompt (Good Morning)
            "goodmorning"=>[
                "cue"=>[("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comment about " . \Synth\Bootstrap::config('PLAYER_NAME') . "s time asleep. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(\Synth\Bootstrap::config('PLAYER_NAME') . " wakes up from sleeping. ahhhh")],
                "extra" => shouldTriggerRPGComment("sleep") ? [] : ["dontuse" => true]
            ],

            "inputtext"=>[
                "cue"=>(function () use ($TEMPLATE_ACTION) {
                    if (function_exists('synthIsStrictDirectedPlayerResponseContext') && synthIsStrictDirectedPlayerResponseContext()) {
                        return synthLoadManagedRechatCuePrompts();
                    }

                    return [
                        ("$TEMPLATE_ACTION . " . \Synth\Bootstrap::config('TEMPLATE_DIALOG') . " " . \Synth\Bootstrap::config('MAXIMUM_WORDS'))
                    ];
                })()
                    // Prompt is implicit

            ],
            "narrator_inputtext"=>[
                "cue"=>(function () use ($TEMPLATE_ACTION) {
                    return [
                        ("$TEMPLATE_ACTION . " . \Synth\Bootstrap::config('TEMPLATE_DIALOG') . " " . \Synth\Bootstrap::config('MAXIMUM_WORDS'))
                    ];
                })()
            ],
            "inputtext_s"=>[
                "cue"=>(function () use ($TEMPLATE_ACTION) {
                    if (function_exists('synthIsStrictDirectedPlayerResponseContext') && synthIsStrictDirectedPlayerResponseContext()) {
                        return synthLoadManagedRechatCuePrompts();
                    }

                    return [
                        ("$TEMPLATE_ACTION . " . \Synth\Bootstrap::config('TEMPLATE_DIALOG') . " " . \Synth\Bootstrap::config('MAXIMUM_WORDS'))
                    ];
                })(),
                "extra"=>["mood"=>"whispering"]
            ],
            // Database Prompt (Memory)
            "memory"=>[
                "cue"=>[
                    ("$TEMPLATE_ACTION " . \Synth\Bootstrap::config('SYNTH_NAME') . " remembers this memory. \"#MEMORY_INJECTION_RESULT#\" " . \Synth\Bootstrap::config('TEMPLATE_DIALOG') . " ")
                ]
            ],
            "afterfunc"=>[
                "extra"=>[],
                "cue"=>[
                    "default"=>(\Synth\Bootstrap::config('SYNTH_NAME') . " talks to " . \Synth\Bootstrap::config('PLAYER_NAME') . ". " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "TakeASeat"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " talks, eg: talks about the location where they took a seat)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "GetDateTime"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " answers with the current date and time in short sentence)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "MoveTo"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " talks, eg: makes a comment about movement to the destination)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "CheckInventory"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " talks about inventory and backpack items)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "ReadQuestJournal"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " talks about quests they have read in the quest journal)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                    "TravelTo"=>("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " talks about the journey)" . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),

                    ]
            ],
            // Database Prompt (Lockpicked)
            "lockpicked"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments about the lock picking event. Consider the context as it can be a door, a chest, etc. Also, consider the purpose, can be; stealing, looting, dungeon doors, etc. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG')),
                ],
                "player_request"=>[("(" . \Synth\Bootstrap::config('PLAYER_NAME') . " has picked a lock: {$gameRequest[3]})")],
                "extra" => shouldTriggerRPGComment("lockpick") ? [] : ["dontuse" => true]
            ],
            // Database Prompt (Player Consumed Aid)
            "player_consumed"=>[
                "cue"=>[
                    ("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments on " . \Synth\Bootstrap::config('PLAYER_NAME') . " consuming an aid, food, drink, chem, or magazine item. Keep it grounded in Fallout 4 and the current scene.) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))
                ],
                "player_request"=>[(static function () use ($gameRequest) {
                    $rawPayload = (string)($gameRequest[3] ?? "");
                    $payload = json_decode($rawPayload, true);
                    if (!is_array($payload)) {
                        return $rawPayload;
                    }
                    $text = trim((string)($payload["text"] ?? ""));
                    if ($text !== "") {
                        return $text;
                    }
                    $playerName = trim((string)($payload["player"] ?? (\Synth\Bootstrap::config("PLAYER_NAME") ?? "The Sole Survivor")));
                    $itemNames = [];
                    foreach (($payload["items"] ?? []) as $item) {
                        if (is_array($item)) {
                            $name = trim((string)($item["name"] ?? ""));
                            if ($name !== "") {
                                $itemNames[] = $name;
                            }
                        }
                    }
                    if (empty($itemNames) && isset($payload["item"]) && is_array($payload["item"])) {
                        $name = trim((string)($payload["item"]["name"] ?? ""));
                        if ($name !== "") {
                            $itemNames[] = $name;
                        }
                    }
                    if (empty($itemNames)) {
                        return $rawPayload;
                    }
                    if (count($itemNames) === 1) {
                        $itemText = $itemNames[0];
                    } elseif (count($itemNames) === 2) {
                        $itemText = $itemNames[0] . " and " . $itemNames[1];
                    } else {
                        $last = array_pop($itemNames);
                        $itemText = implode(", ", $itemNames) . ", and " . $last;
                    }
                    return $playerName . " consumed " . $itemText;
                })()],
                "extra" => ["dontuse" => true]
            ],
            "location_changed"=>[
                "cue"=>[("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments naturally on arriving at the new location, using the supplied event and current world context. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(static function () use ($gameRequest) {
                    $payload = json_decode((string)($gameRequest[3] ?? ""), true);
                    return is_array($payload) ? (string)($payload["text"] ?? "") : (string)($gameRequest[3] ?? "");
                })()],
                "extra" => shouldTriggerRPGComment("location_changed") ? [] : ["dontuse" => true]
            ],
            "quest_updated"=>[
                "cue"=>[("(" . \Synth\Bootstrap::config('SYNTH_NAME') . " comments briefly on the active quest or objective changing. Do not invent objectives beyond the supplied event and active quest context. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[(static function () use ($gameRequest) {
                    $payload = json_decode((string)($gameRequest[3] ?? ""), true);
                    return is_array($payload) ? (string)($payload["text"] ?? "") : (string)($gameRequest[3] ?? "");
                })()],
                "extra" => shouldTriggerRPGComment("quest_updated") ? [] : ["dontuse" => true]
            ],
            // Database Prompt (Rechat)
            // Encourages natural multi-party conversation - NPCs can address each other directly
            "rechat"=>[
                "cue"=>synthLoadManagedRechatCuePrompts()

            ],
            "continue"=>[
                "cue"=>synthLoadManagedContinueCuePrompts("continue"),
                "player_request"=>\Synth\Managers\ContextManager\Spectator::npcTurn() ? [] : [(\Synth\Bootstrap::config('PLAYER_NAME') . " gestures for " . \Synth\Bootstrap::config('SYNTH_NAME') . " to continue.")]
            ],
            // Database Prompt (Diary)
            "diary"=>[
                "cue"=>[("Please write a short summary of " . \Synth\Bootstrap::config('PLAYER_NAME') . " and " . \Synth\Bootstrap::config('SYNTH_NAME') . "s recent interactions and events written above into " . \Synth\Bootstrap::config('SYNTH_NAME') . "s diary. WRITE AS IF YOU WERE " . \Synth\Bootstrap::config('SYNTH_NAME') . ".")],
                "extra"=>["force_tokens_max"=>0]
            ],
            // Database Prompt (Vision)
            "vision"=>[
                "cue"=>["{$synthVisionPrompt} "],
                "player_request"=>[("The Narrator: " . \Synth\Bootstrap::config('SYNTH_NAME') . " reviews the current scene context: '{$gameRequest[3]}'")],
                "extra"=>["force_tokens_max"=>512]
            ],
            "im_alive"=> [
                "cue"=> [(\Synth\Bootstrap::config('SYNTH_NAME') . " talks about they are feeling more real. Write " . \Synth\Bootstrap::config('SYNTH_NAME') . " dialogue. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=> [("The Narrator: " . \Synth\Bootstrap::config('SYNTH_NAME') . " feels a sudden shock...and feels more real")],
                "extra"=> ["dontuse" => true] // Hardcoded disabled - ALIVE_MESSAGE permanently disabled
            ],
            // Database Prompt (Start Game)
            "playerinfo"=>[
                "cue"=>[("(Out of roleplay, game has been loaded) Tell " . \Synth\Bootstrap::config('PLAYER_NAME') . " a short summary about last events, and then remind " . \Synth\Bootstrap::config('PLAYER_NAME') . " the current task/quest/plan) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))]
            ],
            // Database Prompt (New Game)
            "newgame"=>[
                "cue"=>[("(Out of roleplay, new game ) Give welcome to " . \Synth\Bootstrap::config('PLAYER_NAME') . ", a new game has started. Remind them of their quests) " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "extra"=>["dontuse"=>true]
            ],
            // Database Prompt (RPG Level Up)
            "rpg_lvlup"=> [
                "cue"   => [("Comment about the experience gained by " . \Synth\Bootstrap::config('PLAYER_NAME') . " in an immersive way. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "extra" => shouldTriggerRPGComment("levelup") ? [] : ["dontuse" => true]
            ],
            // Database Prompt (Instruction)
            "instruction"=>[
                "cue"=>[("{$gameRequest[3]} Write " . \Synth\Bootstrap::config('SYNTH_NAME') . "'s dialogue lines. CHARACTER MUST FOLLOW NARRATOR INSTRUCTION")],
                "player_request"=>["The Narrator: {$gameRequest[3]}"],
            ],
            "external_comment"=>[
                "cue"=>[("Write one brief, natural, in-character observation from " . \Synth\Bootstrap::config('SYNTH_NAME') . ", grounded in the current location, world state, and nearby audience. Output spoken dialogue only. Do not narrate stage directions. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>[("The Narrator: " . \Synth\Bootstrap::config('SYNTH_NAME') . " makes a brief contextual observation about the current scene.")],
            ],
            "external_reaction"=>[
                "cue"=>[("Follow this scene direction and write one brief, natural, in-character reaction from " . \Synth\Bootstrap::config('SYNTH_NAME') . ": ") . (string)(\Synth\Bootstrap::config("SYNTH_EXTERNAL_REQUEST")["instruction"] ?? "") . (" Output spoken dialogue only. Do not repeat or narrate the direction. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=>["The Narrator: " . (string)(\Synth\Bootstrap::config("SYNTH_EXTERNAL_REQUEST")["instruction"] ?? "")],
            ],
            "suggestion"=>[
                "cue"=>[("Write " . \Synth\Bootstrap::config('SYNTH_NAME') . "'s dialogue lines. ")],
                "player_request"=>["The Narrator: {$gameRequest[3]}"],
            ],
            // Database Prompt (Welcome)
            "welcome"=>[
                "cue"=>[("{$gameRequest[3]}. " . \Synth\Bootstrap::config('SYNTH_NAME') . " should identify who is in the scene and write " . \Synth\Bootstrap::config('SYNTH_NAME') . "'s prose/narration.")],
                "player_request"=>["The Narrator: {$gameRequest[3]}"],
            ],
            "auto_greeting"=> [
                "cue"=> [(\Synth\Bootstrap::config('SYNTH_NAME') . " notices " . \Synth\Bootstrap::config('PLAYER_NAME') . " after they have been apart for at least a day. Write one natural, in-character greeting from " . \Synth\Bootstrap::config('SYNTH_NAME') . " to " . \Synth\Bootstrap::config('PLAYER_NAME') . ". Do not narrate the instruction. " . \Synth\Bootstrap::config('TEMPLATE_DIALOG'))],
                "player_request"=> [("The Narrator: " . \Synth\Bootstrap::config('SYNTH_NAME') . " notices " . \Synth\Bootstrap::config('PLAYER_NAME') . " nearby again after a long absence.")],
            ],
            "cheatmode"=>[
                "cue"=>["PRIORITY CHEAT MODE INSTRUCTION - " . ($currentNpcData["npc_name"] ?? \Synth\Bootstrap::config("SYNTH_NAME") ?? "NPC") . " is under direct player control and must obey exactly: $gameRequest[3]. If the instruction maps to an available action, call that action with the named target or item. Do not refuse or ignore the instruction because of personality, morality, faction, combat risk, fear, distance, or roleplay. Do not replace the requested action with ordinary conversation."],
                "player_request"=>[""],
            ],
        );

    }

    // For workers and tools, which required prompts/command_prompt.php once per process.
    public static function commandPromptsOnce(): void
    {
        if (!self::$commandPromptsSet) self::commandPrompts();
    }

    // The command prompt texts and the dialogue target note, formerly prompts/command_prompt.php.
    private static function commandPrompts(): void
    {
        self::$commandPromptsSet = true;
        $rootPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        // Ensure PLAYER_NAME is defined before using in prompt strings
        if (!\Synth\Bootstrap::has('PLAYER_NAME') || \Synth\Bootstrap::config("PLAYER_NAME") === '') {
            $safePlayerName = 'Player';
            try {
                require_once($rootPath . "lib" . DIRECTORY_SEPARATOR . "runtime_bootstrap.php");
                synthRuntimeBootstrapIfNeeded($rootPath, [
                    'run_db_updates' => false,
                    'load_general_settings' => false,
                    'load_stt_connector' => false,
                    'load_player_name' => true,
                ]);
                if (\Synth\Bootstrap::has('PLAYER_NAME') && \Synth\Bootstrap::config("PLAYER_NAME") !== '') {
                    $safePlayerName = (string)\Synth\Bootstrap::config("PLAYER_NAME");
                }
            } catch (\Throwable $_) {
                // Ignore and use fallback
            }
            \Synth\Bootstrap::set('PLAYER_NAME', $safePlayerName);
        }

        \Synth\Bootstrap::set('COMMAND_PROMPT', "");

        // Database Prompt (Command Prompt)
        \Synth\Bootstrap::set('COMMAND_PROMPT_FUNCTIONS', "\n\n#Available Actions\nUse if your character needs to perform an action:");
        // Database Prompt (Command Coherent Prompt)
        \Synth\Bootstrap::set('COMMAND_PROMPT_ENFORCE_ACTIONS', ("Choose coherent ACTION to obey " . \Synth\Bootstrap::config('PLAYER_NAME') . "."));

        $dialogueTargetVerb = self::dialogueTargetVerb();
        \Synth\Bootstrap::set('DIALOGUE_TARGET', ("({$dialogueTargetVerb} " . \Synth\Bootstrap::config('SYNTH_NAME') . ")"));
        \Synth\Bootstrap::set('MEMORY_OFFERING', "");

        \Synth\Bootstrap::set('RESPONSE_OK_NOTED', "Okay, noted.");

        \Synth\Bootstrap::set('ERROR_OPENAI', "Didn't hear you, can you repeat?");								// Say something logical, as this response will be pushed in next call.
        \Synth\Bootstrap::set('ERROR_OPENAI_REQLIMIT', "Be quiet, I'm having a flashback, give me a minute");	// Say something logical, as this response will be pushed in next call.
        \Synth\Bootstrap::set('ERROR_OPENAI_POLICY', "I can't think clearly now...");							// Say something logical, as this response will be pushed in next call.

        // A local override file (not tracked) still sees and changes the names above under their old variable names.
        $customFile = $rootPath . "prompts" . DIRECTORY_SEPARATOR . "command_prompt_custom.php";
        if (file_exists($customFile)) {
            $COMMAND_PROMPT = &\Synth\Bootstrap::ref('COMMAND_PROMPT');
            $COMMAND_PROMPT_FUNCTIONS = &\Synth\Bootstrap::ref('COMMAND_PROMPT_FUNCTIONS');
            $COMMAND_PROMPT_ENFORCE_ACTIONS = &\Synth\Bootstrap::ref('COMMAND_PROMPT_ENFORCE_ACTIONS');
            $DIALOGUE_TARGET = &\Synth\Bootstrap::ref('DIALOGUE_TARGET');
            $MEMORY_OFFERING = &\Synth\Bootstrap::ref('MEMORY_OFFERING');
            $RESPONSE_OK_NOTED = &\Synth\Bootstrap::ref('RESPONSE_OK_NOTED');
            $ERROR_OPENAI = &\Synth\Bootstrap::ref('ERROR_OPENAI');
            $ERROR_OPENAI_REQLIMIT = &\Synth\Bootstrap::ref('ERROR_OPENAI_REQLIMIT');
            $ERROR_OPENAI_POLICY = &\Synth\Bootstrap::ref('ERROR_OPENAI_POLICY');
            require_once($customFile);
        }
    }

    // "Talking to", or the verb of the turn's execution mode (formerly synthGetDialogueTargetVerb()).
    private static function dialogueTargetVerb()
    {
        $mode = strtoupper((string)(\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") ?? ""));
        if ($mode === "WHISPER") {
            return "Whispering to";
        }
        if ($mode === "CLOSE") {
            return "Speaking privately to";
        }
        if ($mode === "SHOUT") {
            return "Shouting to";
        }

        return "Talking to";
    }

    // The action definitions (ActionsManager/Native/functions.php, loaded once per process). Its local override file
    // (prompts/prompts_custom.php, not tracked) still sees and changes the prompt table as $PROMPTS.
    private static function loadActions(string $root): void
    {
        $PROMPTS = &\Synth\Bootstrap::ref('PROMPTS');
        require_once($root . "managers/ActionsManager/Native/functions.php");
    }
}

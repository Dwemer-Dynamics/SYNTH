<?php

namespace Synth\Managers\PromptManager;

use Synth\Managers\DialogueManager\TurnContext;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;

// Builds the system prompt of an admitted legacy dialogue turn: the dynamic biography and middle-term memory, world and
// PipVision context, the JSON response state, nearby actors, audience, equipment, combat, actor and world state, the
// action list, paralinguistic tags, prompt injections, the latest diary, World Knowledge and private thoughts, then the
// formatted system message with the compact history. Moved unchanged from main_synth_pipeline.php (R07a); it still
// reads the profile's prompt settings through the legacy globals.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnPromptBuilder
{
    public static function build(TurnContext $turn, $compactHistoryBlock): TurnSystemPrompt
    {
        $gameRequest = &$turn->gameRequest;
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;

        // Use centralized function from data_functions.php
        \Logger::phaseStart("prompt_dynamic_context_build", [
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        $spectating = \Synth\Managers\ContextManager\Spectator::npcTurn();
        $dynamicBiography = buildDynamicBiography(\Synth\Bootstrap::snapshot());
        $worldPrompt = buildWorldPrompt($gameRequest[2] ?? 0);
        $rawWorldPayload = function_exists('synthLatestWorldContextPayload')
            ? (synthLatestWorldContextPayload() ?: [])
            : [];
        require_once($path . 'managers/VisualContext/Native/visual_context.php');

        $playerBioSection = "";
        try {
            $playerObj = new \Synth\Core\DbManager\Settings\Player();
            $playerBio = $spectating ? "" : ResolvePlayerBackstory($playerObj);
            $bioKnownByAll = filter_var((string)($playerObj->get('bio_known_by_all') ?? ''), FILTER_VALIDATE_BOOLEAN);
            $isNarrator = synth_protocol_response_is_narrator(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));

            if ($playerBio !== "" && ($bioKnownByAll || $isNarrator)) {
                $playerBioSection = ("\n\n<player_character>\n# Player Character: " . \Synth\Bootstrap::config('PLAYER_NAME') . "\n{$playerBio}\n</player_character>");
            }
        } catch (\Exception $e) {
            \Logger::debug("Could not load player bio for prompt: " . $e->getMessage());
        }


        if (!$spectating && \Synth\Bootstrap::has('PROFILE_PROMPT')) {
            $dynamicBiography.=("\n<group>\n#Part of a group\n" . \Synth\Bootstrap::config('PROFILE_PROMPT') . "\n</group>");
        }




        // Native narratives belong to the selected actor's saved history, not the mutable base profile.
        if (synth_npc_native_request()) {
            require_once $path.'managers/MemoryManager/Native/synth_middleterm.php';
            $nativeNarrative=synth_middleterm_visible(\Synth\Bootstrap::db(),strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            if ($nativeNarrative!==null) {
                $dynamicBiography.="\n<middle_term_memory>\n#Past events\n{$nativeNarrative['narrative']}\n</middle_term_memory>";
            }
        } elseif (!synth_protocol_response_is_narrator() && ($activeProfile = synthRuntimeGetActiveProfile()) !== null) {
            $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
            $currentNpcData=$npcMaster->getByMD5($activeProfile);
            // Only process if we got valid NPC data (not The Narrator)
            if ($currentNpcData && (synth_protocol_owned_response_role()==='npc' || $currentNpcData['npc_name']!=='The Narrator')) {
                $extended_data=$npcMaster->getExtendedData($currentNpcData);
                if (isset($extended_data["middle_term_memory"])&&is_array($extended_data["middle_term_memory"])) {
                    $middle_term_memory = end($extended_data["middle_term_memory"]);
                    $dynamicBiography.="\n<middle_term_memory>\n#Past events\n{$middle_term_memory}\n</middle_term_memory>";
                }
            }
        }

        // Narration-like requests should stay descriptive instead of drifting into
        // ordinary conversation turns.
        if ($gameRequest[0] === "vision") {
            \Synth\Bootstrap::set('COMMAND_PROMPT', "Respond with a current-scene explanation only. Focus on what is visibly present in the provided scene context. Use the Talk action.");
        } else if ($gameRequest[0] === "narration" || $gameRequest[0] === "narrator_welcome") {
            \Synth\Bootstrap::set('COMMAND_PROMPT', "Respond with atmospheric narration only. Use the Talk action.");
        }

        // Ensure actions and nearby sections are added to PROMPT_HEAD before building system prompt
        require_once($path."managers/MessageHandler/Native/json_response.php");
        require_once($path."managers/PromptManager/Native/prompt_composition.php");

        // JSON response validation and action schemas depend on the current request,
        // actor and negotiated capabilities. Rebuild them for every turn so long-lived
        // workers cannot reuse state from a previous speaker or capability set.
        // Reuse the early bounded decision; do not classify again on dialogue work,
        // connector retries, rechat, action-result followups or TTS work.
        if (function_exists('synthRefreshJsonResponseState')) {
            synthRefreshJsonResponseState();
        }

        if (
            $gameRequest[0] === "narrator_inputtext"
            && function_exists('synthEnsureNarratorJsonResponseState')
            && (
                !function_exists('synthNarratorJsonResponseNeedsRefresh')
                || synthNarratorJsonResponseNeedsRefresh()
            )
        ) {
            synthEnsureNarratorJsonResponseState('JSON_RESPONSE');
        }

        // Build nearby sections string and preserve keyed core blocks for anchor-based extension placement.
        $nearbyBase = "";
        $nearbyBaseSections = [];
        if (\Synth\Bootstrap::has('PROMPT_NEARBY_SECTIONS') && !empty(\Synth\Bootstrap::config('PROMPT_NEARBY_SECTIONS'))) {
            $nearbyBase = (string) \Synth\Bootstrap::config("PROMPT_NEARBY_SECTIONS");
            $rawNearbyMap = \Synth\Bootstrap::has('PROMPT_NEARBY_SECTION_MAP')
                ? \Synth\Bootstrap::config('PROMPT_NEARBY_SECTION_MAP')
                : null;
            if (is_array($rawNearbyMap) && implode('', $rawNearbyMap) === $nearbyBase) {
                $nearbyBaseSections = $rawNearbyMap;
            } else {
                $nearbyBaseSections = ['nearby_actors' => $nearbyBase];
            }
        }
        $nearbySections = "";
        $turnActorStates = is_array(\Synth\Bootstrap::config('SYNTH_TURN_ACTOR_STATES') ?? null)
            ? array_slice(\Synth\Bootstrap::config('SYNTH_TURN_ACTOR_STATES'), 0, 16)
            : [];
        $audienceSnapshot=synth_protocol_prompt_snapshot(\Synth\Bootstrap::db() ?? null);
        $equipmentActorStates = $audienceSnapshot !== null
            ? (is_array($audienceSnapshot['actor_states'] ?? null) ? $audienceSnapshot['actor_states'] : [])
            : $turnActorStates;
        if ($audienceSnapshot !== null) $turnActorStates = array_slice($equipmentActorStates, 0, 16);
        if ($spectating) {
            $turnActorStates = \Synth\Managers\ContextManager\Spectator::withoutPlayer($turnActorStates);
            $equipmentActorStates = \Synth\Managers\ContextManager\Spectator::withoutPlayer($equipmentActorStates);
        }
        // Prompt Sections > Observed Scene Sections. Left out here: the tag filter would leave their closing sentences behind.
        $observed = static fn (string $section): bool => synthPromptContextOptionEnabled('enabled_added_sections', $section);
        if ($audienceSnapshot!==null && $observed('nearby_audience_observation')) {
            $nearbySections.="\n\n<nearby_audience_observation>"
                .synth_protocol_audience_observation($audienceSnapshot)
                ."</nearby_audience_observation>\n"
                ."The audience lists only captured actors, not every actor in the world. Partial means some actors may be omitted; "
                ."unavailable means the collection was not observed. Complete applies only to this capture's discovery set. "
                ."An omitted actor is not evidence of departure, death or absence. Player and target state are separate observations.";
        }
        $playerIdentity = is_array(\Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY') ?? null)
            ? \Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY') : [];
        $targetIdentity = is_array(\Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY') ?? null)
            ? \Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY') : [];
        $equipmentPrompt = synth_protocol_equipment_prompt(
            $equipmentActorStates,
            $audienceSnapshot !== null
                ? (is_array($audienceSnapshot['player'] ?? null) ? $audienceSnapshot['player'] : [])
                : $playerIdentity,
            $targetIdentity,
            'synthLookupCapturedEquipmentDescription',
            [\Synth\Managers\LibraryManager\ItemInstanceDescriptions::class, 'forItem'],
            (string) $dynamicBiography
        );
        if ($equipmentPrompt === '' && $audienceSnapshot !== null) {
            $equipmentPrompt = "\n\n<current_observed_equipment unavailable=\"true\">"
                . "No unambiguous current equipment observation is available for the player or response speaker. "
                . "Their present gear is unknown; older dialogue descriptions cannot establish what they currently hold or wear."
                . "</current_observed_equipment>";
        }
        if (!$observed('current_observed_equipment')) $equipmentPrompt = '';
        $nearbySections .= $equipmentPrompt;
        // What the other people present visibly wear and wield (context.nearby_equipment.v1, off by default).
        if (function_exists('synthPromptContextOptionEnabled')
            && synthPromptContextOptionEnabled('enabled_appearance_subsections', 'nearby_equipment')) {
            $nearbySections .= synth_protocol_nearby_equipment_prompt($equipmentActorStates,
                $audienceSnapshot !== null
                    ? (is_array($audienceSnapshot['player'] ?? null) ? $audienceSnapshot['player'] : [])
                    : $playerIdentity,
                $targetIdentity);
        }
        require_once $path.'managers/CharacterManager/Native/synth_character_forms.php';
        if ($observed('character_form_context')) $nearbySections .= synth_character_form_prompt($equipmentActorStates,$targetIdentity);
        $nearbySections .= synth_protocol_current_combat_target_prompt($turnActorStates, $targetIdentity, $playerIdentity,
            synth_combat_contacts_supported(\Synth\Bootstrap::requestEvent()['json'] ?? []));
        $nearbySections .= synth_enemy_awareness_prompt(\Synth\Bootstrap::requestEvent()['json'] ?? [],$turnActorStates,$targetIdentity,$playerIdentity);
        // The player's live standing with the four major factions, NPC answers and the narrator alike (context.player_standing.v1).
        if (!$spectating) $nearbySections .= \Synth\Managers\ContextManager\PlayerStanding::promptSection($audienceSnapshot,
            trim(strval($playerIdentity['display_name'] ?? '')) ?: 'The player');
        // Live merchant vendor-chest stock & caps (context.merchant_stock.v1): shown to the merchant itself or attributed for the narrator.
        if (!$spectating) {
            $merchantResponder = synth_protocol_response_is_narrator(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''))
                ? null : $targetIdentity;
            $nearbySections .= \Synth\Managers\ContextManager\MerchantStock::promptSection($audienceSnapshot, $merchantResponder);
        }
        // Detailed player Power Armor telemetry (context.power_armor_detail.v1): emitted only while the player wears Power Armor.
        if (!$spectating) {
            $paPlayerName = trim(strval($playerIdentity['display_name'] ?? '')) ?: 'The player';
            $nearbySections .= \Synth\Managers\ContextManager\PowerArmorDetail::promptSection($audienceSnapshot, $paPlayerName);
            // Real Fallout 4 career Pip-Boy misc stats (context.player_stats.v1): concise milestone summary when non-zero.
            $nearbySections .= \Synth\Managers\ContextManager\PlayerCareerStats::promptSection($audienceSnapshot, $paPlayerName);
        }
        // What really happened to this NPC's recent actions (receipts and refusals), so it never claims one that did not.
        $nearbySections .= \Synth\Managers\ContextManager\NpcActionOutcomes::forCurrentRequest();
        // What the responding NPC can see from where it stands (game RPC actor.perception, flat only).
        $nearbySections .= \Synth\Managers\ContextManager\NpcPerception::forCurrentRequest(
            $targetIdentity, pending: $turn->pendingPerception);
        $turn->pendingPerception = null;
        // What everyone knows about the saved NPCs standing nearby (authored public profiles, ordinary NPC answers only).
        if ($observed('nearby_public_profiles')) $nearbySections .= \Synth\Managers\ContextManager\NearbyPublicProfiles::forCurrentRequest(
            $targetIdentity, $playerIdentity, $turnActorStates);
        // The quest steps the playthrough reached, for the narrator only.
        $nearbySections .= \Synth\Managers\QuestManager\QuestMilestones::narratorSection($playerIdentity);
        // The quest steps the responding companion witnessed, and its tracked quest while a teammate (off by default).
        $nearbySections .= \Synth\Managers\QuestManager\QuestMilestones::companionSection($targetIdentity, $playerIdentity);
        // Authored AI quests: the narrator sees each active quest's objective, an NPC the quests it knows (QuestManager).
        $nearbySections .= \Synth\Managers\QuestManager\AuthoredQuests::promptSection($playerIdentity, $targetIdentity);
        // Whom this NPC knows and the news that reached it in this playthrough (gameplay World Knowledge, NPCs only).
        $nearbySections .= \Synth\Managers\WorldKnowledgeManager\GameplayKnowledge::forLegacyTurn(
            is_array($audienceSnapshot) ? $audienceSnapshot : [], (string) ($turn->gameRequest[3] ?? ''));
        // Whether this NPC has barely talked with the player (First-Meeting Length, off at 0).
        $nearbySections .= \Synth\Managers\ContextManager\FirstMeeting::forCurrentRequest();
        // The responding NPC's own open tasks, daily routine and remembered places (NpcTaskManager, NPCs only).
        $nearbySections .= \Synth\Managers\NpcTaskManager\NpcRoutinePrompt::forCurrentRequest();
        // The responding NPC is drunk after enough drinks through Consume (CharacterManager DrunkState, NPC_DRUNK_ENABLED).
        $nearbySections .= \Synth\Managers\CharacterManager\DrunkState::forCurrentRequest();
        // What the responding NPC thought, wrote and sent on its own lately (Background Life, BglManager, NPCs only).
        $nearbySections .= \Synth\Managers\BglManager\BglLifePrompt::forCurrentRequest();
        // What the responding NPC feels toward the player (SentimentManager, NPCs only when SENTIMENTS_ENABLED is on).
        $nearbySections .= \Synth\Managers\SentimentManager\SentimentManager::promptBlockForCurrentTurn(\Synth\Bootstrap::db());
        if ($turnActorStates !== [] && $observed('nearby_actor_states')) {
            $promptActorStates = synth_protocol_prompt_actor_states(
                $turnActorStates,
                $playerIdentity,
                $targetIdentity,
                $turn->inventoryPromptText
            );
            $encodedActorStates = json_encode(
                $promptActorStates,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if (is_string($encodedActorStates)) {
                $nearbySections .= "\n\n<nearby_actor_states>\n"
                    . $encodedActorStates
                    . "\n</nearby_actor_states>\n"
                    . "Inventory rows are selected from this turn's captured state. Partial means items may be omitted; "
                    . "unavailable means inventory was not observed. An omitted item does not prove the actor lacks it. "
                    . "Counts apply to individual captured stacks; do not treat one stack as the total for all variants.";
            }
        }
        $turnWorldState = is_array(\Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE') ?? null)
            ? \Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE')
            : [];
        $effectiveWorldPayload = self::mergeWorldPayload(
            $rawWorldPayload,
            is_array($audienceSnapshot['world'] ?? null) ? $audienceSnapshot['world'] : [],
            $turnWorldState
        );
        $worldPrompt = self::enrichWorldPrompt($worldPrompt, $effectiveWorldPayload, $audienceSnapshot, $spectating);

        $visualContextPrompt = synthBuildVisualContextPrompt($effectiveWorldPayload);
        if ($visualContextPrompt === '') {
            $visualMaxChars = function_exists('synthGetGeneralSettingInt')
                ? max(200, min(synthGetGeneralSettingInt('VISUAL_CONTEXT_PROMPT_MAX_CHARS', 1800), 12000))
                : 1800;
            $speakerNameForLooks = trim(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            $playthroughForLooks = trim(strval($playerIdentity['playthrough_id'] ?? ($targetIdentity['playthrough_id'] ?? '')));
            $currentNpcRow = \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA');
            $speakerNpcIdForLooks = is_array($currentNpcRow) && isset($currentNpcRow['id']) && is_numeric($currentNpcRow['id'])
                ? (int) $currentNpcRow['id']
                : null;
            $looksFallback = \Synth\Managers\VisualContext\VisionLooks::promptSection(
                $effectiveWorldPayload,
                $speakerNameForLooks,
                $playthroughForLooks,
                $visualMaxChars,
                $speakerNpcIdForLooks,
                $targetIdentity !== [] ? $targetIdentity : null
            );
            if ($looksFallback !== '') {
                $visualContextPrompt = "<visual_context>{$looksFallback}\n</visual_context>";
            }
        }
        if ($turnWorldState !== [] && $observed('world_state')) {
            $encodedWorldState = json_encode(
                $turnWorldState,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if (is_string($encodedWorldState)) {
                $nearbySections .= "\n\n<world_state>\n"
                    . $encodedWorldState
                    . "\n</world_state>";
            }
        }
        $combatSection = function_exists('synth_build_combat_prompt_from_event')
            ? synth_build_combat_prompt_from_event(\Synth\Bootstrap::requestEvent() ?? [], $turnActorStates)
            : "";
        if ($combatSection !== "") {
            $combatSection = "\n\n" . $combatSection;
        }
        // GROUP_ORDER_WILLINGNESS: the addressed NPC hears each group member's public answer to the order.
        require_once $path . "managers/ActionsManager/CompanionOrders.php";
        $nearbySections .= \Synth\Managers\ActionsManager\CompanionOrders::groupAnswerSection(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
        // COMBAT_DECIDE_FIRST: the addressed NPC hears which combat action it decided to do.
        $nearbySections .= \Synth\Managers\ActionsManager\CombatDecideFirst::promptSection(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));

        // Build actions list string
        $actionsList = "";
        if (\Synth\Bootstrap::has('PROMPT_ACTIONS_LIST') && !empty(\Synth\Bootstrap::config('PROMPT_ACTIONS_LIST'))) {
            $actionsList = \Synth\Bootstrap::config("PROMPT_ACTIONS_LIST");
        }

        // Inject paralinguistic tags prompt if enabled (works for any TTS provider)
        $paralinguisticTagsPrompt = "";
        $ttsKey = '';
        if (\Synth\Bootstrap::has('TTSFUNCTION') && !empty(\Synth\Bootstrap::config('TTSFUNCTION'))) {
            // Map TTSFUNCTION to TTS array key
            $ttsMap = [
                'xtts-fastapi' => 'XTTSFASTAPI',
                'omnivoice' => 'OMNIVOICE',
                'chatterbox' => 'CHATTERBOX',
                'pockettts' => 'POCKETTTS',
                '11labs' => 'ELEVEN_LABS',
                'kokoro' => 'KOKORO',
                'piper-tts' => 'PIPERTTS',
                'cartesia' => 'CARTESIA',
                'inworld' => 'INWORLD'
            ];

            $ttsKey = $ttsMap[\Synth\Bootstrap::config("TTSFUNCTION")] ?? strtoupper(\Synth\Bootstrap::config("TTSFUNCTION"));

            $paralinguisticTagsPrompt = VoicePrompt::sounds($ttsKey);
        }
        $paralinguisticTagsPrompt .= VoicePrompt::language($ttsKey);

        // synthFormatPromptXmlSections, synthRemovePromptXmlBlock and synthApplyPromptContextOptionsToSystemPrompt are below.

        $promptInjectionContext = [
            "game_request" => $gameRequest,
            "synth_name" => function_exists('synthGetPromptCharacterName') ? synthGetPromptCharacterName() : (\Synth\Bootstrap::config("SYNTH_NAME") ?? ""),
            "narrator_name" => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
            "player_name" => $spectating ? "" : \Synth\Bootstrap::config("PLAYER_NAME") ?? "",
        ];
        $characterBottomInjections = function_exists('synthRenderPromptInjections')
            ? synthRenderPromptInjections("character_bottom", $promptInjectionContext)
            : "";
        $latestDiaryContext = function_exists('synthBuildLatestDiaryContextBlock')
            ? synthBuildLatestDiaryContextBlock(
                strval(\Synth\Bootstrap::config("SYNTH_NAME") ?? ''),
                is_array(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_PROFILE_DATA") ?? null)
                    ? \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_PROFILE_DATA")
                    : []
            )
            : "";
        $promptBottomInjections = function_exists('synthRenderPromptInjections')
            ? synthRenderPromptInjections("prompt_bottom", $promptInjectionContext)
            : "";

        $knowledgeSection = "";
        if (!empty(\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT'))) {
            $knowledgeSection = "\n\n<fallout_context>\n<knowledge>\n" . \Synth\Bootstrap::config("WORLDKNOWLEDGE_HINT") . "\n</knowledge>\n</fallout_context>";
        }

        // The speaking NPC's own earlier private thoughts (managers/PrivateThoughts): only its own, only on lines its history shows.
        $privateThoughtsBlock = "";
        try {
            $privateThoughtsBlock = \Synth\Managers\PrivateThoughts\PrivateThoughts::promptBlock();
        } catch (\Throwable $privateThoughtsError) {
            \Logger::error("[private-thoughts] prompt block skipped (" . get_class($privateThoughtsError) . ")");
        }
        if ($privateThoughtsBlock !== "") {
            $privateThoughtsBlock = "\n\n" . $privateThoughtsBlock;
        }
        // Notes the NPC editor told this NPC (managers/ContextManager/EditorNotes), remembered as things it learned.
        try {
            $privateThoughtsBlock .= \Synth\Managers\ContextManager\EditorNotes::promptBlock(\Synth\Bootstrap::db());
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $notesError) {
            \Logger::error("[editor-notes] prompt block skipped (" . get_class($notesError) . ")");
        }
        // What scripts and plugins say is true of this NPC and the player right now (managers/AutomationManager/PublicFacts).
        try {
            $privateThoughtsBlock .= \Synth\Managers\AutomationManager\PublicFacts::promptBlock();
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable $factsError) {
            \Logger::error("[automations] public facts skipped (" . get_class($factsError) . ")");
        }
        // An object NPC (NpcRegistration\ObjectNpcWire) is an item, not a body: static guidance stays in the stable prefix.
        $objectNpcGuidance = "";
        if (!empty((\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? [])['object_binding'] ?? null)) {
            $objectNpcGuidance = "\n\nYou are an object, not a person or a creature. You cannot move, walk, follow, fight, pick anything up or "
                . "use items; you can only hear what is said near you and speak.";
        }

        // Split volatile per-turn <activity> and <condition> blocks out of the static character biography
        // so messages[0] stays an invariant cacheable prefix across turns (CHIM 4 2-system-message parity).
        [$staticBiography, $volatileCharacterBlocks] = self::extractVolatileCharacterBlocks((string) $dynamicBiography);

        // Enrich volatile live scene state from v2 actor_states (posture, furniture, sneaking, weapon drawn,
        // Power Armor, combat, health/radiation/crippled limbs) without touching messages[0] static prefix.
        $sceneObservationBlock = '';
        if ($turnActorStates !== [] && function_exists('synthBuildLiveSceneObservation')) {
            $isNarratorTurn = function_exists('synth_protocol_response_is_narrator')
                && synth_protocol_response_is_narrator(strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            $liveScene = synthBuildLiveSceneObservation(
                $turnActorStates,
                $playerIdentity,
                $targetIdentity,
                $spectating,
                $isNarratorTurn
            );
            $allowActivity = !function_exists('synthPromptContextSectionEnabled')
                || synthPromptContextSectionEnabled('enabled_appearance_subsections', 'current_activity');
            $allowCondition = !function_exists('synthPromptContextSectionEnabled')
                || synthPromptContextSectionEnabled('enabled_appearance_subsections', 'current_condition');
            if ($allowActivity && $liveScene['speaker_activity'] !== '' && !str_contains($volatileCharacterBlocks, '<activity>')) {
                $volatileCharacterBlocks .= "\n\n<activity>\n#Activity\n"
                    . htmlspecialchars($liveScene['speaker_activity'], ENT_QUOTES | ENT_XML1, 'UTF-8')
                    . "\n</activity>";
            }
            if ($allowCondition && $liveScene['speaker_condition'] !== [] && !str_contains($volatileCharacterBlocks, '<condition>')) {
                $volatileCharacterBlocks .= "\n\n<condition>\n#Condition\n"
                    . htmlspecialchars(implode("\n", $liveScene['speaker_condition']), ENT_QUOTES | ENT_XML1, 'UTF-8')
                    . "\n</condition>";
            }
            $sceneObservationBlock = $liveScene['scene_observation'];
        }

        $placeholders = [
            "{PLAYER_NAME}" => $spectating ? "" : "{PLAYER_NAME}",
            "#PLAYER_NAME#" => $spectating ? "" : \Synth\Bootstrap::config("PLAYER_NAME"),
            "#SYNTH_NAME#" => function_exists('synthGetPromptCharacterName') ? synthGetPromptCharacterName() : \Synth\Bootstrap::config("SYNTH_NAME"),
            "#NARRATOR_NAME#" => function_exists('synthGetNarratorRoleplayName') ? synthGetNarratorRoleplayName() : 'The Narrator',
        ];

        // Inventory is observed with nearby actors. Keep its profile slot even when empty.
        $rawProfile = [
            'roleplay_instructions' => "<roleplay_instructions>\n" . \Synth\Bootstrap::config("PROMPT_HEAD") . "\n</roleplay_instructions>",
            'inventory' => '',
            'character' => "\n\n<character>\n" . \Synth\Bootstrap::config("SYNTH_PERS") . $staticBiography . $latestDiaryContext . $objectNpcGuidance . $characterBottomInjections . "\n</character>",
            'paralinguistic_tags' => $paralinguisticTagsPrompt . "\n",
        ];

        $rechatVolatileNotes = trim(strval(\Synth\Bootstrap::config('SYNTH_RECHAT_VOLATILE_NOTES') ?? ''));
        $rechatNotesBlock = $rechatVolatileNotes !== '' ? "\n\n" . $rechatVolatileNotes : '';

        // Post-history role: system message: ALL VOLATILE LIVE CONTEXT (clock/world, dynamic activity/condition,
        // live scene observation, private thoughts, visual context, knowledge, general instructions, actions, combat, nearby/equipment/states).
        // Empty slots still define insertion points. Memories and rumors have no separate live block in SYNTH.
        $rawVolatileSections = [
            'volatile_character' => $volatileCharacterBlocks . $privateThoughtsBlock,
            'world' => $worldPrompt,
            'scene_observation' => $sceneObservationBlock !== '' ? "\n\n" . $sceneObservationBlock : '',
            'visual_context' => $visualContextPrompt !== '' ? "\n\n" . $visualContextPrompt : '',
            'knowledge' => $knowledgeSection,
            'memories' => '',
            'rumors' => '',
            'general_instructions' => "\n\n<general_instructions>\n" . \Synth\Bootstrap::config("COMMAND_PROMPT") . $rechatNotesBlock . "\n</general_instructions>",
            'available_actions_list' => $actionsList,
            'combat' => $combatSection,
            'nearby_actors' => $nearbyBaseSections['nearby_actors'] ?? '',
            'group_descriptions' => $nearbyBaseSections['group_descriptions'] ?? '',
            'nearby_creatures' => '',
            'nearby_items' => $nearbyBaseSections['nearby_items'] ?? '',
            'adventuring_party' => $nearbyBaseSections['adventuring_party'] ?? '',
            'points_of_interest' => $nearbyBaseSections['points_of_interest'] ?? '',
            'scene_notes' => $nearbyBaseSections['scene_notes'] ?? '',
            'actors_nearby' => $nearbyBaseSections['actors_nearby'] ?? '',
            'nearby_observations' => $nearbySections,
            'plugin_injections' => $promptBottomInjections,
        ];
        $nearbySections = $nearbyBase . $nearbySections;

        $promptCompositionSections = [
            'roleplay_instructions' => \Synth\Bootstrap::config('PROMPT_HEAD') ?? '',
            'character' => (\Synth\Bootstrap::config('SYNTH_PERS') ?? '') . ($staticBiography ?? '') . ($latestDiaryContext ?? '') . ($objectNpcGuidance ?? '') . ($characterBottomInjections ?? ''),
            'volatile_character' => ($volatileCharacterBlocks ?? '') . ($privateThoughtsBlock ?? ''),
            'world' => $worldPrompt ?? '',
            'scene_observation' => $sceneObservationBlock,
            'visual_context' => $visualContextPrompt ?? '',
            'knowledge' => $knowledgeSection ?? '',
            'general_instructions' => \Synth\Bootstrap::config('COMMAND_PROMPT') ?? '',
            'actions' => $actionsList ?? '',
            'combat' => $combatSection ?? '',
            'nearby_actors' => $nearbySections ?? '',
            'plugin_injections' => $promptBottomInjections ?? '',
            'paralinguistic_tags' => $paralinguisticTagsPrompt ?? '',
        ];

        $stableSystemPrompt = self::synthApplyPromptContextOptionsToSystemPrompt(
            self::synthFormatPromptXmlSections(strtr(implode('', $rawProfile), $placeholders))
        );
        // Keep the original single formatting pass and whitespace when no extension needs the keys.
        require_once dirname(__DIR__) . '/ExtensionManager/ExtensionManager.php';
        $keyed = ExtensionManager::wants(Hooks::DIALOGUE_CONTEXT_SECTIONS);
        if (!$keyed) {
            $rawVolatileSections = ['_volatile' => implode('', $rawVolatileSections) . "\n"];
        }
        $volatileXmlSections = [];
        foreach ($rawVolatileSections as $sectionKey => $rawSection) {
            if (!is_string($rawSection) || trim($rawSection) === '') {
                continue;
            }
            $formattedXml = self::synthApplyPromptContextOptionsToSystemPrompt(
                self::synthFormatPromptXmlSections(strtr($rawSection, $placeholders))
            );
            $trimmedXml = trim((string) $formattedXml);
            if ($trimmedXml !== '') {
                $volatileXmlSections[$sectionKey] = $trimmedXml;
            }
        }
        $volatileSystemPromptXml = $volatileXmlSections === []
            ? ''
            : implode("\n\n", $volatileXmlSections) . "\n";

        // Resolve_Task may close only the numbered task list that survived composition into this prompt.
        \Synth\Managers\NpcTaskManager\NpcTaskActions::confirmOffer($volatileSystemPromptXml);
        $promptHeadMarkdownEnabled = filter_var(\Synth\Bootstrap::config('PROMPT_HEAD_MARKDOWN_ENABLED') ?? true, FILTER_VALIDATE_BOOLEAN);
        $stableSystemPrompt = synthFormatPromptHeadSection($stableSystemPrompt, $promptHeadMarkdownEnabled);
        $volatileSections = array_fill_keys(array_keys($rawVolatileSections), '');
        foreach ($volatileXmlSections as $sectionKey => $xmlSection) {
            $formattedSection = trim(synthFormatPromptHeadSection($xmlSection . "\n", $promptHeadMarkdownEnabled));
            if ($formattedSection !== '') {
                $volatileSections[$sectionKey] = $formattedSection;
            }
        }
        $volatileSystemPrompt = TurnSystemPrompt::joinSections($volatileSections);

        $head = [['role' => 'system', 'content' => $stableSystemPrompt]];
        $compactHistoryMessage = null;
        $trimmedCompactHistory = trim((string) $compactHistoryBlock);
        if ($trimmedCompactHistory !== '') {
            $formattedCompactHistory = $promptHeadMarkdownEnabled
                ? "# Conversation History\n\n" . preg_replace('/^# /m', '- ', $trimmedCompactHistory)
                : $trimmedCompactHistory;
            $compactHistoryMessage = ['role' => 'user', 'content' => $formattedCompactHistory];
        }
        \Logger::phaseEnd("prompt_dynamic_context_build", [
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "system_chars" => strlen((string) $stableSystemPrompt),
            "volatile_system_chars" => strlen((string) $volatileSystemPrompt),
            "nearby_chars" => strlen((string) $nearbySections),
            "actions_chars" => strlen((string) $actionsList),
        ], "info");

        if (!empty(\Synth\Bootstrap::config('WORLDKNOWLEDGE_HINT'))) {
            //avoid reinjecting command prompt that we have already appended
            \Synth\Bootstrap::set('COMMAND_PROMPT', "");
        } else {
            //avoid reinjecting command prompt that we have already appended
            \Synth\Bootstrap::set('COMMAND_PROMPT', "");
        }

        $built = new TurnSystemPrompt();
        if ($keyed) {
            foreach ($rawProfile as $key => $raw) {
                $xml = self::synthApplyPromptContextOptionsToSystemPrompt(
                    self::synthFormatPromptXmlSections(strtr($raw, $placeholders))
                );
                $built->profileSections[$key] = trim(synthFormatPromptHeadSection($xml, $promptHeadMarkdownEnabled));
            }
            $built->compactHistoryEnabled = synthShouldCompactNpcContextHistory(\Synth\Bootstrap::config('SYNTH_NAME') ?? '');
        }
        $built->head = $head;
        $built->volatileSystemPrompt = trim((string) $volatileSystemPrompt) !== '' ? $volatileSystemPrompt : '';
        $built->volatileSections = $volatileSections;
        $built->markdownEnabled = $promptHeadMarkdownEnabled;
        $built->compactHistoryMessage = $compactHistoryMessage;
        $built->promptCompositionSections = $promptCompositionSections;
        $built->turnActorStates = $turnActorStates;
        $built->equipmentActorStates = $equipmentActorStates;
        $built->equipmentPrompt = $equipmentPrompt;
        $built->playerIdentity = $playerIdentity;
        $built->targetIdentity = $targetIdentity;
        return $built;
    }

    /**
     * Extracts volatile per-turn blocks (<activity>, <condition>) from $dynamicBiography so the
     * stable system prefix stays identical across consecutive turns when live state changes.
     *
     * @return array{0: string, 1: string} [staticBiography, volatileBlocks]
     */
    public static function extractVolatileCharacterBlocks(string $dynamicBiography): array
    {
        $volatile = [];
        $static = preg_replace_callback(
            '/\n*<(activity|condition)>\s*.*?\s*<\/\1>\n*/s',
            static function (array $match) use (&$volatile): string {
                $trimmed = trim($match[0]);
                if ($trimmed !== '') {
                    $volatile[] = $trimmed;
                }
                return "\n";
            },
            $dynamicBiography
        );
        return [
            is_string($static) ? $static : $dynamicBiography,
            $volatile === [] ? '' : "\n\n" . implode("\n\n", $volatile),
        ];
    }

    /**
     * Merges live world fields from primary world payload, audience snapshot world and turn world state,
     * keeping the first non-empty value for each key so location/cell/interior/weather are always available.
     *
     * @param array<string, mixed> $primary
     * @param array<string, mixed> $snapshotWorld
     * @param array<string, mixed> $turnWorld
     * @return array<string, mixed>
     */
    public static function mergeWorldPayload(array $primary, array $snapshotWorld, array $turnWorld): array
    {
        $merged = $primary;
        foreach ([$snapshotWorld, $turnWorld] as $source) {
            foreach ($source as $key => $value) {
                if (!array_key_exists($key, $merged) || $merged[$key] === '' || $merged[$key] === null) {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * Enriches the <world> block with live Fallout 4 setting details (indoors/outdoors, human-readable cell/sub-area,
     * settlement context) without duplicating any tag already present or touching the static messages[0] prefix.
     *
     * @param array<string, mixed> $worldPayload
     * @param array<string, mixed>|null $audienceSnapshot
     */
    public static function enrichWorldPrompt(
        string $worldPrompt,
        array $worldPayload,
        ?array $audienceSnapshot = null,
        bool $spectating = false
    ): string {
        $prompt = (string) $worldPrompt;
        if (trim($prompt) === '' && $worldPayload !== []) {
            $prompt = \Synth\Managers\WorldManager\WorldManager::fromPayload($worldPayload)->promptBlock();
        }
        if ($spectating && str_contains($prompt, '<settlement>')) {
            $prompt = preg_replace('/^[ \t]*<settlement>.*?<\/settlement>[ \t]*\r?\n?/ms', '', $prompt) ?? $prompt;
        }

        $detailEnabled = static function (string $key): bool {
            return !function_exists('synthPromptContextOptionEnabled')
                || synthPromptContextOptionEnabled('enabled_world_details', $key);
        };

        $additions = [];
        if ($detailEnabled('interior')
            && is_bool($worldPayload['interior'] ?? null)
            && !str_contains($prompt, '<interior>')
            && !str_contains($prompt, '<setting>')) {
            $additions['setting'] = $worldPayload['interior'] ? 'indoors' : 'outdoors';
        }

        if ($detailEnabled('location')
            && !str_contains($prompt, '<area>')
            && !str_contains($prompt, '<cell>')) {
            $area = self::humanReadableAreaName($worldPayload);
            if ($area !== '') {
                $additions['area'] = $area;
            }
        }

        if (!$spectating
            && $detailEnabled('location')
            && !str_contains($prompt, '<settlement>')
            && is_array($audienceSnapshot)) {
            $settlement = \Synth\Managers\WorldManager\SettlementContext::promptLine($audienceSnapshot);
            if ($settlement !== '') {
                $additions['settlement'] = $settlement;
            }
        }

        if ($additions === []) {
            return $prompt;
        }

        $extraLines = [];
        foreach ($additions as $tag => $value) {
            $extraLines[] = '  <' . $tag . '>' . htmlspecialchars(trim($value), ENT_QUOTES | ENT_XML1, 'UTF-8') . '</' . $tag . '>';
        }
        $extraBlock = implode("\n", $extraLines);

        $closePos = strpos($prompt, '</world>');
        if ($closePos !== false) {
            return substr_replace($prompt, $extraBlock . "\n</world>", $closePos, 8);
        }

        return "\n\n<world>\n" . $extraBlock . "\n</world>";
    }

    /**
     * Extracts a clean human-readable sub-area/cell label when it adds information beyond location and worldspace,
     * skipping internal Fallout 4 cell EditorIDs (e.g. Wilderness, SanctuaryExt02).
     *
     * @param array<string, mixed> $worldPayload
     */
    private static function humanReadableAreaName(array $worldPayload): string
    {
        $location = trim((string) ($worldPayload['location'] ?? ''));
        $worldspace = trim((string) ($worldPayload['worldspace'] ?? ''));
        $cell = trim((string) ($worldPayload['cell'] ?? ''));
        if ($cell !== ''
            && !\Synth\Managers\WorldManager\WorldManager::isUnknown($cell)
            && strcasecmp($cell, $location) !== 0
            && strcasecmp($cell, $worldspace) !== 0
            && strcasecmp($cell, 'Wilderness') !== 0
            && !self::looksLikeInternalCellId($cell)) {
            return mb_substr($cell, 0, 120, 'UTF-8');
        }

        $ancestry = $worldPayload['location_ancestry']['chain'] ?? null;
        if (is_array($ancestry)) {
            foreach (array_slice($ancestry, 1, 3) as $entry) {
                $parent = is_array($entry) ? trim((string) ($entry['display_name'] ?? '')) : '';
                if ($parent !== ''
                    && !\Synth\Managers\WorldManager\WorldManager::isUnknown($parent)
                    && strcasecmp($parent, $location) !== 0
                    && strcasecmp($parent, $worldspace) !== 0) {
                    return mb_substr($parent, 0, 120, 'UTF-8');
                }
            }
        }

        return '';
    }

    /** True for single-token Fallout 4 EditorIDs like SanctuaryExt02 or CommonwealthExt. */
    private static function looksLikeInternalCellId(string $cell): bool
    {
        if (str_contains($cell, ' ')) {
            return false;
        }
        if (str_contains($cell, '_')) {
            return true;
        }

        return preg_match('/(?:Ext|Int|Cell|World)[0-9]*$/i', $cell) === 1
            || preg_match('/[a-z][A-Z]|[A-Za-z][0-9]{2,}$/', $cell) === 1;
    }

    // The system prompt's XML sections and prompt context options (formerly processor/misc.php).
    private static function synthFormatPromptXmlSections($content)
    {
        $content = str_replace(["\r\n", "\r"], "\n", (string) $content);
        $content = preg_replace("/[ \t]+\n/", "\n", $content);

        $lines = explode("\n", $content);
        $formatted = [];
        $lineCount = count($lines);

        for ($i = 0; $i < $lineCount; $i++) {
            $line = rtrim($lines[$i]);
            $trimmed = trim($line);

            if ($trimmed === '') {
                if (!empty($formatted) && trim(end($formatted)) !== '') {
                    $formatted[] = '';
                }
                continue;
            }

            $isBlockOpenTag = preg_match('/^<([A-Za-z0-9_]+)>$/', $trimmed) === 1;
            $isBlockCloseTag = preg_match('/^<\/([A-Za-z0-9_]+)>$/', $trimmed) === 1;

            if ($isBlockOpenTag && !empty($formatted) && trim(end($formatted)) !== '') {
                $formatted[] = '';
            }

            $formatted[] = $line;

            if ($isBlockCloseTag) {
                $nextNonEmpty = '';
                for ($j = $i + 1; $j < $lineCount; $j++) {
                    $candidate = trim(rtrim($lines[$j]));
                    if ($candidate !== '') {
                        $nextNonEmpty = $candidate;
                        break;
                    }
                }

                if ($nextNonEmpty !== '' && trim(end($formatted)) !== '') {
                    $formatted[] = '';
                }
            }
        }

        while (!empty($formatted) && trim($formatted[0]) === '') {
            array_shift($formatted);
        }
        while (!empty($formatted) && trim(end($formatted)) === '') {
            array_pop($formatted);
        }

        $content = implode("\n", $formatted);
        $content = preg_replace("/\n{3,}/", "\n\n", $content);

        return $content . "\n";
    }

    private static function synthRemovePromptXmlBlock($content, string $tag)
    {
        $tagPattern = preg_quote($tag, '/');
        return preg_replace('/\n*<' . $tagPattern . '>\s*.*?\s*<\/' . $tagPattern . '>\n*/s', "\n", (string) $content);
    }

    private static function synthApplyPromptContextOptionsToSystemPrompt($content)
    {
        if (!function_exists('synthGetPromptContextOptions') || !function_exists('synthGetPromptContextOptionCatalog')) {
            return self::synthFormatPromptXmlSections($content);
        }

        $options = synthGetPromptContextOptions();
        $catalog = synthGetPromptContextOptionCatalog();

        foreach ($catalog as $bucket => $bucketOptions) {
            $enabledTags = $options[$bucket] ?? array_keys($bucketOptions ?? []);
            foreach (array_keys($bucketOptions ?? []) as $tag) {
                if (!in_array($tag, $enabledTags, true)) {
                    $content = self::synthRemovePromptXmlBlock($content, $tag);
                }
            }
        }

        if (!preg_match('/<character>\s*<\/character>/s', $content)) {
            $content = preg_replace('/\n{3,}/', "\n\n", $content);
        }

        if (!preg_match('/<general_instructions>\s*<\/general_instructions>/s', $content)) {
            $content = preg_replace('/\n{3,}/', "\n\n", $content);
        }

        return self::synthFormatPromptXmlSections($content);
    }
}

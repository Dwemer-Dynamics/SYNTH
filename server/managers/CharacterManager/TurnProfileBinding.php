<?php

namespace Synth\Managers\CharacterManager;

use Synth\Managers\DialogueManager\TurnContext;

// Binds an admitted legacy dialogue turn to the active runtime profile before the profile is loaded: game events
// (bored, auto_greeting, level-up, combat, ...) to their named NPC, player input and external speech to the addressed
// NPC (created or updated from the turn's actor state), and a bored event to The Narrator by the narrator's
// bored_chance roll. Moved unchanged from main_synth_pipeline.php (R07a).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnProfileBinding
{
    public static function bind(TurnContext $turn): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        if (!\Synth\Bootstrap::has('NARRATOR_BORED_EVENT_ACTIVE')) {
            \Synth\Bootstrap::set('NARRATOR_BORED_EVENT_ACTIVE', false);
        }

        if (in_array(($gameRequest[0] ?? ''), ['bored', 'auto_greeting'], true) && synthRuntimeGetActiveProfile() === null) {
            $boredTarget = function_exists('synth_extract_conversation_target')
                ? synth_extract_conversation_target((string)($gameRequest[3] ?? ""))
                : "";

            if ($boredTarget !== "" &&
                strcasecmp($boredTarget, "The Narrator") !== 0) {
                $boredNpcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
                $boredNpcData = $boredNpcMaster->getByName($boredTarget);
                if (is_array($boredNpcData) && !empty($boredNpcData["md5"])) {
                    synthRuntimeSetActiveProfile($boredNpcData["md5"]);
                    \Logger::info("[GAME_EVENT_PROFILE] Bound {$gameRequest[0]} event to NPC profile {$boredTarget}");
                } else {
                    \Logger::warn("[GAME_EVENT_PROFILE] Could not bind {$gameRequest[0]} event to NPC profile {$boredTarget}");
                }
            }
        }

        if (in_array(($gameRequest[0] ?? ''), ['rpg_lvlup', 'combatend', 'combatendmighty', 'combatbark', 'lockpicked', 'goodmorning', 'player_consumed', 'location_changed', 'quest_updated', 'world_reaction', 'party_changed', 'overheard_reaction'], true) && synthRuntimeGetActiveProfile() === null) {
            $rpgTarget = function_exists('synth_extract_conversation_target')
                ? synth_extract_conversation_target((string)($gameRequest[3] ?? ""))
                : "";

            if ($rpgTarget !== "" &&
                strcasecmp($rpgTarget, "The Narrator") !== 0) {
                $rpgNpcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
                $rpgNpcData = $rpgNpcMaster->getByName($rpgTarget);
                if (is_array($rpgNpcData) && !empty($rpgNpcData["md5"])) {
                    synthRuntimeSetActiveProfile($rpgNpcData["md5"]);
                    \Logger::info("[GAME_EVENT_PROFILE] Bound {$gameRequest[0]} event to NPC profile {$rpgTarget}");
                } else {
                    \Logger::warn("[GAME_EVENT_PROFILE] Could not bind {$gameRequest[0]} event to NPC profile {$rpgTarget}");
                }
            }
        }

        $inputRequestType = $gameRequest[0] ?? '';
        if (in_array($inputRequestType, ["inputtext", "inputtext_s", "cheatmode", "vision", "external_comment", "external_reaction"], true)
            || ($inputRequestType==='funcret' && synth_npc_native_request())) {
            \Logger::phaseStart("input_profile_bind", [
                "type" => $inputRequestType,
            ]);
            $inputTarget = ($gameRequest[0] ?? '') === "cheatmode"
                ? trim((string)(\Synth\Bootstrap::config("SYNTH_CHEATMODE_TARGET") ?? ""))
                : "";
            if ($inputTarget === "") {
                $inputTarget = trim((string)(\Synth\Bootstrap::config("SYNTH_INPUT_TARGET") ?? ""));
            }
            if ($inputTarget === "") {
                $inputTarget = function_exists('synth_extract_conversation_target')
                    ? synth_extract_conversation_target((string)($gameRequest[3] ?? ""))
                    : "";
            }

            if ($inputTarget !== "" &&
                strcasecmp($inputTarget, "The Narrator") !== 0) {
                $inputProfileFields = function_exists('synth_extract_npc_profile_fields')
                    ? synth_extract_npc_profile_fields((string)($gameRequest[3] ?? ""))
                    : [];
                if (empty($inputProfileFields) && isset(\Synth\Bootstrap::requestEvent()["payload"])) {
                    $inputProfileFields = function_exists('synth_extract_npc_profile_fields')
                        ? synth_extract_npc_profile_fields((string)\Synth\Bootstrap::requestEvent()["payload"])
                        : [];
                }
                $inputRefid = function_exists('synth_extract_npc_refid')
                    ? synth_extract_npc_refid((string)($gameRequest[3] ?? ""), $inputProfileFields)
                    : "";
                if ($inputRefid === "" && isset(\Synth\Bootstrap::requestEvent()["payload"])) {
                    $inputRefid = function_exists('synth_extract_npc_refid')
                        ? synth_extract_npc_refid((string)\Synth\Bootstrap::requestEvent()["payload"], $inputProfileFields)
                        : "";
                }
                $inputIdentity = is_array(\Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY') ?? null)
                    ? \Synth\Bootstrap::config('SYNTH_INPUT_TARGET_IDENTITY')
                    : null;
                $inputTurnState = null;
                $turnStates = is_array(\Synth\Bootstrap::config('SYNTH_TURN_ACTOR_STATES') ?? null)
                    ? \Synth\Bootstrap::config('SYNTH_TURN_ACTOR_STATES') : [];
                if ($inputIdentity) {
                    foreach ($turnStates as $turnState) {
                        $stateIdentity = is_array($turnState['actor'] ?? null) ? $turnState['actor'] : [];
                        if (strcasecmp(strval($stateIdentity['form_id'] ?? ''), strval($inputIdentity['form_id'] ?? '')) === 0 &&
                            strcasecmp(strval($stateIdentity['origin_plugin'] ?? ''), strval($inputIdentity['origin_plugin'] ?? '')) === 0) {
                            $inputTurnState = $turnState;
                            break;
                        }
                    }
                }
                if (is_array($inputTurnState)) {
                    $inputProfileFields['reference_origin_plugin'] = strval($inputIdentity['origin_plugin'] ?? '');
                    $inputProfileFields['baseid'] = strval($inputTurnState['base_form_id'] ?? '');
                    $inputProfileFields['base_origin_plugin'] = strval($inputTurnState['base_origin_plugin'] ?? '');
                    $detectedVoice = trim(strval($inputTurnState['voice_type'] ?? ''));
                    if (preg_match('/^[A-Za-z0-9_+-]{1,128}$/D', $detectedVoice)) {
                        // Keep the detected identity separate; synth_ensure_npc preserves manual voiceid choices.
                        $inputProfileFields['voice'] = strtolower($detectedVoice);
                        $inputProfileFields['voice_name'] = $detectedVoice;
                    }
                }
                synth_ensure_npc($db, $inputTarget, $inputRefid, $inputProfileFields);
                $inputNpcMaster = new \Synth\Core\DbManager\Characters\NpcMaster();
                $inputNpcData = $inputNpcMaster->getByName($inputTarget);
                if (is_array($inputNpcData) && !empty($inputNpcData["md5"])) {
                    synthRuntimeSetActiveProfile($inputNpcData["md5"]);
                    \Logger::info("[INPUT_PROFILE] Bound {$gameRequest[0]} request to NPC profile {$inputTarget}");
                } else {
                    \Logger::warn("[INPUT_PROFILE] Could not bind {$gameRequest[0]} request to NPC profile {$inputTarget}");
                }
            }
            \Logger::phaseEnd("input_profile_bind", [
                "type" => $inputRequestType,
                "target" => $inputTarget,
                "active_profile" => synthRuntimeGetActiveProfile() ?? "",
            ], "info");
        }


        // Bored. A selected private narrator speaks its own bored lines (narrator.triggers.v1); the old Narrator stays out.
        if (($gameRequest[0] ?? '') === 'bored' && empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE'))
            && \Synth\Managers\Narrator\PrivateNarratorLane::selected() === null) {
            $narratorSettings = new \Synth\Core\DbManager\Settings\Narrator();
            if ($narratorSettings->getBool('bored_enabled', false)) {
                $boredChance = max(1, min(100, $narratorSettings->getInt('bored_chance', 25)));
                $boredRoll = random_int(1, 100);
                if ($boredRoll <= $boredChance) {
                    synthRuntimeSetActiveProfile(md5('The Narrator'));
                    \Synth\Bootstrap::set('NARRATOR_BORED_EVENT_ACTIVE', true);
                    \Logger::info("[NARRATOR_BORED] Routing bored event through The Narrator runtime (roll {$boredRoll}/{$boredChance})");
                } else {
                    \Logger::info("[NARRATOR_BORED] Keeping bored event on NPC runtime (roll {$boredRoll}/{$boredChance})");
                }
            }
        }
    }
}

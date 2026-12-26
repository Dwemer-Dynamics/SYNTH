<?php

namespace Synth\Managers\CharacterManager;

use Synth\Managers\DialogueManager\TurnContext;

// Loads the profile an admitted legacy dialogue turn speaks with, after TurnProfileBinding chose the active profile:
// the captured ambient or rechat speaker, the active NPC or The Narrator (with the unknown-hash recovery to a default
// profile), the connector slot, the legacy settings globals each row installs, the request model-slot refusal, the
// voice refresh check, the empty-input stop and the final active profile. Moved unchanged from main_synth_pipeline.php
// (R07a); it still installs the same legacy globals through the legacy classes.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnProfileLoader
{
    // $narrator is the narrator Narrator\TurnNarratorInit created; it is kept unless a narrator path replaces it.
    public static function load(TurnContext $turn, $narrator): TurnProfile
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $choice = ChatModes::exchange(\Synth\Bootstrap::requestEvent()['json'] ?? []);
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR;

        if (!empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE'))) {
            require_once $path.'managers/ContextManager/Native/synth_ambient_npc.php';
            try {
                $loadedAmbientProfile=synth_ambient_npc_load_profile($db,\Synth\Bootstrap::requestEvent()['json']);
                $currentNpcData=$loadedAmbientProfile['character'];$currentProfileData=$loadedAmbientProfile['profile'];
                $currentConnectorData=$loadedAmbientProfile['connector'];
            } catch (\SYNTHProtocolCancelled $error) {throw $error;}
            catch (\Throwable $error) {synth_protocol_emit_terminal_error('ambient_profile_unavailable','The captured ambient speaker is unavailable.');exit;}
        } elseif (synth_protocol_owns_rechat(\Synth\Bootstrap::requestEvent()['json'] ?? [])) {
            require_once $path.'managers/Conversation/Rechat/synth_rechat_profile.php';
            try {
                $loadedRechatProfile=synth_rechat_load_profile($db,\Synth\Bootstrap::requestEvent()['json']);
                $currentNpcData=$loadedRechatProfile['character'];
                $currentProfileData=$loadedRechatProfile['profile'];
                $currentConnectorData=$loadedRechatProfile['connector'];
            } catch (\SYNTHProtocolCancelled $error) { throw $error; }
            catch (\Throwable $error) {
                synth_protocol_emit_terminal_error('rechat_profile_unavailable','The selected response profile could not be loaded.');
                exit;
            }
        } elseif (($activeProfile = synthRuntimeGetActiveProfile()) !== null) {
            \Logger::phaseStart("profile_runtime_load", [
                "type" => $gameRequest[0] ?? "",
                "profile" => $activeProfile,
            ]);

            // Initialize OVERRIDES array for all profile types
            $OVERRIDES["STTFUNCTION"] = \Synth\Bootstrap::has('STTFUNCTION') ? \Synth\Bootstrap::config("STTFUNCTION") : "";
            $OVERRIDES["TTSFUNCTION_PLAYER"] = \Synth\Bootstrap::has('TTSFUNCTION_PLAYER') ? \Synth\Bootstrap::config("TTSFUNCTION_PLAYER") : "";
            $OVERRIDES["TTSFUNCTION_PLAYER_VOICE"] = \Synth\Bootstrap::has('TTSFUNCTION_PLAYER_VOICE') ? \Synth\Bootstrap::config("TTSFUNCTION_PLAYER_VOICE") : "";
            $OVERRIDES["TTSFUNCTION_PLAYER_VOICE_ID"] = \Synth\Bootstrap::has('TTSFUNCTION_PLAYER_VOICE_ID') ? \Synth\Bootstrap::config("TTSFUNCTION_PLAYER_VOICE_ID") : "";
            $OVERRIDES["TTSFUNCTION_PLAYER_LANGUAGE"] = \Synth\Bootstrap::has('TTSFUNCTION_PLAYER_LANGUAGE') ? \Synth\Bootstrap::config("TTSFUNCTION_PLAYER_LANGUAGE") : "";

            // Direct narrator requests must load the narrator runtime profile even if the
            // inbound request still carries the current NPC profile hash.
            $isNarratorRequest = in_array($gameRequest[0], [
                "narrator_inputtext",
                "narration",
                "narrator_welcome",
                "narrator_quest_comment"
            ], true);

            // Check if this is The Narrator (by MD5) or an explicit narrator request.
            $isNarratorProfile = $isNarratorRequest || ($activeProfile === md5('The Narrator'));

            // If this is The Narrator, use Narrator class instead of NpcMaster
            if ($isNarratorProfile) {
                $narrator = $narrator instanceof \Synth\Core\DbManager\Settings\Narrator
                    ? $narrator
                    : (\Synth\Managers\Narrator\TurnNarratorInit::init() ?? new \Synth\Core\DbManager\Settings\Narrator());
                $narratorData = $narrator->getNarratorData();

                // Load narrator settings into GLOBALS (includes NARRATOR_DIARY_ENABLED, etc.)
                $narrator->loadIntoGlobals();

                if ($narratorData && isset($narratorData["profile_id"])) {
                    $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
                    $currentProfileData = $profile->getById($narratorData["profile_id"]);

                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                    $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                    $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster(); // LLMRandomizer persists connector state through NPC metadata
                    $connectorSlot = \LLMRandomizer::getConnectorSlot($currentProfileData, $narratorData, $npcMaster);
                    $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                    $currentConnectorData = $connector->getById($connectorId);

                    if (!$currentConnectorData) {
                        self::refuseUnconfiguredSlot($currentProfileData, $connectorSlot, null);
                        throw new \DomainException('provider_unsupported');
                    }
                    $connector->setOldGlobals($currentConnectorData);
                    $profile->setOldGlobals($currentProfileData);

                    // Load narrator character data into GLOBALS (this sets PROMPT_HEAD and all character fields)
                    $narrator->loadCharacterIntoGlobals();

                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);

                    error_log("[CORE SYSTEM] Using Narrator profile from core_narrator table, profile: {$currentProfileData["label"]}");
                } else {
                    error_log("[CORE SYSTEM] Narrator profile not found, using defaults");
                }
            } else {
                // Regular NPC profile loading
                //$OVERRIDES["PROMPT_HEAD"]=\Synth\Bootstrap::config("PROMPT_HEAD");

                $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
                \Logger::phaseStart("profile_npc_lookup", [
                    "profile" => $activeProfile,
                ]);
                $currentNpcData=$npcMaster->getByMD5($activeProfile);
                \Logger::phaseEnd("profile_npc_lookup", [
                    "found" => $currentNpcData ? "yes" : "no",
                    "npc" => $currentNpcData["npc_name"] ?? "",
                ], "info");

                if (!$currentNpcData) {
                    error_log(__FILE__.". Using default profile because the requested active profile does not exist");

                    // Recovery path: when a stale/unknown profile hash is passed, we still need
                    // a valid profile + connector context or call_llm_internal() will terminate.
                    $profile = new \Synth\Core\DbManager\Characters\CoreProfile();

                    $requestText = isset($gameRequest[3]) ? trim((string)$gameRequest[3]) : "";
                    $fallbackNpcName = null;
                    $fallbackNpcData = null;
                    $currentProfileData = null;

                    // Highest-confidence target extraction from player text payload.
                    if ($requestText !== "" && preg_match('/\(\s*(?:(?:talking|whispering|shouting|speaking\s+privately)\s+to|speaking\s+loudly\s+to)\s+([^()]+?)(?:\s+from\s+far\s+away)?\s*\)/i', $requestText, $matches)) {
                        $candidate = trim($matches[1]);
                        if ($candidate !== "") {
                            $fallbackNpcName = $candidate;
                        }
                    }

                    $isNarratorScopedRequest = in_array($gameRequest[0], ["narrator_inputtext", "narration", "narrator_welcome"], true)
                        || stripos($requestText, '(Talking to The Narrator)') !== false
                        || stripos($requestText, '(Whispering to The Narrator)') !== false
                        || stripos($requestText, '(Speaking privately to The Narrator)') !== false
                        || stripos($requestText, '(Shouting to The Narrator)') !== false
                        || ($fallbackNpcName !== null && strcasecmp($fallbackNpcName, "The Narrator") === 0);

                    if ($fallbackNpcName !== null && strcasecmp($fallbackNpcName, "The Narrator") !== 0) {
                        $fallbackNpcData = \Synth\Core\DbManager\Dao\NpcDao::current($db)->rowByNameIgnoreCase($fallbackNpcName);
                        if ($fallbackNpcData) {
                            $npcMaster->setOldGlobalsFromCurrentNpcData($fallbackNpcData, false);
                            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $fallbackNpcData);
                            error_log("[CORE SYSTEM] Resolved unknown profile hash to NPC '{$fallbackNpcData["npc_name"]}' from request payload");
                        } else {
                            error_log("[CORE SYSTEM] Could not resolve NPC '{$fallbackNpcName}' for unknown profile hash");
                        }
                    }

                    if (!$isNarratorScopedRequest) {
                        $currentProfileData = self::ordinaryProfile($profile, $fallbackNpcData);
                        $turnWriter = $npcMaster->forTurnMetadata();
                    } elseif ($fallbackNpcData) {
                        if (empty($fallbackNpcData["profile_id"])) {
                            $defProfile = $profile->getDefaultNpc();
                            if ($defProfile) {
                                $fallbackNpcData["profile_id"] = (int)$defProfile["id"];
                                $npcMaster->updateByArray($fallbackNpcData);
                                error_log("[CORE SYSTEM] Resolved NPC '{$fallbackNpcData["npc_name"]}' had no profile, assigned default profile #{$defProfile["id"]}");
                            }
                        }
                        if (!empty($fallbackNpcData["profile_id"])) {
                            $currentProfileData = $profile->getById((int)$fallbackNpcData["profile_id"]);
                        }
                    }

                    if ($isNarratorScopedRequest && !$currentProfileData) {
                        // Keep the legacy Narrator recovery order.
                        $fallbackProfile = $isNarratorScopedRequest ? $profile->getDefaultNarrator() : $profile->getDefaultNpc();
                        if (!$fallbackProfile) {
                            $fallbackProfile = $isNarratorScopedRequest ? $profile->getDefaultNpc() : $profile->getDefaultNarrator();
                        }
                        if (!$fallbackProfile) {
                            $fallbackProfile = $profile->getById(1);
                        }

                        if ($fallbackProfile) {
                            // Ensure we have the full profile row (id/label/connectors/metadata).
                            $currentProfileData = isset($fallbackProfile["id"])
                                ? $profile->getById((int)$fallbackProfile["id"])
                                : $fallbackProfile;
                        }
                    }

                    if ($currentProfileData) {
                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                        \Logger::phaseStart("profile_connector_select", [
                            "npc" => $fallbackNpcData["npc_name"] ?? "",
                            "profile_label" => $currentProfileData["label"] ?? "",
                        ]);
                        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                        // Respect current in-game mode when selecting active connector slot.
                        $result = isset(\Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot'])
                            ? ['value'=>\Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot']]
                            : ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_profile_model')];
                        $connectorSlot = (isset($result['value']) && $result['value'] >= 1 && $result['value'] <= 4)
                            ? (int)$result['value']
                            : 1;
                        $connectorId = !$isNarratorScopedRequest && $choice !== null
                            ? ChatModes::legacyConnector($currentProfileData, $choice)
                            : \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                        $currentConnectorData = $connector->getById($connectorId);
                        \Logger::phaseEnd("profile_connector_select", [
                            "slot" => $connectorSlot,
                            "connector_id" => $connectorId,
                            "driver" => $currentConnectorData["driver"] ?? "",
                            "model" => $currentConnectorData["model"] ?? "",
                        ], "info");

                        if ($currentConnectorData) {
                            $connector->setOldGlobals($currentConnectorData);
                            $profile->setOldGlobals($currentProfileData);
                            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);
                            if ($fallbackNpcData) {
                                $npcMaster->setOldGlobalsFromCurrentNpcData($fallbackNpcData, false);
                                error_log("[CORE SYSTEM] Loaded fallback NPC profile '{$currentProfileData["label"]}' for '{$fallbackNpcData["npc_name"]}'");
                            } else {
                                error_log("[CORE SYSTEM] Loaded fallback profile '{$currentProfileData["label"]}' for unknown profile hash");
                            }
                        } else {
                            self::refuseUnconfiguredSlot($currentProfileData, $connectorSlot, $isNarratorScopedRequest ? null : $choice);
                            \Logger::error("[CORE SYSTEM] Fallback profile loaded but no connector found for slot {$connectorSlot}");
                        }
                    } else {
                        \Logger::error("[CORE SYSTEM] No fallback profile available for unknown profile hash");
                    }

                } else {
                    error_log("[SYNTH CORE] USING CORE PROFILE {$currentNpcData["npc_name"]}")    ;


                    // Profile has been migrated (globals are installed once below after profile/connector globals).
                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $currentNpcData);

                    $profile=new \Synth\Core\DbManager\Characters\CoreProfile();

                    $currentProfileData = self::ordinaryProfile($profile, $currentNpcData);
                    $turnWriter = $npcMaster->forTurnMetadata();

                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                    if (!empty(\Synth\Bootstrap::config('AUTOFILL_CUSTOM_PROFILES'))) {
                        require_once $path . "ui" . DIRECTORY_SEPARATOR . "cmd" . DIRECTORY_SEPARATOR . "ai_profile_generation_service.php";
                        require_once $path . "workers/Profiles/Native/profile_autofill_async.php";
                        // The detached worker can only load unbound NPCs. Keep pending cleanup for every turn.
                        if (aiProfileShouldAttemptAutofill($currentNpcData, $turnWriter) && $currentNpcData['actor_identity_id'] === null) {
                            $trigger = aiProfileGetAutofillTrigger($currentNpcData, $npcMaster);
                            $queuedProfileJob = $turnWriter->queueAutofill($currentNpcData,
                                static fn (string $jobId) => synthSpawnProfileAutofillWorker([
                                    'name' => $currentNpcData["npc_name"],
                                    'npc_id' => $currentNpcData['id'],
                                    'autofill_job_id' => $jobId,
                                    'event_limit' => $trigger,
                                    'source' => 'auto',
                                ])
                            );
                            if ($queuedProfileJob) {
                                \Logger::info("[PROFILE_AUTOFILL] Queued async profile generation for {$currentNpcData["npc_name"]}; continuing dialogue turn");
                            } else {
                                \Logger::warn("[PROFILE_AUTOFILL] Failed to queue async profile generation for {$currentNpcData["npc_name"]}; continuing dialogue turn");
                            }
                        }
                    }

                    \Logger::phaseStart("profile_connector_select", [
                        "npc" => $currentNpcData["npc_name"] ?? "",
                        "profile_label" => $currentProfileData["label"] ?? "",
                    ]);
                    $connector=new \Synth\Core\DbManager\Connectors\LLMConnector();

                    if ($choice === null) {
                        $connectorSlot = \LLMRandomizer::getConnectorSlot($currentProfileData, $currentNpcData, $turnWriter);
                        $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                    } else {
                        $connectorSlot = \Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot'];
                        $connectorId = ChatModes::legacyConnector($currentProfileData, $choice);
                    }

                    $currentConnectorData = $connector->getById($connectorId);
                    \Logger::phaseEnd("profile_connector_select", [
                        "slot" => $connectorSlot,
                        "connector_id" => $connectorId,
                        "driver" => $currentConnectorData["driver"] ?? "",
                        "model" => $currentConnectorData["model"] ?? "",
                    ], "info");


                    if (!$currentConnectorData) {
                        self::refuseUnconfiguredSlot($currentProfileData, $connectorSlot, $choice);
                        throw new \DomainException('provider_unsupported');
                    }
                    $connector->setOldGlobals($currentConnectorData);
                    $profile->setOldGlobals($currentProfileData);
                    $npcMaster->setOldGlobalsFromCurrentNpcData($currentNpcData, false);
                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $currentNpcData);

                    \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);

                    $debugLang = \Synth\Bootstrap::config("LLM_LANG") ?? "unset";
                    $debugOverrideTtsLang = \Synth\Bootstrap::config("PATCH_OVERRIDE_TTS_LANGUAGE") ?? "unset";
                    error_log("[CORE SYSTEM] Using new profile system , GLOBALS['LLM_LANG']:{$debugLang} profile: {$currentProfileData["label"]}");
                    error_log("[CORE SYSTEM] GLOBALS['LLM_LANG']:{$debugLang} GLOBALS['PATCH_OVERRIDE_TTS_LANGUAGE']:{$debugOverrideTtsLang}");
                }
            }
            \Logger::phaseEnd("profile_runtime_load", [
                "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                "profile_label" => $currentProfileData["label"] ?? "",
                "connector" => $currentConnectorData["driver"] ?? "",
                "model" => $currentConnectorData["model"] ?? "",
            ], "info");

            \Synth\Bootstrap::set('STTFUNCTION', $OVERRIDES["STTFUNCTION"]);
            \Synth\Bootstrap::set('TTSFUNCTION_PLAYER', $OVERRIDES["TTSFUNCTION_PLAYER"]);
            \Synth\Bootstrap::set('TTSFUNCTION_PLAYER_VOICE', $OVERRIDES["TTSFUNCTION_PLAYER_VOICE"]);
            \Synth\Bootstrap::set('TTSFUNCTION_PLAYER_VOICE_ID', $OVERRIDES["TTSFUNCTION_PLAYER_VOICE_ID"]);
            \Synth\Bootstrap::set('TTSFUNCTION_PLAYER_LANGUAGE', $OVERRIDES["TTSFUNCTION_PLAYER_LANGUAGE"]);

            // \Synth\Bootstrap::config("PROMPT_HEAD")=$OVERRIDES["PROMPT_HEAD"];

        } else {
            $isNarratorRequestWithoutProfile = in_array($gameRequest[0], [
                "narrator_inputtext",
                "narration",
                "narrator_welcome",
                "narrator_quest_comment"
            ], true);

            if ($isNarratorRequestWithoutProfile) {
                $narrator = $narrator instanceof \Synth\Core\DbManager\Settings\Narrator
                    ? $narrator
                    : (\Synth\Managers\Narrator\TurnNarratorInit::init() ?? new \Synth\Core\DbManager\Settings\Narrator());
                $narratorData = $narrator->getNarratorData();

                if ($narratorData && isset($narratorData["profile_id"])) {
                    $profile = new \Synth\Core\DbManager\Characters\CoreProfile();
                    $currentProfileData = $profile->getById($narratorData["profile_id"]);

                    if ($currentProfileData) {
                        \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_PROFILE_DATA', $currentProfileData);

                        $connector = new \Synth\Core\DbManager\Connectors\LLMConnector();
                        $npcMaster = new \Synth\Core\DbManager\Characters\NpcMaster(); // LLMRandomizer persists connector state through NPC metadata
                        $connectorSlot = \LLMRandomizer::getConnectorSlot($currentProfileData, $narratorData, $npcMaster);
                        $connectorId = \LLMRandomizer::getConnectorIdForSlot($currentProfileData, $connectorSlot);
                        $currentConnectorData = $connector->getById($connectorId);

                        if ($currentConnectorData) {
                            $connector->setOldGlobals($currentConnectorData);
                            $profile->setOldGlobals($currentProfileData);
                            $narrator->loadCharacterIntoGlobals();
                            \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_CONNECTOR_DATA', $currentConnectorData);

                            error_log("[CORE SYSTEM] Using Narrator profile without explicit profile hash, profile: {$currentProfileData["label"]}");
                        } else {
                            self::refuseUnconfiguredSlot($currentProfileData, $connectorSlot, null);
                            \Logger::error("[CORE SYSTEM] Narrator request without profile hash could not resolve connector");
                            \Synth\Bootstrap::set('USING_DEFAULT_PROFILE', true);
                        }
                    } else {
                        \Logger::error("[CORE SYSTEM] Narrator request without profile hash could not resolve profile");
                        \Synth\Bootstrap::set('USING_DEFAULT_PROFILE', true);
                    }
                } else {
                    \Logger::error("[CORE SYSTEM] Narrator request without profile hash has no narrator profile configured");
                    \Synth\Bootstrap::set('USING_DEFAULT_PROFILE', true);
                }
            } else {
                //error_log(__FILE__.". Using default profile because no active profile was resolved");
                \Synth\Bootstrap::set('USING_DEFAULT_PROFILE', true);
            }
        }

        if (\Synth\Bootstrap::has('SYNTH_CORE_CURRENT_NPC_DATA') && \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA") && !synth_protocol_response_is_narrator()) {
            $npcMasterForVoiceRefresh = isset($npcMaster) && ($npcMaster instanceof \Synth\Core\DbManager\Characters\NpcMaster)
                ? $npcMaster
                : new \Synth\Core\DbManager\Characters\NpcMaster();

            \Logger::phaseStart("profile_voice_refresh_check", [
                "npc" => \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA")["npc_name"] ?? "",
                "voiceid" => \Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA")["voiceid"] ?? "",
            ]);
            $refreshedNpcData = self::maybeQueueNpcVoiceRefresh(\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_NPC_DATA"), $turnWriter ?? $npcMasterForVoiceRefresh);
            \Logger::phaseEnd("profile_voice_refresh_check", [
                "npc" => $refreshedNpcData["npc_name"] ?? "",
                "voiceid" => $refreshedNpcData["voiceid"] ?? "",
            ], "info");
            if ($refreshedNpcData) {
                \Synth\Bootstrap::set('SYNTH_CORE_CURRENT_NPC_DATA', $refreshedNpcData);
                if (isset($turnWriter, $currentNpcData['id']) && $currentNpcData['id'] === ($refreshedNpcData['id'] ?? null)) {
                    $currentNpcData = $refreshedNpcData;
                }
            }
        }



        if (in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext","cheatmode"]) ) {
            // Empty request
            if (empty($gameRequest[3]) || trim($gameRequest[3])==(\Synth\Bootstrap::config('PLAYER_NAME') . ":")) {
                error_log("[MAIN] Empty request... aborting");
                terminate();
            } else {
                error_log("[MAIN] Request: {$gameRequest[3]}");
            }

        }

        if (synth_npc_native_request() && !synth_protocol_response_is_narrator()) {
            $synthName = trim((string) (\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            if (is_array($currentNpcData ?? null) && !empty($currentNpcData['md5'])
                && $synthName !== '' && strcasecmp(trim((string) ($currentNpcData['npc_name'] ?? '')), $synthName) === 0) {
                $ownedProfile = $currentNpcData;
            } else {
                $ownedProfile = (new \Synth\Core\DbManager\Characters\NpcMaster())->getByName(\Synth\Bootstrap::config('SYNTH_NAME'));
            }
            if (!$ownedProfile || empty($ownedProfile['md5'])) throw new \RuntimeException('Native active profile owner unavailable.');
            synthRuntimeSetActiveProfile($ownedProfile['md5']);
        } else {
            synthRuntimeSetActiveProfile(md5(\Synth\Bootstrap::config("SYNTH_NAME")));
        }



        $loaded = new TurnProfile();
        $loaded->currentNpcData = $currentNpcData ?? null;
        $loaded->currentProfileData = $currentProfileData ?? null;
        $loaded->currentConnectorData = $currentConnectorData ?? null;
        $loaded->npcMaster = $npcMaster ?? null;
        $loaded->profile = $profile ?? null;
        $loaded->connector = $connector ?? null;
        $loaded->narrator = $narrator;
        $loaded->narratorData = $narratorData ?? null;
        $loaded->connectorSlot = $connectorSlot ?? null;
        $loaded->connectorId = $connectorId ?? null;
        $loaded->activeProfile = $activeProfile ?? null;
        $loaded->result = $result ?? null;
        $loaded->isNarratorScopedRequest = $isNarratorScopedRequest ?? null;
        return $loaded;
    }

    // A missing explicit choice must never switch speakers to a different profile.
    // An unset assignment inherits the NPC role for this turn only, including when locked.
    // While the NPC travels in the party, the global follower profile (FOLLOWER_PROFILE_ID) replaces its own profile
    // for this turn only; nothing is written to the NPC and its own overrides are applied afterwards.
    private static function ordinaryProfile(\Synth\Core\DbManager\Characters\CoreProfile $profile, ?array $npc): array {
        $name = trim((string)($npc['npc_name'] ?? ''));
        $followerId = $name === '' || strcasecmp($name, 'The Narrator') === 0 ? 0
            : \Synth\Managers\ConfigManager\ConfigManager::shared()->getInt('general', 'FOLLOWER_PROFILE_ID', 0);
        if ($followerId > 0 && synthIsActorInCurrentTravelingParty($name)) {
            $follower = $profile->getById($followerId);
            if ($follower) {
                error_log("[follower_profile] applied {$name} profile {$followerId}");
                return $follower;
            }
        }
        $id = $npc['profile_id'] ?? null;
        $row = $id === null ? $profile->getDefaultNpc() : $profile->getById($id);
        if (!$row) {
            throw new \DomainException('provider_unsupported');
        }
        return $row;
    }

    // Refuse an empty requested slot before another profile can take over. The transcript may already
    // be streaming, so close it through the same replayable failure writer as other admitted turns.
    private static function refuseUnconfiguredSlot($currentProfileData, $connectorSlot, ?array $choice): void
    {
        $requestModelSlot = \Synth\Bootstrap::requestEvent()['json']['payload']['control']['model_slot'] ?? null;
        if ($requestModelSlot !== null && !empty($currentProfileData)
            && intval($connectorSlot) === intval($requestModelSlot)) {
            synth_emit_failed_json_response('model_slot_unconfigured',
                $choice === null ? 'Model slot '.intval($requestModelSlot).' has no connector on the responding profile.'
                    : 'Neither this chat mode nor Standard has a connector on the responding profile.');
            exit;
        }
    }

    // Queues a voice refresh for an NPC without a voice mapping (formerly processor/misc.php).
    private static function maybeQueueNpcVoiceRefresh($currentNpcData, $npcMaster)
    {
        if (!$currentNpcData || !($npcMaster instanceof \Synth\Core\DbManager\Characters\NpcMaster)) {
            return $currentNpcData;
        }

        $npcName = trim((string) ($currentNpcData["npc_name"] ?? ""));
        if ($npcName === "" || strcasecmp($npcName, "The Narrator") === 0) {
            return $currentNpcData;
        }

        $id = (int) ($currentNpcData['id'] ?? 0);
        $missing = trim((string) ($currentNpcData['voiceid'] ?? '')) === '';
        if ($id <= 0 || (!$missing && empty($npcMaster->getExtendedData($currentNpcData)['auto_profile_pending']))) {
            return $currentNpcData;
        }

        // Autofill may already have cleared pending or stamped a queued job. Keep the selected
        // profile and identity, and expose only persisted metadata even on cooldown or refusal.
        $actorId = (int) ($currentNpcData['actor_identity_id'] ?? 0);
        $requested = $missing && $npcMaster->updateVoiceRefreshRequest($id, time(), expectedActorId: $actorId);
        $saved = $npcMaster->getById($id);
        if (!$saved || (int) ($saved['actor_identity_id'] ?? 0) !== $actorId) {
            return $currentNpcData;
        }
        $currentNpcData['extended_data'] = $saved['extended_data'];
        $currentNpcData['voiceid'] = $saved['voiceid'];
        if (!$requested) {
            return $currentNpcData;
        }

        $refId = trim((string) ($currentNpcData["refid"] ?? ""));
        if ($refId !== "" && stripos($refId, "0x") !== 0) {
            $refId = "0x{$refId}";
        }

        \Logger::info("[NPC_VOICE] Missing voice mapping for {$npcName} ({$refId}); awaiting the plugin profile refresh");

        return $currentNpcData;
    }
}

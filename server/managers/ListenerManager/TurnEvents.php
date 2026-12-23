<?php

namespace Synth\Managers\ListenerManager;

use Synth\Managers\DialogueManager\TurnContext;

// The game events of an admitted legacy turn that need no model call, formerly processor/comm.php. Each event's code
// moved unchanged into its own method (R07b); $MUST_END is comm.php's flag that the request ends without a model call,
// passed by reference. comm.php's top-level returns (a bogus init load, a non-JSON or mode setconf) are the methods
// that return false.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnEvents
{
    // Handles the turn's game event and returns MUST_END.
    public static function handle(TurnContext $turn): bool
    {
        require_once dirname(__DIR__, 2) . '/lib/autoload.php';
        require_once(\Synth\Bootstrap::enginePath()."/workers/Profiles/Native/dynamic_update_util.php");
        require_once(\Synth\Bootstrap::enginePath()."/managers/ContextManager/Native/utils_game_timestamp.php");
        require_once(\Synth\Bootstrap::enginePath()."/managers/SaveState/Native/playthrough_snapshot.php");
        require_once(\Synth\Bootstrap::enginePath()."/managers/SaveState/Native/save_rollback.php");
        require_once(\Synth\Bootstrap::enginePath()."/lib/core/game_plugins.php");
        require_once(\Synth\Bootstrap::enginePath()."/managers/TtsStudio/Native/player_tts_helpers.php");

        $gameRequest = &$turn->gameRequest;

        $MUST_END=false;

        // A private narrator's confirmed action, or a group wait or order member that does not answer for the group: its
        // receipt is recorded at admission and no model line follows.
        if (($gameRequest[0] ?? '') === 'funcret' && (\Synth\Bootstrap::config('SYNTH_PRIVATE_NARRATOR_ACTION_RESULT') === true
            || \Synth\Bootstrap::config('SYNTH_WAIT_MEMBER_ACTION_RESULT') === true)) {
            return true;
        }

        if (!isset($gameRequest[3])) {
            $gameRequest[3] = '';
        }
        $gameRequest[3] = @mb_convert_encoding((string)$gameRequest[3], 'UTF-8', 'UTF-8');

        // Auto-sync player_name when game prefix doesn't match what core_player has.
        // Plugin sends "<PlayerName>: <text>" - that prefix is the live player name from Fallout.
        if (function_exists('synthMaybeSyncPlayerName')
            && in_array($gameRequest[0] ?? '', ['inputtext', 'inputtext_s'], true)
            && preg_match('/^([A-Za-z][A-Za-z0-9_\' -]{0,40}):\s/', (string)$gameRequest[3], $_synthPlayerNameMatch)) {
            synthMaybeSyncPlayerName($_synthPlayerNameMatch[1]);
        }

        if ($gameRequest[0] == "init") { // Reset responses if init sent (Think about this)
            if (!self::init($turn, $MUST_END)) {
                return $MUST_END;
            }
        }

        if ($gameRequest[0] == "wipe") { // Reset reponses if init sent (Think about this)
            self::wipe($turn, $MUST_END);
        } elseif ($gameRequest[0] == "request") { // Just requested response
            self::pollResponses($turn, $MUST_END);
        } elseif ($gameRequest[0] == "_speech_abort") {
            self::speechAbort($turn, $MUST_END);
        } elseif ($gameRequest[0] == "_speech") {
            self::speechReceipt($turn, $MUST_END);
        } elseif ($gameRequest[0] == "togglemodel") {
            self::toggleModel($turn, $MUST_END);
        } elseif ($gameRequest[0] == "death") {

            $MUST_END=true;

        } elseif ($gameRequest[0] == "quest") {
            self::quest($turn, $MUST_END);
        } elseif ($gameRequest[0] == "just_say") {
            self::justSay($turn, $MUST_END);
        } elseif ($gameRequest[0] == "playerdied") {
            self::playerDied($turn, $MUST_END);
        } elseif ($gameRequest[0] == "setconf") {
            if (!self::setconf($turn, $MUST_END)) {
                return $MUST_END;
            }
        } elseif (strpos($gameRequest[0], "infosave")===0) {    // user saves. lets backup all NPC state.
            self::infoSave($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "info")===0) {    // info_whatever requests
            self::info($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "updateprofile_narrator")===0) {
            self::updateNarratorProfile($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "updateprofiles_batch_async")===0) {
            self::updateProfilesBatch($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "waitstart")===0) {
            self::waitStart($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "goodnight")===0) {    // goodnight event
            self::goodnight($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "waitstop")===0) {
            self::waitStop($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "diary_narrator")===0) {
            self::diaryNarrator($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "diary_player")===0) {
            self::diaryPlayer($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "diary_nearby")===0) {    // diary_nearby event - manual trigger for all NPCs in range
            self::diaryNearby($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "core_profile_assign")===0) {
            self::assignProfile($turn, $MUST_END);
        } elseif (strpos($gameRequest[0], "switchrace")===0) {
            self::switchRace($turn, $MUST_END);
        }

        // Trigger narrator welcome message if flagged during init
        self::triggerNarrator($turn, $MUST_END, 'TRIGGER_NARRATOR_WELCOME', "narrator_welcome",
            "[NARRATOR_WELCOME] Could not find narrator profile, welcome message cancelled");

        // Trigger narrator quest comment if flagged during quest event
        self::triggerNarrator($turn, $MUST_END, 'TRIGGER_NARRATOR_QUEST_COMMENT', "narrator_quest_comment",
            "[NARRATOR_QUEST_COMMENT] Could not find narrator profile, quest comment cancelled");

        return $MUST_END;
    }

    // The people of an incoming event row: the event's scoped audience, from the cached people when the plugin did not
    // name them.
    private static function resolvePeopleForIncomingEvent($eventType, $eventData, $fallbackPeople = "")
    {
        $strictModeEnabled = function_exists("isStrictSpatialPeopleModeEnabled") ? isStrictSpatialPeopleModeEnabled() : false;
        $normalizedEventType = strtolower((string)$eventType);
        $pluginAuthoritativeActorEvents = [
            "inputtext",
            "inputtext_s",
            "narrator_inputtext",
            "chat"
        ];
        $isPluginAuthoritativeActorEvent = in_array($normalizedEventType, $pluginAuthoritativeActorEvents, true);

        if ($fallbackPeople === "") {
            if ($isPluginAuthoritativeActorEvent) {
                $fallbackPeople = "";
            } elseif (\Synth\Bootstrap::has('CACHE_PEOPLE_LIMITED') && trim((string)\Synth\Bootstrap::config("CACHE_PEOPLE_LIMITED")) !== "") {
                $fallbackPeople = (string)\Synth\Bootstrap::config("CACHE_PEOPLE_LIMITED");
            } elseif (\Synth\Bootstrap::has('CACHE_PEOPLE') && trim((string)\Synth\Bootstrap::config("CACHE_PEOPLE")) !== "") {
                $fallbackPeople = (string)\Synth\Bootstrap::config("CACHE_PEOPLE");
            } elseif (!$strictModeEnabled) {
                $fallbackPeople = DataBeingsInCloseRange(true);
            }
        }

        return buildScopedPeopleForEvent(
            $eventType,
            $eventData,
            \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            $fallbackPeople
        );
    }

    // Game load: rolls back data after the loaded save, aborts in-flight speech, logs the init row, stores the plugin
    // version, clears old cached audio and may flag the Narrator welcome. Returns false for the ignored bogus load.
    private static function init(TurnContext $turn, &$MUST_END): bool
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        // avoid a rare case where fallout briefly reverts to level 1 Prisoner during load
        // Moved Dynamic Updates functions here
        if ($gameRequest[2] == "10000000") {
            \Logger::warn("Ignoring init with a gamets of 10000000.");
            $MUST_END=true;
            return false;
        }
        $now=time();

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'INIT', "Pruning SYNTH data after loaded-save gamets {$gameRequest[2]}");
        synthMaybeHandleIncomingGametsRollback($gameRequest[2], 'init', true);
        try {
            \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->abortInFlightChat(
                array_values(array_unique(array_merge(synthGetInFlightChatDeliveryStates(), ['playing'])))
            );
            \Logger::info("[INIT] Aborted stale in-flight dialogue delivery rows after game load");
        } catch (\Throwable $e) {
            \Logger::warn("[INIT] Could not abort stale in-flight dialogue rows: " . $e->getMessage());
        }
        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
            array(
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'type' => $gameRequest[0],
                'data' => $gameRequest[3],
                'sess' => 'pending',
                'localts' => time(),
                'people' => self::resolvePeopleForIncomingEvent($gameRequest[0], $gameRequest[3] ?? "")
            )
        );
        
        if (isset($gameRequest[3]) && preg_match('/^\d+(?:\.\d+){1,3}/', trim((string)$gameRequest[3]))) {
            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', "plugin_dll_version", $gameRequest[3]);
        }

        \Logger::trace("INIT PROCESSING ".(time()-$now));
        // Delete TTS(STT cache
        $directory = dirname(__DIR__, 2).DIRECTORY_SEPARATOR."soundcache";

        touch(dirname(__DIR__, 2).DIRECTORY_SEPARATOR."soundcache".DIRECTORY_SEPARATOR.".placeholder");
        $sixHoursAgo = time() - (6 * 60 * 60);

        $handle = opendir($directory);
        if ($handle) {
            while (false !== ($file = readdir($handle))) {
                $filePath = $directory . DIRECTORY_SEPARATOR . $file;

                if (is_file($filePath)) {
                    if (strpos($filePath, ".placeholder")!==false) {
                        continue;
                    }
                    $fileMTime = filemtime($filePath);
                    if ($fileMTime < $sixHoursAgo) {
                        @unlink($filePath);
                    }
                }
            }
            closedir($handle);
        }
        
        /* Restore NPCs state */
          
        $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
        $npcMaster->restoreNPC($gameRequest[2]);
        \Logger::trace("POST INIT PROCESSING ".(time()-$now));
        
        // Narrator Welcome Message on Load
        try {
            $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            
            // Check if narrator is enabled and welcome message is enabled
            if ($narrator->getBool('enabled', true) && $narrator->getBool('welcome_enabled', false)) {
                // Get cooldown from narrator settings (in minutes, default 10)
                $cooldownMinutes = $narrator->getInt('welcome_cooldown', 10);
                $cooldownSeconds = $cooldownMinutes * 60;
                
                // Check cooldown
                $lastWelcomeTs = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'last_narrator_welcome')];
                $currentTime = time();
                
                $canTrigger = true;
                if ($lastWelcomeTs && isset($lastWelcomeTs['value'])) {
                    $timeSinceLastWelcome = $currentTime - intval($lastWelcomeTs['value']);
                    if ($timeSinceLastWelcome < $cooldownSeconds) {
                        $canTrigger = false;
                        \Logger::debug("Narrator welcome message on cooldown. {$timeSinceLastWelcome}s since last, need {$cooldownSeconds}s");
                    }
                }
                
                if ($canTrigger) {
                    // Queue the event in eventlog so it shows up in context
                    (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
                        array(
                            'ts' => $gameRequest[1],
                            'gamets' => $gameRequest[2],
                            'type' => 'narrator_welcome',
                            'data' => 'Narrator welcome message triggered on game load',
                            'sess' => 'complete', // Mark as complete so it doesn't get processed again
                            'localts' => $currentTime,
                            'people' => self::resolvePeopleForIncomingEvent('narrator_welcome', 'Narrator welcome message triggered on game load')
                        )
                    );
                    
                    // Update last welcome timestamp
                    \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', 'last_narrator_welcome', (string)$currentTime);
                    
                    // Store flag to trigger narrator after init processing
                    \Synth\Bootstrap::set('TRIGGER_NARRATOR_WELCOME', true);
                    
                    \Logger::info("Narrator welcome message will be triggered");
                }
            }
        } catch (\Exception $e) {
            \Logger::warn("Could not trigger narrator welcome message: " . $e->getMessage());
        }
        
        $MUST_END=true;


        return true;
    }

    // Wipe: clears the context, quests, speech and memories, logs the row and clears old cached audio.
    private static function wipe(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        $now=time();
        \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->wipe();
        \Synth\Core\DbManager\Dao\QuestDao::current($db)->deleteAll();
        \Synth\Core\DbManager\Dao\SpeechDao::current($db)->deleteAll();

        if (\Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["ENABLED"]) {
            foreach (\Synth\Core\DbManager\Dao\MemoryDao::current($db)->summaryUidsAfter(intval($gameRequest[2])) as $summaryUid) {
                deleteElement($summaryUid);
            }
        }
        \Synth\Core\DbManager\Dao\MemoryDao::current($db)->deleteAll();
        \Synth\Core\DbManager\Dao\MemoryLogDao::current($db)->deleteAll();

        //die(print_r($gameRequest,true));
        \Synth\Core\DbManager\Dao\ResponseLogDao::current($db)->markDialogueResponsesUnsent();
        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
            array(
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'type' => $gameRequest[0],
                'data' => $gameRequest[3],
                'sess' => 'pending',
                'localts' => time(),
                'people' => self::resolvePeopleForIncomingEvent($gameRequest[0], $gameRequest[3] ?? "")
            )
        );

        // Delete TTS(STT cache
        $directory = dirname(__DIR__, 2).DIRECTORY_SEPARATOR."soundcache";

        touch(dirname(__DIR__, 2).DIRECTORY_SEPARATOR."soundcache".DIRECTORY_SEPARATOR.".placeholder");
        $sixHoursAgo = time() - (6 * 60 * 60);

        $handle = opendir($directory);
        if ($handle) {
            while (false !== ($file = readdir($handle))) {
                $filePath = $directory . DIRECTORY_SEPARATOR . $file;

                if (is_file($filePath)) {
                    if (strpos($filePath, ".placeholder")!==false) {
                        continue;
                    }
                    $fileMTime = filemtime($filePath);
                    if ($fileMTime < $sixHoursAgo) {
                        @unlink($filePath);
                    }
                }
            }
            closedir($handle);
        }
        

        $MUST_END=true;


    }

    // The plugin's poll for queued responses.
    private static function pollResponses(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        $responseDataMl = DataDequeue(time()+1);// Allow responses queued up to 1 second in the future
        foreach ($responseDataMl as $responseData) {
            synth_buffer_response_line(
                (string)($responseData["actor"] ?? ""),
                (string)($responseData["action"] ?? ""),
                (string)($responseData["text"] ?? "")
            );
        }
        
        if (time()%5==0) {
            logEvent($gameRequest);
        }
        
        $MUST_END=true;

    }

    // Speech receipt for aborted utterances.
    private static function speechAbort(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        error_reporting(E_ALL);
        $abortData = json_decode($gameRequest[3], true);

        if (is_array($abortData)) {
            $utteranceIds = [];
            if (isset($abortData["utterance_ids"]) && is_array($abortData["utterance_ids"])) {
                foreach ($abortData["utterance_ids"] as $utteranceId) {
                    $utteranceId = trim((string)$utteranceId);
                    if ($utteranceId === "") {
                        continue;
                    }
                    $utteranceIds[$utteranceId] = $utteranceId;
                }
            }

            if (!empty($utteranceIds)) {
                \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->abortInFlightChat(synthGetInFlightChatDeliveryStates(), array_values($utteranceIds));
            }
        }

        $MUST_END=true;

    }

    // Speech receipt: binds the spoken line to its chat row, audience and spatial data.
    private static function speechReceipt(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        error_reporting(E_ALL);
        $speech = json_decode($gameRequest[3], true);
       
        // error_log(print_r($speech,true));
        if (is_array($speech)) {
            $contextEvents = \Synth\Core\DbManager\Dao\ContextEventDao::current($db);
            $speechSpeaker = isset($speech["speaker"]) ? trim((string)$speech["speaker"]) : "";
            $speechListener = isset($speech["listener"]) ? trim((string)$speech["listener"]) : "";
            $speechUtteranceId = isset($speech["utterance_id"]) ? trim((string)$speech["utterance_id"]) : "";
            $audiblePeople = [];
            if (isset($speech["companions"]) && is_array($speech["companions"])) {
                foreach ($speech["companions"] as $companionName) {
                    $companionName = trim((string)$companionName);
                    if ($companionName === "") {
                        continue;
                    }
                    appendUniqueActorName($audiblePeople, $companionName);
                }
            }
            if ($speechSpeaker !== "") {
                appendUniqueActorName($audiblePeople, $speechSpeaker);
            }
            $companionsReformatStr = normalizePeoplePipeList($audiblePeople);

            // Store distance for shouting detection
            $distance = isset($speech["distance"]) ? floatval($speech["distance"]) : 0.0;

            // Store distance globally for context building
            \Synth\Bootstrap::set('LAST_SPEECH_DISTANCE', $distance);

            if (isset($speech["spatial_volume"])) {
                \Synth\Bootstrap::set('LAST_SPEECH_VOLUME', max(0.0, min(1.0, floatval($speech["spatial_volume"]))));
            } else {
                \Synth\Bootstrap::forget('LAST_SPEECH_VOLUME');
            }

            if (isset($speech["spatial_reason"]) && is_string($speech["spatial_reason"])) {
                \Synth\Bootstrap::set('LAST_SPEECH_REASON', trim($speech["spatial_reason"]));
            } else {
                \Synth\Bootstrap::forget('LAST_SPEECH_REASON');
            }

            $topic = isset($speech["debug"]) ? $speech["debug"] : null;
            if (isset($speech["spatial_reason"]) && is_string($speech["spatial_reason"]) && $speech["spatial_reason"] !== "") {
                $spatialTag = "spatial:" . trim($speech["spatial_reason"]);
                $topic = empty($topic) ? $spatialTag : "{$topic}|{$spatialTag}";
            }
            
            \Synth\Core\DbManager\Dao\SpeechDao::current($db)->record(
                array(
                    'ts' => $gameRequest[1],
                    'gamets' => $gameRequest[2],
                    'listener' => $speech["listener"],
                    'speaker' => $speech["speaker"],
                    'speech' => $speech["speech"],
                    'location' => $speech["location"],
                    'companions' => $companionsReformatStr,
                    'sess' => 'pending',
                    'audios' => isset($speech["audios"])?$speech["audios"]:null,
                    'utterance_id' => $speechUtteranceId,
                    'topic' => $topic,
                    'localts' => time()
                )
            );

            $matchedUtteranceRowIds = [];
            if ($speechUtteranceId !== "") {
                foreach ($contextEvents->liveChatRowIdsForUtterance($speechUtteranceId) as $matchedRowId) {
                    $matchedRowId = intval($matchedRowId);
                    if ($matchedRowId > 0) {
                        $matchedUtteranceRowIds[] = $matchedRowId;
                    }
                }
                $matchedUtteranceRowIds = array_values(array_unique($matchedUtteranceRowIds));
            }

            // Plugin-authoritative mode: _speech companions are the source of truth for
            // actor-originated audience scope. For direct NPC replies to player prompts,
            // we temporarily inherit the latest player-scoped audience as SOT until fresh
            // spatial truth is available for that reply.
            $playerName = \Synth\Bootstrap::has('PLAYER_NAME') ? trim((string)\Synth\Bootstrap::config("PLAYER_NAME")) : "";
            $normalizedPlayerName = normalizeActorNameForComparison($playerName);
            $normalizedSpeechSpeaker = normalizeActorNameForComparison($speechSpeaker);
            $normalizedSpeechListener = normalizeActorNameForComparison($speechListener);
            $appendAudienceName = function (&$names, $actorName) {
                $actorName = trim((string)$actorName);
                if ($actorName === "") {
                    return;
                }
                if (normalizeActorNameForComparison($actorName) === "unknown") {
                    return;
                }
                appendUniqueActorName($names, $actorName);
            };
            $isPlayerSpeech = ($normalizedSpeechSpeaker !== "" && $normalizedPlayerName !== "" &&
                               $normalizedSpeechSpeaker === $normalizedPlayerName);
            $isNpcReplyToPlayer = (!$isPlayerSpeech && $normalizedPlayerName !== "" &&
                                   $normalizedSpeechListener === $normalizedPlayerName);
            $speechGamets = intval($gameRequest[2]);
            $payloadCompanionCount = (isset($speech["companions"]) && is_array($speech["companions"])) ? count($speech["companions"]) : 0;
            $hasSpatialReason = isset($speech["spatial_reason"]) && trim((string)$speech["spatial_reason"]) !== "";
            $hasSpatialVolume = array_key_exists("spatial_volume", $speech);
            $hasAuthoritativeSpeechAudience = ($payloadCompanionCount > 0 && ($hasSpatialReason || $hasSpatialVolume));
            $audiblePeoplePipe = $companionsReformatStr;
            if ($audiblePeoplePipe === "") {
                $failClosedPeople = [];
                $appendAudienceName($failClosedPeople, $speechListener);
                $appendAudienceName($failClosedPeople, $speechSpeaker);
                $audiblePeoplePipe = normalizePeoplePipeList($failClosedPeople);
            }

            if ($audiblePeoplePipe !== "") {
                // _speech no longer mutates eventlog.people. It only marks matching rows as spoken.
                if (!$isPlayerSpeech && $speechSpeaker !== "") {
                    $chatRowId = 0;
                    $rowsToUpdate = $matchedUtteranceRowIds;
                    $matchesSpeechListener = function ($chatData) use ($speechListener) {
                        if ($speechListener === "") {
                            return true;
                        }

                        $chatTargetMeta = extractTalkTargetMetadata($chatData);
                        if (!$chatTargetMeta["hasExplicitTarget"]) {
                            return true;
                        }
                        if ($chatTargetMeta["isBroadcast"]) {
                            return false;
                        }
                        if (!empty($chatTargetMeta["targets"])) {
                            return talkTargetsIncludeName($chatTargetMeta["targets"], $speechListener);
                        }
                        return false;
                    };

                    if (!empty($rowsToUpdate)) {
                        $rowsToUpdate = array_values(array_unique(array_map('intval', $rowsToUpdate)));
                        rsort($rowsToUpdate);
                        $chatRowId = intval($rowsToUpdate[0]);
                    } else {
                        // Fast path: same gamets linkage if available.
                        $sameGametsChatRows = $contextEvents->liveChatRowsBySpeakerAtGamets($speechGamets, $speechSpeaker, 40);
                        foreach ((array)$sameGametsChatRows as $sameRow) {
                            $sameRowId = intval($sameRow["rowid"] ?? 0);
                            $sameData = isset($sameRow["data"]) ? (string)$sameRow["data"] : "";
                            if ($sameRowId <= 0 || $sameData === "") {
                                continue;
                            }
                            if (!$matchesSpeechListener($sameData)) {
                                continue;
                            }
                            $rowsToUpdate[] = $sameRowId;
                        }
                        if (!empty($rowsToUpdate)) {
                            $rowsToUpdate = array_values(array_unique(array_map('intval', $rowsToUpdate)));
                            rsort($rowsToUpdate);
                            $chatRowId = intval($rowsToUpdate[0]);
                        }
                    }

                    if ($chatRowId <= 0) {
                        $recentChatRows = $contextEvents->recentLiveChatRowsBySpeaker($speechSpeaker, time() - 180, 60);

                        $expectedSpeech = normalizeDialogTextForComparison($speech["speech"] ?? "");
                        $bestChatRowId = 0;
                        $bestChatGamets = 0;
                        $bestScore = -1;
                        foreach ((array)$recentChatRows as $chatRow) {
                            $chatData = isset($chatRow["data"]) ? (string)$chatRow["data"] : "";
                            if ($chatData === "") {
                                continue;
                            }

                            $chatSpeaker = extractSpeakerNameFromChatEvent($chatData);
                            if (normalizeActorNameForComparison($chatSpeaker) !== normalizeActorNameForComparison($speechSpeaker)) {
                                continue;
                            }

                            $score = 2; // speaker matched
                            $rowGamets = intval($chatRow["gamets"] ?? 0);
                            if ($speechGamets > 0 && $rowGamets === $speechGamets) {
                                $score += 2;
                            }

                            $chatTargetMeta = extractTalkTargetMetadata($chatData);
                            if (!$matchesSpeechListener($chatData)) {
                                continue;
                            }
                            if ($speechListener !== "" && talkTargetsIncludeName($chatTargetMeta["targets"], $speechListener)) {
                                $score += 4;
                            }

                            $chatUtterance = extractCoreUtteranceFromChatEvent($chatData);
                            $chatUtteranceNorm = normalizeDialogTextForComparison($chatUtterance);
                            if ($expectedSpeech !== "" && $chatUtteranceNorm !== "") {
                                if ($chatUtteranceNorm === $expectedSpeech) {
                                    $score += 8;
                                } elseif (
                                    strpos($chatUtteranceNorm, $expectedSpeech) !== false ||
                                    strpos($expectedSpeech, $chatUtteranceNorm) !== false
                                ) {
                                    $score += 4;
                                } else {
                                    // Keep as a weak candidate on speaker/target/gamets match.
                                    // This avoids dropping to strict participant-only rows when text
                                    // normalization diverges slightly between chat and speech payloads.
                                    $score += 1;
                                }
                            }

                            if ($score > $bestScore) {
                                $bestScore = $score;
                                $bestChatRowId = intval($chatRow["rowid"] ?? 0);
                                $bestChatGamets = $rowGamets;
                            }
                            if ($bestScore >= 12) {
                                break;
                            }
                        }

                        if ($bestChatRowId > 0) {
                            $chatRowId = $bestChatRowId;
                            $groupRowIds = [];
                            foreach ((array)$recentChatRows as $groupRow) {
                                $groupRowId = intval($groupRow["rowid"] ?? 0);
                                $groupGamets = intval($groupRow["gamets"] ?? 0);
                                $groupData = isset($groupRow["data"]) ? (string)$groupRow["data"] : "";
                                if ($groupRowId <= 0 || $groupData === "") {
                                    continue;
                                }
                                if ($bestChatGamets > 0 && $groupGamets !== $bestChatGamets) {
                                    continue;
                                }

                                $groupSpeaker = extractSpeakerNameFromChatEvent($groupData);
                                if (normalizeActorNameForComparison($groupSpeaker) !== normalizeActorNameForComparison($speechSpeaker)) {
                                    continue;
                                }
                                if (!$matchesSpeechListener($groupData)) {
                                    continue;
                                }
                                $groupRowIds[] = $groupRowId;
                            }

                            if (empty($groupRowIds)) {
                                $groupRowIds[] = $bestChatRowId;
                            }
                            $rowsToUpdate = array_values(array_unique(array_map('intval', $groupRowIds)));
                            rsort($rowsToUpdate);
                        }
                    }

                    if ($chatRowId > 0) {
                        if (empty($rowsToUpdate)) {
                            $rowsToUpdate = [intval($chatRowId)];
                        }

                        foreach ($rowsToUpdate as $rowIdToUpdate) {
                            if ($rowIdToUpdate <= 0) {
                                continue;
                            }
                            $contextEvents->setLiveChatDeliveryState($rowIdToUpdate, 'spoken');
                        }
                    }
                } elseif (!empty($matchedUtteranceRowIds)) {
                    foreach ($matchedUtteranceRowIds as $matchedRowId) {
                        if ($matchedRowId <= 0) {
                            continue;
                        }
                        $contextEvents->setLiveChatDeliveryState($matchedRowId, 'spoken');
                    }
                }
            }
        } else {
            \Logger::error(__FILE__." data was not an array");

        }
        $MUST_END=true;
    }

    // The model slot toggle.
    private static function toggleModel(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

    
        $newModel=DMtoggleModel();
        if (function_exists('synth_buffer_command_response_line')) {
            synth_buffer_command_response_line((string)\Synth\Bootstrap::config("SYNTH_NAME"), "ToggleModel", ["model" => $newModel]);
        } else {
            \Logger::warn("[actions] ToggleModel requested before JSON response buffer was available");
        }

        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
            array(
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'type' => "togglemodel",
                'data' => $newModel,
                'sess' => 'pending',
                'localts' => time(),
                'people' => self::resolvePeopleForIncomingEvent("togglemodel", $newModel)
            )
        );

        $MUST_END=true;

    }

    // A quest update: logs it and may flag a Narrator quest comment.
    private static function quest(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        //13333334
        if (($gameRequest[2]>13333334)||($gameRequest[2]<13333332)) {  // ?? How this works.
            
            if (strpos($gameRequest[3],'New quest ""')) {
              // plugin couldn't get quest name  
                $MUST_END=true;
            } else if (stripos($gameRequest[3],'Storyline Tracker')!==false) {
                // SYNTH internal quest tracker entries are not gameplay quest events.
                $MUST_END=true;

        } else {
                logEvent($gameRequest);
                
            }
        } else
            $MUST_END=true;
        /*
        if (isset(\Synth\Bootstrap::config("FEATURES")["MISC"]["QUEST_COMMENT"]))
            if (\Synth\Bootstrap::config("FEATURES")["MISC"]["QUEST_COMMENT"]===false)
                $MUST_END=true;
        */
        // Check if quest comments are enabled for narrator
        try {
            $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            
            if ($narrator->getBool('enabled', true) && $narrator->getBool('quest_comment_enabled', false)) {
                $questCommentChance = $narrator->getInt('quest_comment_chance', 10);
                $randomChance = random_int(1, 100);
                
                if ($randomChance > $questCommentChance) {
                    $MUST_END = true;
                } else {
                    // Chance check passed, now check cooldown
                    $cooldownMinutes = $narrator->getInt('quest_comment_cooldown', 3);
                    $cooldownSeconds = $cooldownMinutes * 60;
                    
                    // Fetch last quest comment timestamp
                    $lastQuestCommentTs = ['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'QUEST_COMMENT_LAST_TIMESTAMP')];
                    $currentTime = time();
                    
                    $canTrigger = true;
                    if ($lastQuestCommentTs && isset($lastQuestCommentTs['value'])) {
                        $timeSinceLastComment = $currentTime - intval($lastQuestCommentTs['value']);
                        if ($timeSinceLastComment < $cooldownSeconds) {
                            $canTrigger = false;
                            \Logger::info("Quest comment on cooldown. {$timeSinceLastComment}s since last, need {$cooldownSeconds}s");
                        }
                    }
                    
                    if (!$canTrigger) {
                        $MUST_END = true;
                    } else {
                        // Queue the event in eventlog so it shows up in context
                        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
                            array(
                                'ts' => $gameRequest[1],
                                'gamets' => $gameRequest[2],
                                'type' => 'narrator_quest_comment',
                                'data' => $gameRequest[3],
                                'sess' => 'complete', // Mark as complete so it doesn't get processed again
                                'localts' => $currentTime,
                                'people' => self::resolvePeopleForIncomingEvent('narrator_quest_comment', $gameRequest[3] ?? "")
                            )
                        );
                        
                        // Update timestamp for successful quest comment
                        \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', "QUEST_COMMENT_LAST_TIMESTAMP", $currentTime);
                        
                        // Store flag to trigger narrator after init processing
                        \Synth\Bootstrap::set('TRIGGER_NARRATOR_QUEST_COMMENT', true);
                        
                        \Logger::info("Narrator quest comment will be triggered");
                    }
                }
            } else {
                $MUST_END = true;
            }
        } catch (\Exception $e) {
            \Logger::warn("Could not check narrator quest comment settings: " . $e->getMessage());
            $MUST_END = true;
        }
    }

    // A line the game asks to be spoken as is.
    private static function justSay(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        returnLines([trim($gameRequest[3])]);
        
        $MUST_END=true;
        
    }

    // The player died: restores the last save's state.
    private static function playerDied(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        
        // Timeline Break autosnapshot: detect large rollback and snapshot before pruning
        try {
            $prevGamets = DataLastKnownGameTS();
            $incomingGamets = intval($gameRequest[2]);
            $snapshotId = timeline_break_snapshot_if_needed($prevGamets, $incomingGamets);
            if ($snapshotId > 0) {
                \Logger::info("TimelineBreak: Created snapshot id {$snapshotId} prior to death rollback prune");
            }
        } catch (\Exception $e) {
            \Logger::warn("TimelineBreak: Snapshot attempt (playerdied) failed: ".$e->getMessage());
        }

        $turnEvents=new \Synth\Core\DbManager\Dao\TurnEventsDao($db);
        $lastSaveHistory=$turnEvents->lastSaveMarker();
        if (isset($lastSaveHistory[0]["ts"])) {
            $lastSave=$lastSaveHistory[0]["ts"];

            $turnEvents->deleteEventsAfter($lastSave);

            $turnEvents->deleteSpeechAfter($lastSave);

            if (\Synth\Bootstrap::config("FEATURES")["MEMORY_EMBEDDING"]["ENABLED"]) {
                foreach ($turnEvents->summaryMemoriesAfter($lastSave) as $memoryRow) {
                    deleteElement($memoryRow["uid"]);
                }
            }
            $turnEvents->deleteMemoriesAfter($lastSave);

            //die(print_r($gameRequest,true));
            $turnEvents->markDialogueResponsesUnsent();
            (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
                array(
                    'ts' => $gameRequest[1],
                    'gamets' => $gameRequest[2],
                    'type' => $gameRequest[0],
                    'data' => $gameRequest[3],
                    'sess' => 'pending',
                    'localts' => time(),
                    'people' => self::resolvePeopleForIncomingEvent($gameRequest[0], $gameRequest[3] ?? "")
                )
            );
        }
        
        
        $MUST_END=true;
        
    }

    // A setting change from the game. Returns false where comm.php returned early (non-JSON payload, mode change).
    private static function setconf(TurnContext $turn, &$MUST_END): bool
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        // logEvent($gameRequest);

        $rawSetconfPayload = trim((string)($gameRequest[3] ?? ""));
        $decodedSetconf = is_string($gameRequest[3] ?? null) ? json_decode($gameRequest[3], true) : null;
        if (is_array($decodedSetconf)) {
            $vars = [
                trim(strval($decodedSetconf["setting"] ?? $decodedSetconf["id"] ?? $decodedSetconf["key"] ?? "")),
                trim(strval($decodedSetconf["value"] ?? "")),
            ];
            if (($vars[0] ?? "") === "" && !empty($decodedSetconf["synth_mode"])) {
                $vars[0] = "synth_mode";
                $vars[1] = trim(strval($decodedSetconf["synth_mode"]));
            }
        } elseif (strpos($rawSetconfPayload, "@") !== false) {
            $rawParts = explode("@", $rawSetconfPayload, 2);
            $vars = [
                trim((string)($rawParts[0] ?? "")),
                trim((string)($rawParts[1] ?? "")),
            ];
        } else {
            \Logger::warn("Ignoring non-JSON setconf payload");
            $MUST_END=true;
            return false;
        }
        if ($vars[0]=="synth_context_mode") {
            $cRw=['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $vars[0])];
            $vars[1]=(isset($cRw["value"])&&$cRw["value"]=="1")?"0":"1";
            synthQueueCommandResponse(
                "rolemaster",
                "DebugNotification",
                ["message" => "Focus on Chat mode ".($vars[1] ? "enabled" : "disabled")]
            );
        } else if ($vars[0]=="synth_mode") {
            $mode = strtoupper(trim((string)($vars[1] ?? "STANDARD")));
            $modeLabels = [
                "STANDARD" => "Standard",
                "WHISPER" => "Whisper",
                "CLOSE" => "Close",
                "SHOUT" => "Shout",
                "NARRATOR" => "Narrator",
                "DIRECTOR" => "Director",
                "INJECTION_LOG" => "Inject Event",
                "INJECTION_CHAT" => "Inject & Chat",
                "CHEATMODE" => "Cheat Mode",
            ];
            if (!isset($modeLabels[$mode])) {
                \Logger::warn("Invalid synth_mode requested: ".$vars[1]);
                $mode = "STANDARD";
            }
            // The global mode shares the audience gate and reset with every other mode writer, never the generic upsert.
            require_once dirname(__DIR__, 2).'/managers/ContextManager/Native/synth_control.php';
            try {
                synth_control_write_global_mode($db, $mode);
            } catch (\Throwable $error) {
                \Logger::error("Mode change failed: ".$error->getMessage());
            }
            $MUST_END=true;
            return false;
        } else if ($vars[0]=="synth_profile_model") {
            $slot = isset($vars[1]) ? intval($vars[1]) : 1;
            $slot = max(1, min(4, $slot));
            $vars[1] = (string)$slot;
            $slotLabels = [
                1 => "Standard",
                2 => "Fast",
                3 => "Powerful",
                4 => "Experimental",
            ];
            synthQueueCommandResponse(
                "rolemaster",
                "DebugNotification",
                ["message" => "LLM profile: ".$slotLabels[$slot]]
            );
        } else if ($vars[0]=="synth_renamenpc") {
            // Convert signed to unsigned using bitwise AND
            $unsignedInt = ($vars[3]+0) & 0xFFFFFFFF;
            // Represent as 8-digit zero-padded hex with 0x prefix
            $unsignedIntHex = '0x' . strtoupper(str_pad(dechex($unsignedInt), 8, '0', STR_PAD_LEFT));
                
            $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
            $oldNpcData=$npcMaster->getByName($vars[1]);
            $newNpcData=$npcMaster->getByName($vars[2]);
            
            if (!$newNpcData) {
                createProfile($vars[2]);
                $newNpcData=$npcMaster->getByName($vars[2]);
            }

            $npcMaster->renameNPC($vars[1],$vars[2]);

                synthQueueCommandResponse(
                    "rolemaster",
                    "RenameNPC",
                    [
                        "refid" => $unsignedIntHex,
                        "name" => (new \Synth\Core\DbManager\Dao\TurnEventsDao($db))->escapedName($vars[2]),
                    ]
                );
                
            }
            

            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $vars[0], $vars[1]);
        
        
        $MUST_END=true;
        
        return true;
    }

    // The player saved: backs up every NPC's state.
    private static function infoSave(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

    
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'INFOSAVE', "Backup all profiles");
        logEvent($gameRequest);

        $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
        $npcMaster->backupAllNpcs($gameRequest[2]);
        $MUST_END=true;
        
    }

    // Other info_* event rows.
    private static function info(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

    
        logEvent($gameRequest);

        $MUST_END=true;

    }

    // A Narrator profile refresh.
    private static function updateNarratorProfile(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        \Logger::info("updateprofile_narrator: Direct narrator dynamic profile update requested");
        synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "Updating The Narrator dynamic profile..."]);
        
        try {
            $success = processNarratorDynamicProfile($db);
            if ($success) {
                synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator dynamic profile updated."]);
                \Logger::info("updateprofile_narrator: Successfully updated The Narrator dynamic profile");
            } else {
                synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator dynamic profile update failed."]);
                \Logger::warn("updateprofile_narrator: Failed to update The Narrator dynamic profile");
            }
        } catch (\Throwable $e) {
            synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator dynamic profile update failed."]);
            \Logger::error("updateprofile_narrator: Error updating The Narrator dynamic profile: " . $e->getMessage());
        }
        
        terminate();
        
    }

    // The batch profile refresh of the nearby NPCs.
    private static function updateProfilesBatch(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        // Async batch processing for timer-based dynamic profile updates.
        // Native v2 additionally retains the immutable request owner and canonical profile links.
        
        if (!isset($gameRequest[3]) || empty($gameRequest[3])) {
            \Logger::debug("updateprofiles_batch_async: No NPCs provided");
            die();
        }
        
        $decodedProfilePayload = is_string($gameRequest[3] ?? null) ? json_decode($gameRequest[3], true) : null;
        if (!is_array($decodedProfilePayload) || !isset($decodedProfilePayload["npcs"]) || !is_array($decodedProfilePayload["npcs"])) {
            \Logger::warn("updateprofiles_batch_async: Ignoring non-JSON profile update payload");
            die();
        }
        $npcList = $decodedProfilePayload["npcs"];
        $enabledNPCs = [];
        
        // Native v2 keys are stable actor bindings re-derived from the claimed request, never display names.
        $nativeBindings = null;
        $requestEvent = \Synth\Bootstrap::requestEvent()['json'] ?? [];
        if (($requestEvent['protocol_version'] ?? 1) === 2) {
            $nativeBindings = [];
            try {
                if (empty(\Synth\Bootstrap::claimedRequest()) || ($requestEvent['type'] ?? '') !== 'profile_refresh') {
                    throw new \LogicException('Native profile eligibility requires its claimed profile refresh.');
                }
                require_once(\Synth\Bootstrap::enginePath() . "/workers/Profiles/Native/synth_profile_scope.php");
                synth_protocol_assert_request_active();
                $nativeBindings = synth_profile_refresh_bindings(\Synth\Bootstrap::db(), $requestEvent, true);
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $e) {
                \Logger::error("updateprofiles_batch_async: Native profile bindings unavailable: " . $e->getMessage());
                synth_buffer_command_response_line("The Narrator", "DebugNotification", [
                    "message" => "Unable to queue dynamic profile updates.",
                ]);
                terminate();
            }
        }

        \Logger::info("updateprofiles_batch_async: Checking " . count($npcList) . " NPCs for enabled dynamic profiles");
        
        // First pass: quickly check which NPCs have DYNAMIC_PROFILE enabled
        foreach ($npcList as $npcName) {
            $npcName = trim($npcName);
            if (empty($npcName)) continue;
            if ($nativeBindings !== null && !isset($nativeBindings[$npcName])) {
                \Logger::warn("updateprofiles_batch_async: Skipping unbound native profile key");
                continue;
            }
            
            // Handle The Narrator separately
            if ($npcName === "The Narrator") {
                $narrator = new \Synth\Core\DbManager\Settings\Narrator();
                
                // Check if narrator has dynamic profile enabled
                if ($narrator->getBool('dynamic_profile', false)) {
                    $enabledNPCs[] = $npcName;
                    \Logger::debug("updateprofiles_batch_async: The Narrator has dynamic profile enabled");
                }
                continue;
            }
            
            // Check if profile exists for this NPC
            if ($nativeBindings !== null) {
                $binding = $nativeBindings[$npcName];
                $npcData = empty($binding['narrator']) ? (new \Synth\Core\DbManager\Dao\TurnEventsDao(\Synth\Bootstrap::db()))
                    ->boundNpc($binding['npc_id'] ?? 0, $binding['actor_identity_id'] ?? 0) : null;
            } else {
                $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
                $npcData=$npcMaster->getByName($npcName);
            }
            if (!$npcData) {
                continue;
            }
            
            // Check if DYNAMIC_PROFILE is enabled for this NPC
            $isDynamicEnabled = $npcData["dynamic_profile"] ?? \Synth\Bootstrap::config("DYNAMIC_PROFILE") ?? false;

            // Check  if DYNAMIC_PROFILE is enabled for NPC's profile.
            $profile=new \Synth\Core\DbManager\Characters\CoreProfile();
            $currentProfileData=$profile->getById($npcData["profile_id"]);
            $profile_metadata=json_decode($currentProfileData["metadata"] ?? "",true);
            if (!is_array($profile_metadata)) {
                $profile_metadata = [];
            }
            if (!empty($profile_metadata["DYNAMIC_PROFILE_ENABLED"]))
                $isDynamicEnabled=true;
            

            if ($isDynamicEnabled) {
                $enabledNPCs[] = $npcName;
            }
        }
        
        $enabledCount = count($enabledNPCs);
        
        // Persist work before acknowledging it; the service manager drains the queue.
        if ($enabledCount > 0) {
            try {
                $queueId = queueDynamicProfileBatch($enabledNPCs, $gameRequest);
                synth_buffer_command_response_line("The Narrator", "DebugNotification", [
                    "message" => "Updating $enabledCount dynamic profile" . ($enabledCount == 1 ? "" : "s") . "...",
                ]);
                \Logger::info("updateprofiles_batch_async: Queued $enabledCount profiles as $queueId: " . implode(', ', $enabledNPCs));
            } catch (\Throwable $e) {
                \Logger::error("updateprofiles_batch_async: Failed to queue profiles: " . $e->getMessage());
                synth_buffer_command_response_line("The Narrator", "DebugNotification", [
                    "message" => "Unable to queue dynamic profile updates.",
                ]);
            }
        } else {
            \Logger::info("updateprofiles_batch_async: No profiles to update - none had DYNAMIC_PROFILE enabled");
        }

        terminate();
        
    }

    // The player starts waiting.
    private static function waitStart(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        
        if (isset($gameRequest[3]) && $gameRequest[3]) {
            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', "last_waitstart", $gameRequest[2]);
        }
        
        // AUTO_DIARY functionality - trigger diary entries for nearby NPCs with auto_diary_enabled
        \Logger::info("WAITSTART event: Processing auto-diary for nearby NPCs");
        processAutoDiary($gameRequest, "waitstart");
        
        $MUST_END=true;
        
        
    }

    // The player goes to sleep.
    private static function goodnight(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        // Log the goodnight event
        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
            array(
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'type' => $gameRequest[0],
                'data' => isset($gameRequest[3]) ? $gameRequest[3] : '',
                'sess' => 'pending',
                'localts' => time(),
                'people' => self::resolvePeopleForIncomingEvent($gameRequest[0], $gameRequest[3] ?? "")
            )
        );
        
        // AUTO_DIARY functionality - trigger diary entries for nearby NPCs with auto_diary_enabled
        \Logger::info("GOODNIGHT event: Processing auto-diary for nearby NPCs");
        processAutoDiary($gameRequest, "goodnight");
        
        $MUST_END=true;
        
        
    }

    // The player stops waiting: logs the time that passed.
    private static function waitStop(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        $lastgameTs=['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'last_waitstart')];
        
        $elapsed=($gameRequest[2]-$lastgameTs["value"])* 0.0000024;
        (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent(
            array(
                'ts' => $gameRequest[1],
                'gamets' => $gameRequest[2],
                'type' => "info_timeforward",
                'data' => "$elapsed hours have passed. Current date/time: ".convert_gamets2fallout_long_date($gameRequest[2]),
                'sess' => 'pending',
                'localts' => time(),
                'people' => self::resolvePeopleForIncomingEvent("info_timeforward", "$elapsed hours have passed. Current date/time: ".convert_gamets2fallout_long_date($gameRequest[2]))
            )
        );

        $MUST_END=true;
        
        
    }

    // A manual Narrator diary request.
    private static function diaryNarrator(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        \Logger::info("diary_narrator: Direct narrator diary request received");
        
        if (empty(\Synth\Bootstrap::config('NARRATOR_DIARY_ENABLED'))) {
            synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "Narrator diary is disabled."]);
            \Logger::warn("diary_narrator: Narrator diary is disabled");
            terminate();
        }
        
        synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator is writing a diary entry..."]);
        
        try {
            $success = generateFollowerDiary("The Narrator", $gameRequest, "manual_narrator");
            if (!$success) {
                synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator diary update failed."]);
                \Logger::warn("diary_narrator: Failed to generate narrator diary entry");
            } else {
                \Logger::info("diary_narrator: Successfully generated narrator diary entry");
            }
        } catch (\Throwable $e) {
            synth_buffer_command_response_line("The Narrator", "DebugNotification", ["message" => "The Narrator diary update failed."]);
            \Logger::error("diary_narrator: Error generating narrator diary entry: " . $e->getMessage());
        }
        
        terminate();
        
    }

    // A manual player diary request.
    private static function diaryPlayer(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        \Logger::info("diary_player: Direct player diary request received");
        
        if (!isPlayerDiaryEnabled()) {
            $playerName = \Synth\Bootstrap::has('PLAYER_NAME') && trim((string)\Synth\Bootstrap::config("PLAYER_NAME")) !== ''
                ? trim((string)\Synth\Bootstrap::config("PLAYER_NAME"))
                : "Player";
            synth_buffer_command_response_line($playerName, "DebugNotification", ["message" => $playerName . " diary is disabled."]);
            \Logger::warn("diary_player: Player diary is disabled");
            terminate();
        }
        
        if (!class_exists(\Synth\Core\DbManager\Settings\Player::class)) {
            }
        $player = new \Synth\Core\DbManager\Settings\Player();
        $playerName = getConfiguredPlayerDiaryName($player);
        
        synth_buffer_command_response_line($playerName, "DebugNotification", ["message" => "Writing diary entry for " . $playerName]);
        
        try {
            $success = generatePlayerDiary($gameRequest, "manual_player");
            if (!$success) {
                synth_buffer_command_response_line($playerName, "DebugNotification", ["message" => $playerName . " diary update failed."]);
                \Logger::warn("diary_player: Failed to generate player diary entry");
            } else {
                \Logger::info("diary_player: Successfully generated player diary entry");
            }
        } catch (\Throwable $e) {
            synth_buffer_command_response_line($playerName, "DebugNotification", ["message" => $playerName . " diary update failed."]);
            \Logger::error("diary_player: Error generating player diary entry: " . $e->getMessage());
        }
        
        terminate();
        
    }

    // A manual diary request for every nearby NPC.
    private static function diaryNearby(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        // Process diary entries for all nearby NPCs (not just followers)
        processNearbyDiary($gameRequest, "manual_nearby");
        
        $MUST_END=true;
        
        
    }

    // Assigns the active NPC to a profile slot.
    private static function assignProfile(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        // logEvent($gameRequest);

        $activeProfile = function_exists('synthRuntimeGetActiveProfile') ? synthRuntimeGetActiveProfile() : null;
        if ($activeProfile !== null) {
            $npcMaster=new \Synth\Core\DbManager\Characters\NpcMaster();
            $currentNpcData=$npcMaster->getByMD5($activeProfile);
            $profileMgr=new \Synth\Core\DbManager\Characters\CoreProfile();
            $profileData=$profileMgr->getBySlot($gameRequest[3]);
            if (is_array($currentNpcData)) {
                $currentNpcData["profile_id"]=$profileData["id"];
                $npcMaster->updateByArray($currentNpcData);
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'CORE SYSTEM', "<{$currentNpcData["npc_name"]}> asigned to slot <{$profileData["label"]}>");
                
            } else {
                \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'CORE SYSTEM', "No valid NPC found {$activeProfile}");
            }
        } else {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'CORE SYSTEM', "No valid profile specified");
        }
        
        $MUST_END=true;
        
        
    }

    // A race change row.
    private static function switchRace(TurnContext $turn, &$MUST_END): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        
        logEvent($gameRequest);
        
        $MUST_END=true;
        
        
    }

    // Turns the request into a Narrator welcome or quest comment when the event flagged one ($flag): the request goes on
    // to the model with the Narrator's profile active, or ends when the Narrator has no profile.
    private static function triggerNarrator(TurnContext $turn, &$MUST_END, string $flag, string $type, string $warning): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        if (\Synth\Bootstrap::has($flag) && \Synth\Bootstrap::config($flag)) {
            // Change the request type so main.php processes it
            $gameRequest[0] = $type;
            $MUST_END = false; // Don't end, continue to main.php
            
            // Load narrator profile
            $narrator = new \Synth\Core\DbManager\Settings\Narrator();
            
            // Get narrator profile ID
            $narratorProfileId = $narrator->getProfileId();
            if (!$narratorProfileId) {
                // Try to find The Narrator profile
                $narratorProfile = ['id' => \Synth\Core\DbManager\Dao\ProfileDao::current($db)->findIdByName('The Narrator')];
                if ($narratorProfile && isset($narratorProfile['id'])) {
                    $narratorProfileId = $narratorProfile['id'];
                }
            }
            
            if ($narratorProfileId) {
                if (function_exists('synthRuntimeSetActiveProfile')) {
                    synthRuntimeSetActiveProfile($narratorProfileId);
                } else {
                    \Synth\Bootstrap::set('active_profile', $narratorProfileId);
                }
            } else {
                \Logger::warn($warning);
                $MUST_END = true;
            }
        }
    }
}

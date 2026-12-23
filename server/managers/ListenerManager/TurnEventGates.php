<?php

namespace Synth\Managers\ListenerManager;

use Synth\Managers\DialogueManager\TurnContext;

// The event gates of an admitted legacy dialogue turn, after the profile has loaded: the request field clean-up, the
// diary cooldown, the event-only log rows (which end the request), the bored event redirect and the combat bark
// cooldown. Moved unchanged from main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnEventGates
{
    public static function apply(TurnContext $turn): void
    {
        $gameRequest = &$turn->gameRequest;

        foreach ($gameRequest as $i => $ele) {
            $gameRequest[$i] = trim(preg_replace('/\s\s+/', ' ', preg_replace('/\'/m', "'", $ele)));
            //$gameRequest[$i] = trim(preg_replace('/\s\s+/', ' ', preg_replace('/\'/m', "''", $ele)));
            $gameRequest[$i]=strtr($gameRequest[$i],["#SYNTH_NPC1#"=>\Synth\Bootstrap::config("SYNTH_NAME")]);
        }

        if ($gameRequest[0]=="diary") {
            $resolvedDiaryConnector = function_exists('synthResolveDiaryConnectorName')
                ? synthResolveDiaryConnectorName()
                : (\Synth\Bootstrap::config("CONNECTORS_DIARY") ?? '');
            if (!empty($resolvedDiaryConnector)) {
                \Synth\Bootstrap::set('CURRENT_CONNECTOR', $resolvedDiaryConnector);
            }

            // Add configurable cooldown for diary events to prevent spam (per NPC)
            $diaryCooldownPeriod = \Synth\Bootstrap::has('DIARY_COOLDOWN') ? intval(\Synth\Bootstrap::config("DIARY_COOLDOWN")) : 30;

            // Create a per-NPC cooldown key using the current NPC's name
            $npcName = preg_replace('/[^a-zA-Z0-9_]/', '_', \Synth\Bootstrap::config("SYNTH_NAME"));
            $cooldownKey = "DIARY_LAST_TIMESTAMP_" . $npcName;

            // Fetch the last diary trigger timestamp for this specific NPC
            $diaryRecord = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $cooldownKey));

            // Check if the timestamp exists in the database
            if (!empty($diaryRecord)) {
                $lastTrigger = (int) $diaryRecord[0]['value'];
                $timeElapsed = time() - $lastTrigger;

                if ($timeElapsed < $diaryCooldownPeriod) {
                    // Cooldown is still active for this NPC, exit
                    \Logger::info(("DIARY is on cooldown for " . \Synth\Bootstrap::config('SYNTH_NAME') . ". Try again in ") . ($diaryCooldownPeriod - $timeElapsed) . " seconds.");
                    terminate();
                }
            }

            // Update the timestamp in the database for this specific NPC
            $currentTimestamp = time();
            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, $currentTimestamp);
        }


        // Exit if only a event info log.
        // Optional events

        if (in_array($gameRequest[0],["info","chatme","chat","infoaction","death","itemfound",
            "travelcancel","infoplayer","status_msg","util_npcname","itempickup"])) {
            $gameRequest[3]=isset($gameRequest[3])?$gameRequest[3]:"";
            if ($gameRequest[0] == 'infoplayer') {
                // infoplayer format: level:{},name:"{}",race:"{}",gender:"{}"
                synthMaybeSyncPlayerNameFromGamePayload($gameRequest[3]);
            }

            logEvent($gameRequest);
            terminate();
        }

        // Check if the gameRequest matches specific types
        if (in_array($gameRequest[0], ["playerinfo", "newgame"])) {
            synthMaybeSyncPlayerNameFromGamePayload($gameRequest[3] ?? '');
            logEvent($gameRequest);
            terminate();
        }


        // Fake entry to mark time passing when bored event
        if (in_array($gameRequest[0],["bored"])) {
            //Loggar::trace(" bored event - exec trace"); // debug
            if ((($gameRequest[2] ?? 0)-GetLastSpeechTs()) > 416667) { // 1/0.0000024 = 416667
                $localGameRequest=$gameRequest;
                $localGameRequest[0]="infoaction";
                    $localGameRequest[3].=". (Time passes without anyone in the group talking) ";
                logEvent($localGameRequest);
            }

            if (!empty(\Synth\Bootstrap::config('SYNTH_AMBIENT_NPC_EXCHANGE'))) {
                // The owned native origin stays in this request and uses its captured NPC pair.
            } elseif (!empty(\Synth\Bootstrap::config('NARRATOR_BORED_EVENT_ACTIVE'))) {
                \Logger::info("[NARRATOR_BORED] Using narrator bored flow");
            } elseif ((\Synth\Bootstrap::has('BORED_EVENT_SERVERSIDE')&&(\Synth\Bootstrap::config("BORED_EVENT_SERVERSIDE")))) {
                if (\Synth\Managers\ContextManager\Spectator::enabled($turn->db)
                    || !(\Synth\Bootstrap::config('CONVERSATIONS_BACKGROUND') ?? true)) {
                    terminate();
                    return;
                }
                $boredPayload = json_decode((string)($gameRequest[3] ?? ''), true);
                $boredPayload = is_array($boredPayload) ? $boredPayload : [];
                $boredSeedActor = trim((string)($boredPayload['actor_name'] ?? $boredPayload['speaker'] ?? ''));
                $boredEligibleActors = is_array($boredPayload['eligible_actors'] ?? null)
                    ? array_values($boredPayload['eligible_actors'])
                    : [];
                $boredPlaythroughId = trim((string)($boredPayload['playthrough_id']
                    ?? $turn->wireEvent['payload']['playthrough_id']
                    ?? $turn->wireEvent['payload']['actor']['playthrough_id']
                    ?? ''));
                if ($boredPlaythroughId === '' && !empty($turn->wireEvent['session_id'])) {
                    $boredPlaythroughId = trim((string)(\Synth\Core\DbManager\Dao\RuntimeSessionDao::current($turn->db)
                        ->playthroughOf(strval($turn->wireEvent['session_id'])) ?? ''));
                }
                \Logger::info(
                    "Redirecting bored event to rolemaster with seed actor '{$boredSeedActor}' and "
                    . count($boredEligibleActors) . " eligible actor(s)"
                );
                $phpCli = PHP_BINDIR . DIRECTORY_SEPARATOR . "php";
                if (!is_file($phpCli) && !is_file($phpCli . ".exe")) {
                    $binaryName = strtolower((string)pathinfo(PHP_BINARY, PATHINFO_FILENAME));
                    $phpCli = (strpos($binaryName, "php") === 0 && is_file(PHP_BINARY))
                        ? PHP_BINARY
                        : "php";
                }
                $managerPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "workers" . DIRECTORY_SEPARATOR . "Legacy" . DIRECTORY_SEPARATOR . "manager.php";
                $command = escapeshellarg($phpCli)
                    . " " . escapeshellarg($managerPath)
                    . " rolemaster instruction " . escapeshellarg("")
                    . " bored " . escapeshellarg($boredSeedActor)
                    . " " . escapeshellarg(json_encode($boredEligibleActors, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                    . " " . escapeshellarg($boredPlaythroughId);
                exec($command, $output, $returnCode);
                if ($returnCode !== 0) {
                    \Logger::warn("Failed to start bored rolemaster request (exit code {$returnCode})");
                }
                terminate();

            }
        }

        // Combat bark event - log as infoaction and apply cooldown
        if (in_array($gameRequest[0],["combatbark"])) {
            // Add configurable cooldown for combat barks to prevent spam (global across all NPCs)
            $combatBarkCooldownPeriod = \Synth\Bootstrap::has('COMBAT_BARK_COOLDOWN') ? intval(\Synth\Bootstrap::config("COMBAT_BARK_COOLDOWN")) : 30;

            // Use a global cooldown key (shared across all NPCs)
            $cooldownKey = "COMBAT_BARK_LAST_TIMESTAMP";

            // Fetch the last combat bark trigger timestamp
            $combatBarkRecord = (static function ($stored) { return $stored === null ? [] : [['value' => $stored]]; })(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', $cooldownKey));

            // Check if the timestamp exists in the database
            if (!empty($combatBarkRecord)) {
                $lastTrigger = (int) $combatBarkRecord[0]['value'];
                $timeElapsed = time() - $lastTrigger;

                if ($timeElapsed < $combatBarkCooldownPeriod) {
                    // Cooldown is still active, exit
                    \Logger::info("COMBAT_BARK is on cooldown. Try again in " . ($combatBarkCooldownPeriod - $timeElapsed) . " seconds.");
                    terminate();
                }
            }

            // Update the timestamp in the database to the current time
            $currentTimestamp = time();
            \Synth\Managers\ConfigManager\ConfigManager::shared()->set('conf', $cooldownKey, $currentTimestamp);

            $localGameRequest=$gameRequest;
            $localGameRequest[0]="infoaction";
            $localGameRequest[3].=(" (" . \Synth\Bootstrap::config('SYNTH_NAME') . " shouts during combat)");
            logEvent($localGameRequest);
        }
    }

    // delete_event (formerly processor/misc.php): removes the recent chat row with the given text and ends the request.
    public static function deleteEvent(TurnContext $turn): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        if (($gameRequest[0] == "delete_event")) {
            // Do this ASAP
            \Synth\Core\DbManager\Dao\ContextEventDao::current($db)->deleteRecentChatContaining((string)$gameRequest[3], time() - 120);
            // audit_log(__FILE__);
            terminate();
        }
    }
}

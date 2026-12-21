<?php

namespace Synth\Managers\ContextManager;

use Synth\Managers\DialogueManager\TurnContext;

// The people, location and party of an admitted legacy turn and its event log row: caches the nearby people,
// location and party, scopes the people to the request's audience (authoritative snapshot, rechat chain, Whisper
// listener or the event's spatial scope), then writes the request's core_context_event row (combat grunts skipped,
// Auto Chat's player row through its own owner). Moved unchanged from main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnPeopleScope
{
    public static function apply(TurnContext $turn): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $startTime = $turn->startTime;
        $synthAutoChat = $turn->autoChat;

        \Logger::phaseStart("pre_llm_cache_resolution", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        if (!\Synth\Bootstrap::has('CACHE_PEOPLE')) {
            \Synth\Bootstrap::set('CACHE_PEOPLE', DataBeingsInCloseRange());
        }
        if (!\Synth\Bootstrap::has('CACHE_LOCATION')) {
            \Synth\Bootstrap::set('CACHE_LOCATION', DataLastKnownLocation());
        }

        if (!\Synth\Bootstrap::has('CACHE_PARTY')) {
            \Synth\Bootstrap::set('CACHE_PARTY', DataGetCurrentPartyConf());
        }

        if (in_array($gameRequest[0],["inputtext_s"]) && synthDecodeAudienceSnapshotField($gameRequest[4] ?? "") === "") {    // Stealth-targeted follower: scope to target NPC only
            \Synth\Bootstrap::set('CACHE_PEOPLE', \Synth\Bootstrap::config("SYNTH_NAME"));
        }
        \Logger::phaseEnd("pre_llm_cache_resolution", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "people_chars" => strlen((string)(\Synth\Bootstrap::config("CACHE_PEOPLE") ?? "")),
            "location_chars" => strlen((string)(\Synth\Bootstrap::config("CACHE_LOCATION") ?? "")),
            "party_chars" => strlen((string)(\Synth\Bootstrap::config("CACHE_PARTY") ?? "")),
        ], "info");

        error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));
        // Scope all incoming events through spatial awareness when possible.
        \Logger::phaseStart("pre_llm_audience_scope", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
        ]);
        $playerInputEventTypes = ["inputtext", "inputtext_s", "narrator_inputtext", "cheatmode"];
        $externalSpeechEventTypes = ["external_comment", "external_reaction"];
        $authoritativeAudienceEventTypes = array_merge($playerInputEventTypes, $externalSpeechEventTypes, ["player_consumed", "vision"]);
        $turnPeopleSnapshotEventTypes = array_merge($playerInputEventTypes, $externalSpeechEventTypes, ["rechat", "vision"]);
        $requestAudienceSnapshot = synthDecodeAudienceSnapshotField($gameRequest[4] ?? "");
        $hasAuthoritativeRequestAudience = (
            in_array($gameRequest[0] ?? "", $authoritativeAudienceEventTypes, true) &&
            $requestAudienceSnapshot !== ""
        );
        $resolvedRechatPeople = "";
        if (($gameRequest[0] ?? "") === "rechat" && \Synth\Bootstrap::has('RECHAT_RESOLVED_TARGET')) {
            $resolvedRechatPeople = (string)(\Synth\Bootstrap::config("RECHAT_RESOLVED_TARGET")["people_pipe"] ?? "");
        }
        $authoritativePeople = $hasAuthoritativeRequestAudience ? $requestAudienceSnapshot : $resolvedRechatPeople;

        // Whisper and private object NPC turns are listener-private. Close keeps its captured small-group audience as hearers.
        $privateObjectTurn = \Synth\Bootstrap::config('SYNTH_PRIVATE_OBJECT_TURN') === true;
        if (($privateObjectTurn || (function_exists('isWhisperExecutionMode') && isWhisperExecutionMode())) &&
            function_exists('buildPrivateConversationPeople') &&
            in_array($gameRequest[0] ?? "", $playerInputEventTypes, true)) {
            $privatePeople = buildPrivateConversationPeople(\Synth\Bootstrap::config("SYNTH_NAME") ?? "");
            if ($privatePeople !== "") {
                $authoritativePeople = $privatePeople;
                \Logger::info("Scoped CACHE_PEOPLE for " . ($privateObjectTurn ? "private_object" : (\Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") ?? "private")) .
                    " " . ($gameRequest[0] ?? "input") . ": " . $privatePeople);
            }
        }

        if ($authoritativePeople !== "") {
            \Synth\Bootstrap::set('CACHE_PEOPLE', $authoritativePeople);
            \Logger::info("Scoped CACHE_PEOPLE for {$gameRequest[0]}: " . \Synth\Bootstrap::config("CACHE_PEOPLE"));
        } else {
            $scopedPeople = buildScopedPeopleForEvent(
                $gameRequest[0] ?? "",
                $gameRequest[3] ?? "",
                \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                \Synth\Bootstrap::config("CACHE_PEOPLE") ?? ""
            );
            if (!empty($scopedPeople)) {
                \Synth\Bootstrap::set('CACHE_PEOPLE', $scopedPeople);
                \Logger::info("Scoped CACHE_PEOPLE for {$gameRequest[0]}: " . \Synth\Bootstrap::config("CACHE_PEOPLE"));
            }

            if (!empty(\Synth\Bootstrap::config('SYNTH_NAME'))) {
                $shouldAppendListener = shouldAutoAppendListenerToPeople(
                    $gameRequest[0] ?? "",
                    $gameRequest[3] ?? "",
                    \Synth\Bootstrap::config("SYNTH_NAME")
                );
                $currentPeople = \Synth\Bootstrap::has('CACHE_PEOPLE') ? (string)\Synth\Bootstrap::config("CACHE_PEOPLE") : "";
                $peopleTokens = array_values(array_filter(array_map('trim', explode('|', $currentPeople))));
                if ($shouldAppendListener && !in_array(\Synth\Bootstrap::config("SYNTH_NAME"), $peopleTokens, true)) {
                    $peopleTokens[] = \Synth\Bootstrap::config("SYNTH_NAME");
                    \Synth\Bootstrap::set('CACHE_PEOPLE', "|" . implode("|", $peopleTokens) . "|");
                    \Logger::info("Added listener to CACHE_PEOPLE: " . \Synth\Bootstrap::config("SYNTH_NAME"));
                } elseif (!$shouldAppendListener) {
                    \Logger::info("Skipped listener auto-append for scoped input event: " . \Synth\Bootstrap::config("SYNTH_NAME"));
                }
            }
        }
        \Logger::phaseEnd("pre_llm_audience_scope", [
            "type" => $gameRequest[0] ?? "",
            "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "authoritative" => $authoritativePeople !== "" ? 1 : 0,
            "people_chars" => strlen((string)(\Synth\Bootstrap::config("CACHE_PEOPLE") ?? "")),
        ], "info");

        error_log("TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $startTime));

        /// LOG INTO DB. Will use this later.
        if ($gameRequest[0] != "diary") {
            // Filter out combat grunts
            $shouldLog = true;
            $data = isset($gameRequest[3]) ? $gameRequest[3] : '';

            // List of combat grunts to filter
            // Not agree. Make it optional. A guy using a chair, even 6 times, a combat grunt, a cough ... all of that is context relevant.

            $combatGrunts = [
                'Unff!', 'Argh!', 'Off!', 'Ugh!', 'Gah!', 'Oof!', 'Urgh!', 'Ngh!',
                'Aah!', 'Ouch!', 'Grr!', 'Hah!', 'Huh!', 'Hmm!', 'Oof', 'Argh',
                'Unff', 'Off', 'Ugh', 'Gah', 'Aah', 'Ouch', 'Hah',
                'Arghhh!', 'Yarghhh!', 'Rrrghhh!', 'Uuuuhhhnnnn... aaarrrghhh...',
                'Ooohhhh, ahhhrrrghhhh... uuuuggghhh.', 'Yrrrgh!', 'Weergh!', 'Yeagh!',
                'Hyargh!', 'Nyyarrggh!', 'Yearrgh!', 'Ah...', 'Hmph.', 'Hhyyarargghhhh!',
                'Aaaayyyaarrrrgghh!', 'Rrrraaaaarrggghhhh!', 'Ahhhhh!', 'Heh heh...',
                'Grrargh!'
            ];

            // Check if data is just a combat grunt
            $trimmedData = trim($data);
            if (in_array($trimmedData, $combatGrunts)) {
                $shouldLog = false;
                error_log("[FILTER] Blocked combat grunt from core_context_event: {$trimmedData}");
            }

            if ($shouldLog) {
                if ($authoritativePeople !== "") {
                    $eventPeople = $authoritativePeople;
                    \Synth\Bootstrap::set('CACHE_PEOPLE', $authoritativePeople);
                } else {
                    $eventPeople = buildScopedPeopleForEvent(
                        $gameRequest[0] ?? "",
                        $gameRequest[3] ?? "",
                        \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                        \Synth\Bootstrap::config("CACHE_PEOPLE") ?? ""
                    );
                    if (!empty($eventPeople)) {
                        \Synth\Bootstrap::set('CACHE_PEOPLE', $eventPeople);
                    }
                }

                if (in_array($gameRequest[0], $turnPeopleSnapshotEventTypes, true)) {
                    synthSetCurrentTurnPeopleSnapshot($eventPeople);
                }

                 // Fixes. This should net be here.
                if (isset($dataArray) && is_array($dataArray) && ($dataArray[0] ?? "")=="funcret") {
                    $eventPeople=DataBeingsInCloseRange(true);
                }

                $eventlogInsert = array(
                    'ts' => $gameRequest[1],
                    'gamets' => $gameRequest[2],
                    'type' => $gameRequest[0],
                    'data' => ($gameRequest[0] === "player_consumed")
                        ? synthSummarizePlayerConsumedPayload((string)($gameRequest[3] ?? ""))
                        : ($gameRequest[3]),
                    'sess' => (php_sapi_name()=="cli" && !getenv('PHPUNIT_TEST'))?'cli':'web',
                    'localts' => time(),
                    'people'=> $eventPeople,
                    'location'=>\Synth\Bootstrap::config("CACHE_LOCATION"),
                    'party'=> $privateObjectTurn ? '' : \Synth\Bootstrap::config("CACHE_PARTY"),
                );

                if ($gameRequest[0] === "chat") {
                    $eventlogInsert["delivery_state"] = "spoken";
                }

                \Logger::phaseStart("eventlog_insert", [
                    "type" => $gameRequest[0] ?? "",
                    "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                    "people_chars" => strlen((string)$eventPeople),
                ]);
                // Auto Chat's generated player row is a deterministic stage of this owner, inserted or reused once.
                if ($synthAutoChat && $gameRequest[0] === 'inputtext') synth_autochat_record_history($db, $eventlogInsert);
                else (new \Synth\Core\DbManager\Dao\EventWriterDao($db))->recordEvent($eventlogInsert);
                \Logger::phaseEnd("eventlog_insert", [
                    "type" => $gameRequest[0] ?? "",
                    "npc" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
                ], "info");
            }

        }
    }
}

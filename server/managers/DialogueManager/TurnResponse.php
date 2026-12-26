<?php

namespace Synth\Managers\DialogueManager;

use Synth\Core\CharacterKey;
use Synth\Managers\ExtensionManager\ExtensionManager;
use Synth\Managers\ExtensionManager\Hooks;

// The end of an admitted legacy dialogue turn after the model call: the outcome bookkeeping (debug log rows, the
// cheat-mode acknowledgement for an action-only reply, the Auto Chat speech row rewrite) and the response emit
// (MAIN lock release, buffered JSON lines, the attached private thought, the client close and deferred TTS). Moved
// unchanged from main_synth_pipeline.php (R07a).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnResponse
{
    // $talkedSoFar, $alreadysent, $receivedData and $ERROR_TRIGGERED are the model stream's results; a cheat-mode
    // acknowledgement is appended to $talkedSoFar. $player_rewrite_speech is TurnInput::rewritePlayerSpeech()'s result.
    public static function recordOutcome(TurnContext $turn, &$talkedSoFar, $alreadysent, $receivedData, $ERROR_TRIGGERED,
        $player_rewrite_speech): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;
        $startTime = $turn->startTime;

        \Synth\Managers\ActionsManager\PerformSongAction::fulfillBufferedTurn($turn, $talkedSoFar);

        // Record actually-sent actions on the reply's last history line (cleared if a receipt refuses/fails it).
        self::noteSentActionsForHistory($db, is_array($alreadysent) ? $alreadysent : []);

        if (sizeof($talkedSoFar) == 0) {
            if (sizeof($alreadysent) > 0) { // AI only issued commands

                \Synth\Core\DbManager\Dao\LogDao::current($db)->insert(time(), (string)nl2br((json_encode(\Synth\Bootstrap::config("DEBUG_DATA"), JSON_PRETTY_PRINT))), (string)(print_r($alreadysent, true)), (string)nl2br(("$receivedData in " . (microtime(true) - $startTime) . " secs ")));
                if (self::isWordlessEndOrder($alreadysent) && ($gameRequest[0] ?? "") !== "cheatmode") {
                    // Wordless end-order: emit the action alone and drop any empty placeholder speech line.
                    $buffered = \Synth\Bootstrap::config('SYNTH_JSON_RESPONSE_LINES') ?? [];
                    if (is_array($buffered)) {
                        self::stripWordlessPlaceholderLines($buffered);
                        \Synth\Bootstrap::set('SYNTH_JSON_RESPONSE_LINES', $buffered);
                    }
                    \Logger::info("[ORDER] Wordless end-order action sent without placeholder speech line.");
                } elseif (($gameRequest[0] ?? "") === "cheatmode") {
                    $cheatAck = "Done.";
                    $ackEmitted=false;
                    $ackLines=synth_character_constrain_lines([$cheatAck],synth_character_current_speech_policy(),$ackEmitted);
                    $cheatAck=$ackLines[0] ?? '';
                    if ($cheatAck!=='') {
                    synth_buffer_speech_response_line(
                        \Synth\Bootstrap::config("SYNTH_NAME") ?? "The Narrator",
                        $cheatAck,
                        "",
                        \Synth\Bootstrap::config("PLAYER_NAME") ?? "",
                        "",
                        "",
                        1.0
                    );
                    $talkedSoFar[] = $cheatAck;
                    \Logger::info("[CHEATMODE] Action-only response acknowledged with spoken line.");
                    }
                }

            } else { // Fail request? or maybe an invalid command was issued

                //returnLines(array($randomSentence));
                \Synth\Core\DbManager\Dao\LogDao::current($db)->insert(time(), (string)nl2br((json_encode(\Synth\Bootstrap::config("DEBUG_DATA"), JSON_PRETTY_PRINT))), (string)(print_r($alreadysent, true)), (string)nl2br(("$receivedData in " . (microtime(true) - $startTime) . " secs ")));

            }
        } else {

            if (sizeof($alreadysent) > 0) { // AI only issued commands
                \Synth\Core\DbManager\Dao\LogDao::current($db)->insert(time(), (string)nl2br((json_encode(\Synth\Bootstrap::config("DEBUG_DATA"), JSON_PRETTY_PRINT))), (string)(print_r($alreadysent, true)), (string)nl2br(("$receivedData in " . (microtime(true) - $startTime) . " secs ")));
            }

            if (!$ERROR_TRIGGERED) {
                if ($gameRequest[0] == "diary") {


                } else {

                    if (php_sapi_name()!="cli" || getenv('PHPUNIT_TEST'))	{
                        if (in_array($gameRequest[0],["inputtext","inputtext_s"]))
                            // logMemory(\Synth\Bootstrap::config("SYNTH_NAME"), \Synth\Bootstrap::config("PLAYER_NAME"), "{$lastPlayerLine[0]["data"]} \n\r {\Synth\Bootstrap::config("SYNTH_NAME")}:".implode(" ", $talkedSoFar), $momentum, $gameRequest[2],$gameRequest[1]);
                            ;
                        else {
                            // Speech table will take care
                            //logMemory(\Synth\Bootstrap::config("SYNTH_NAME"), \Synth\Bootstrap::config("PLAYER_NAME"), "{\Synth\Bootstrap::config("SYNTH_NAME")}:".implode(" ", $talkedSoFar), $momentum, $gameRequest[2]);
                            ;
                        }
                    }

                    // Update speech table with LLM-generated text for AUTOCHAT mode
                    // Native Auto Chat already stored its exact owned row; never the broad name/gamets speech rewrite.
                    if (!$turn->autoChat && \Synth\Bootstrap::has('SYNTH_EXECUTION_MODE') && \Synth\Bootstrap::config("SYNTH_EXECUTION_MODE") === "AUTOCHAT"
                        && in_array($gameRequest[0], ["inputtext", "inputtext_s"])
                        && sizeof($talkedSoFar) > 0) {

                        $transformedSpeech = trim((string)$player_rewrite_speech);
                        $playerName = (string)\Synth\Bootstrap::config("PLAYER_NAME");
                        $currentGamets = intval($gameRequest[2]);

                        // Update the most recent player speech entry with the LLM-generated text
                        \Synth\Core\DbManager\Dao\SpeechDao::current($db)->rewritePendingPlayerSpeech($playerName, $transformedSpeech, $currentGamets);
                        \Logger::info("[AUTOCHAT] Updated speech table with LLM-generated player text");
                    }
                }
            }
        }
    }

    // Direct replies skip the model and private thought, but own the same post-response speech queue.
    public static function finishDirectReply(): void
    {
        \SemaphoreManager::release("MAIN");
        if (synth_emit_buffered_json_response()) {
            self::closeAndDrainSpeech();
        } elseif (function_exists('synth_discard_deferred_tts')) {
            synth_discard_deferred_tts();
        }
        terminate();
    }

    private static function closeAndDrainSpeech(): void
    {
        if (function_exists("fastcgi_finish_request")) {
            \Logger::debug("[plugin-response] Closing client response before deferred post-response work via fastcgi_finish_request");
            @fastcgi_finish_request();
        } else if (!empty(\Synth\Bootstrap::config('SYNTH_DEFERRED_TTS'))) {
            \Logger::warn("[plugin-response] fastcgi_finish_request unavailable; deferred TTS will still run before the HTTP connection fully closes");
        }

        if (function_exists("synth_generate_deferred_tts")) {
            synth_protocol_assert_request_active();
            // The drain detaches the queue before checking each line's owner.
            $pending = \Synth\Bootstrap::config('SYNTH_DEFERRED_TTS');
            try {
                synth_generate_deferred_tts();
            } catch (\Throwable $error) {
                synth_discard_deferred_tts($pending);
                throw $error;
            }
        }
    }

    // Returns true when the JSON response was emitted and the turn continues into MemoryManager\TurnPostRequest (PHPUnit
    // only); outside PHPUnit an emitted response ends the request here.
    public static function emit(TurnContext $turn): bool
    {
        $gameRequest = &$turn->gameRequest;

        \SemaphoreManager::release("MAIN");


        while(!getenv("PHPUNIT_TEST") && ob_get_length() && ob_end_flush());
        $synthResponseEmittedBeforePostrequest = false;
        if (synth_json_response_enabled()) {
            $bufferedLines = \Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_LINES") ?? [];
            if (is_array($bufferedLines) && $bufferedLines !== []) {
                self::applySpeakPlayerLinesFlag($bufferedLines);
                \Synth\Bootstrap::set("SYNTH_JSON_RESPONSE_LINES", $bufferedLines);
            }
            \Logger::phaseStart("plugin_response_emit", [
                "lines" => count(\Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_LINES") ?? []),
                "streaming" => !empty(\Synth\Bootstrap::config('SYNTH_RESPONSE_STREAMING')),
            ]);
            if (!synth_emit_buffered_json_response()) {
                if (function_exists('synth_discard_deferred_tts')) synth_discard_deferred_tts();
                terminate();
            }
            @flush();
            \Logger::phaseEnd("plugin_response_emit", [
                "status" => "ok",
                "lines" => count(\Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_LINES") ?? []),
            ], "info");

            if ($turn->extensionReplyContext !== null && \Synth\Bootstrap::claimedRequest()) {
                self::publishCompletedReply($turn);
            }

            // The speaker's private thought goes with its first emitted line (managers/PrivateThoughts); the text is never logged.
            try {
                $privateThoughtOutcome = \Synth\Managers\PrivateThoughts\PrivateThoughts::attachNoted();
                if ($privateThoughtOutcome !== "off") {
                    \Logger::info("[private-thoughts] " . $privateThoughtOutcome);
                }
            } catch (\Throwable $privateThoughtsError) {
                \Logger::error("[private-thoughts] not attached (" . get_class($privateThoughtsError) . ")");
            }

            self::closeAndDrainSpeech();

            \Logger::phaseEnd("turn", [
                "status" => "json_emitted",
                "type" => $gameRequest[0] ?? "",
                "lines" => count(\Synth\Bootstrap::config("SYNTH_JSON_RESPONSE_LINES") ?? []),
                "files_generated" => count(\Synth\Bootstrap::config("TRACK")["FILES_GENERATED"] ?? []),
            ], "info");

            if (!getenv("PHPUNIT_TEST")) {
                exit;
            }

            $synthResponseEmittedBeforePostrequest = true;
        }
        return $synthResponseEmittedBeforePostrequest;
    }

    // Use the committed wire text for both streaming and buffered replies. A player echo and
    // other companions' lines can share the response, but only the addressed NPC owns this turn.
    private static function publishCompletedReply(TurnContext $turn): void
    {
        $context = $turn->extensionReplyContext;
        $requestId = $turn->wireEvent['request_id'] ?? '';
        if ($requestId === '' || $context['character_key'] === '') return;

        $lines = [];
        foreach (explode("\n", (string) \Synth\Bootstrap::config('SYNTH_PROTOCOL_RESPONSE_BODY')) as $wire) {
            $row = json_decode($wire, true);
            if (($row['type'] ?? '') !== 'dialogue' || ($row['request_id'] ?? '') !== $requestId) continue;
            $payload = $row['payload'];
            $text = $payload['text'] ?? '';
            if (trim($text) !== '' && CharacterKey::of($payload['speaker'] ?? []) === $context['character_key']) {
                $lines[] = $text;
            }
        }
        if ($lines !== []) {
            ExtensionManager::publish(Hooks::DIALOGUE_REPLY_COMPLETED, $context + [
                'request_id' => $requestId, 'lines' => $lines,
            ]);
        }
    }

    /**
     * Whether Speak My Lines (PLAYER_TTS) is enabled; sent as `speak_player_lines` on player echo lines so the
     * client holds silent player subtitles for reading time only when enabled.
     */
    public static function speakPlayerLinesEnabled(): bool
    {
        try {
            if (class_exists(\Synth\Managers\ConfigManager\ConfigManager::class)) {
                $val = \Synth\Managers\ConfigManager\ConfigManager::shared()->effective('PLAYER_TTS');
                if (is_bool($val)) {
                    return $val;
                }
            }
        } catch (\Throwable) {
            // Fall back to Bootstrap config when ConfigManager is unavailable (unit tests).
        }

        return filter_var(\Synth\Bootstrap::config('PLAYER_TTS') ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Annotates buffered player-echo response lines with `speak_player_lines` (boolean).
     *
     * @param list<array<string, mixed>> $lines
     */
    public static function applySpeakPlayerLinesFlag(array &$lines, ?bool $enabled = null): void
    {
        $speak = $enabled ?? self::speakPlayerLinesEnabled();
        foreach ($lines as &$line) {
            if (!is_array($line)) {
                continue;
            }
            $isPlayerLine = ($line['speech_role'] ?? null) === 'player'
                || strtolower(trim(strval($line['listener'] ?? $line['metadata']['listener'] ?? ''))) === '__player_text_only';
            if ($isPlayerLine) {
                $line['speak_player_lines'] = $speak;
                if (isset($line['metadata']) && is_array($line['metadata'])) {
                    $line['metadata']['speak_player_lines'] = $speak;
                }
            }
        }
        unset($line);
    }

    /**
     * True when every sent command in $alreadysent is a wordless end-order action (StopFollowing, ReleaseWait, EndOrder).
     *
     * @param array<mixed> $alreadysent
     */
    public static function isWordlessEndOrder(array $alreadysent): bool
    {
        if ($alreadysent === []) {
            return false;
        }
        $found = false;
        foreach ($alreadysent as $entry) {
            $action = '';
            if (is_string($entry)) {
                $decoded = json_decode(trim($entry), true);
                if (is_array($decoded) && is_string($decoded['action'] ?? null)) {
                    $action = $decoded['action'];
                } else {
                    $action = trim($entry);
                }
            } elseif (is_array($entry) && is_string($entry['action'] ?? null)) {
                $action = $entry['action'];
            }
            if ($action === '') {
                return false;
            }
            if (!\Synth\Managers\ActionsManager\CompanionOrders::allowsEmptyMessage($action)) {
                return false;
            }
            $found = true;
        }

        return $found;
    }

    /**
     * Removes empty placeholder NPC speech lines when a wordless end-order leaves on its own.
     *
     * @param list<array<string, mixed>> $lines
     */
    public static function stripWordlessPlaceholderLines(array &$lines): void
    {
        $lines = array_values(array_filter($lines, static function ($line): bool {
            if (!is_array($line)) {
                return true;
            }
            if (strtolower(strval($line['action'] ?? '')) !== 'say') {
                return true;
            }
            if (($line['speech_role'] ?? null) === 'player') {
                return true;
            }

            return trim(strval($line['text'] ?? $line['subtitle'] ?? '')) !== '';
        }));
    }

    /**
     * Persists sent actions onto the turn's last reply history row (`reply_action`), so line-by-line history shows
     * actions that actually left for the game.
     *
     * @param array<mixed> $alreadysent
     */
    private static function noteSentActionsForHistory(?object $db, array $alreadysent): void
    {
        if ($alreadysent === []) {
            return;
        }
        $requestId = strval(\Synth\Bootstrap::requestEvent()['json']['request_id']
            ?? (class_exists(\Logger::class) ? \Logger::getRequestId() : '')
            ?? '');
        if ($requestId === '') {
            return;
        }
        foreach ($alreadysent as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $decoded = json_decode(trim($entry), true);
            if (!is_array($decoded) || !is_string($decoded['action'] ?? null) || trim($decoded['action']) === '') {
                continue;
            }
            $item = '';
            $param = $decoded['parameter'] ?? null;
            if (is_array($param) && is_string($param['item'] ?? null)) {
                $item = $param['item'];
            } elseif (is_string($decoded['parameter_string'] ?? null)) {
                $item = $decoded['parameter_string'];
            }
            \Synth\Managers\ContextManager\TurnHistory::noteReplyAction(
                $db,
                $requestId,
                trim($decoded['action']),
                mb_substr(trim($item), 0, 256, 'UTF-8')
            );
        }
    }
}

<?php

namespace Synth\Managers\ContextManager;

use Synth\Managers\DialogueManager\SpectatorAdmission;
use Synth\Managers\DialogueManager\TurnContext;

// The turn's execution mode, formerly processor/synth_modes.php: the stored or requested mode for player input (a native
// turn keeps its admission-time selection), SYNTH_EXECUTION_MODE, the request rewrite each mode makes (Narrator, Director,
// Cheat Mode, event injection), and CLEAN_CONTEXT_FOCUS_CHAT. Director mode on legacy input and INJECTION_LOG end the
// request. Moved unchanged (R14a); it creates no plain globals.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
//
// Check modes should be here
// * Standard (STANDARD)
//      - when using text input, Easy Roleplay can be done just by prepending ** to the text)
//      Example:**(create a long speech about being the Sole Survivor) => I am no mere drifter on these cracked roads. I carried a bullet and walked back from the grave...
//      Example:**you are like a feral ghoul => You move like something the wastes forgot to finish killing.
//      - when using text input, you can achieve Event Injection With Response just putting text bewteen parenthesys
//      Example:(Volkur falls to the ground wounded)
//
// * Whisper (WHISPER)
//      Routes the turn privately to the selected listener using a quiet request-local range.
//
// * Close (CLOSE)
//      Addresses one selected listener in a small group within the plugin-owned 200-unit close radius;
//      captured nearby NPCs may overhear and only those still nearby may continue.
//
// * Shout (SHOUT)
//      Expands local hearing/activation range and marks dialogue as shouted.
//
// * Narrator (NARRATOR)
//      Routes player speech privately to The Narrator only, using narrator_inputtext semantics.
//
// * Director. (DIRECTOR)
//      Call instruction directly.
//
//
// * Cheat Mode (CHEATMODE)
//      Processes ALL user input through cheatmode function (no # prefix required).
//      Sends input wrapped in <> brackets directly to LLM with functions enabled.
//      NPCs will execute whatever action/command is requested.
//      Example: "give me 1000 caps" => <give me 1000 caps>
//
// * Auto Chat (AUTOCHAT)
//      Explicit native selection only: the typed or transcribed intent becomes one validated generated player line
//      (managers/Conversation/Rechat/synth_autochat.php), which the selected NPC then answers. Legacy input never uses this mode.
//
// * Event Injection (INJECTION_LOG)
//      (Whatever is typed/said is injected into event log as an roleplay instruction)
//      Just store player speech on eventlog and die.
//
// * Event Injection With Response  (INJECTION_CHAT)
//      (Whatever is typed/said is injected into event log as an roleplay instruction expecting response)
//      Just store player speech on eventlog and follow the standard flow.
final class TurnExecutionMode
{
    // $receivedData is the request's raw input (the pipeline's $receivedData).
    public static function apply(TurnContext $turn, $receivedData, ?SpectatorAdmission $admission = null): void
    {
        $db = $turn->db;
        $gameRequest = &$turn->gameRequest;

        // Native turns carry their admission-time selection. Never re-read mutable UI state mid-response.
        $nativeControl = \Synth\Bootstrap::requestEvent()['json']['payload']['control'] ?? null;
        $nativeInput = (\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? null) === 2
            && in_array(\Synth\Bootstrap::requestEvent()['json']['type'] ?? '', ['input_text','input_audio'], true);
        // A spectator exception belongs to this turn, even if settings change during transcription.
        $EXECUTION_MODE = $admission?->admittedMode ?? ($nativeInput
            ? ($nativeControl['mode'] ?? 'STANDARD')
            : strtoupper(\Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_mode') ?? 'STANDARD'));
        // AUTOCHAT is an explicit native per-turn selection; a global value written by a native control is never inherited
        // by legacy input, which would reach the unowned player_rewrite.php subprocess.
        if (!$nativeInput && $EXECUTION_MODE === 'AUTOCHAT') $EXECUTION_MODE = 'STANDARD';

        if (!in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext"])) {
            $EXECUTION_MODE="STANDARD";
        } elseif ($admission?->admittedMode === null) {
            // Raw text and embedded JSON cannot override an admitted exception or write a global mode.
            $REQUESTED_EXECUTION_MODE = self::extractRequestedMode($gameRequest, $receivedData ?? '');
            if ($REQUESTED_EXECUTION_MODE !== '') {
                $EXECUTION_MODE = $REQUESTED_EXECUTION_MODE;
                if (!$nativeInput && $EXECUTION_MODE === 'DIRECTOR' && Spectator::enabled($db)) {
                    throw new \SYNTHProtocolCancelled('request_cancelled');
                }
                if (!$nativeInput) self::writeGlobal($db, $EXECUTION_MODE);
            }
        }

        // Store globally for later use (e.g., updating speech table after LLM response)
        \Synth\Bootstrap::set('SYNTH_EXECUTION_MODE', $EXECUTION_MODE);

        if ($EXECUTION_MODE=="STANDARD") {


        } else if ($EXECUTION_MODE=="WHISPER") {
            // The game plugin owns request-local whisper distance and audience routing.

        } else if ($EXECUTION_MODE=="CLOSE") {
            // The game plugin owns the compact 200-unit close radius and its captured small-group audience.

        } else if ($EXECUTION_MODE=="SHOUT") {
            // The game plugin owns request-local shout distance and audience routing.

        } else if ($EXECUTION_MODE=="NARRATOR") {
            if (in_array($gameRequest[0],["inputtext","inputtext_s","narrator_inputtext"], true)) {
                $gameRequest[0] = "narrator_inputtext";
            }

        } else if ($EXECUTION_MODE=="DIRECTOR") {

            // A spectator exemption cannot cross a mode change or authorize an unowned legacy worker.
            $event = \Synth\Bootstrap::requestEvent()['json'] ?? [];
            $on = Spectator::enabled($db);
            if (($admission?->admittedMode === 'DIRECTOR' && !$on)
                || ($on && (!$nativeInput || ($nativeControl['mode'] ?? '') !== 'DIRECTOR'
                    || !\synth_protocol_owns_dialogue_turn($event) || ($event['context_sequence'] ?? 0) < 1
                    || !in_array('dialogue.listener_identity', $event['capabilities'] ?? [], true)))) {
                throw new \SYNTHProtocolCancelled('request_cancelled');
            }
            if ($nativeInput) {
                \Synth\Bootstrap::set('SYNTH_DIRECTOR_SPECTATOR', $on);
                // Reuse the owned structured response/action pipeline, not the legacy process/global command queue.
                $instruction = self::extractPlayerText($gameRequest, $receivedData ?? '');
                $gameRequest[0] = 'cheatmode';
                // Bracketed so event scoping reads it as a context label, not a "Director instruction" speaker; rows then keep the selected NPC's audience.
                $gameRequest[3] = '[Director instruction: '.$instruction.'. Respond as the selected character and use only supported structured actions; do not claim unsupported game changes.]';
                \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);
            } else {

            ignore_user_abort(true);

            $instruction = self::extractPlayerText($gameRequest, $receivedData ?? '');
            $output=[];
            $returnCode=0;
            self::resetToStandard($db);

            if ($instruction === '') {
                self::notify("Director mode failed: no instruction text was received.");
                terminate();
            }

            self::notify("Director mode instruction received.");
            if (Spectator::enabled($db)) throw new \SYNTHProtocolCancelled('request_cancelled');
            self::runServiceManager(["rolemaster", "instruction", $instruction, "notify"], $output, $returnCode);
            self::flushQueuedRolecommands();
            if (intval($returnCode ?? 0) !== 0) {
                self::notify("Director mode instruction failed.");
            }
            terminate();

            }

        } else if ($EXECUTION_MODE=="CHEATMODE") {
            // Process all input as cheat commands
            $cleaned_player_dialogue = self::extractPlayerText($gameRequest, $receivedData ?? '');
            $newSpeech = strtr($cleaned_player_dialogue, ["#"=>""]);
            $target = self::targetFromPayload($gameRequest);
            if ($target !== '' && strcasecmp($target, 'The Narrator') !== 0) {
                $target = trim(str_replace(["\r", "\n", "|", "(", ")"], " ", $target));
                $target = preg_replace('/\s+/', ' ', $target);
                if ($target !== '') {
                    \Synth\Bootstrap::set('SYNTH_CHEATMODE_TARGET', $target);
                }
            }
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'SYNTH_MODE', "Cheat Mode request: " . $newSpeech);
            $gameRequest[0] = "cheatmode";
            $gameRequest[3] = "<$newSpeech>";
            \Synth\Bootstrap::set('FUNCTIONS_ARE_ENABLED', true);

        } else if ($EXECUTION_MODE=="AUTOCHAT") {
            // Native only (see above): the bound structured input is kept and managers/Conversation/Rechat/synth_autochat.php replaces its derived
            // text in api/v2/pipeline.php. It never sets PLAYER_RESPEECH or a `**` wrapper.

        } else if ($EXECUTION_MODE=="INJECTION_LOG") {
            $cleaned_player_dialogue = self::extractPlayerText($gameRequest, $receivedData ?? '');
            $gameRequest[3] = self::readablePayloadWithTarget($gameRequest, $cleaned_player_dialogue);
            logEvent($gameRequest);
            terminate();

        } else if ($EXECUTION_MODE=="INJECTION_CHAT") {
            $cleaned_player_dialogue = self::extractPlayerText($gameRequest, $receivedData ?? '');

            $gameRequest[3] = self::readablePayloadWithTarget($gameRequest, $cleaned_player_dialogue);


        }

        $CONTEXT_MODE=['value' => \Synth\Managers\ConfigManager\ConfigManager::shared()->get('conf', 'synth_context_mode')];
        if (isset($CONTEXT_MODE["value"]) && $CONTEXT_MODE["value"]==1) 
            \Synth\Bootstrap::set('CLEAN_CONTEXT_FOCUS_CHAT', true);
        else
            \Synth\Bootstrap::set('CLEAN_CONTEXT_FOCUS_CHAT', false);
    }

    private static function runServiceManager(array $args, ?array &$output = null, ?int &$returnCode = null): void
    {
        $managerPath = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "workers" . DIRECTORY_SEPARATOR . "Legacy" . DIRECTORY_SEPARATOR . "manager.php");
        if ($managerPath === false) {
            $managerPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "workers" . DIRECTORY_SEPARATOR . "Legacy" . DIRECTORY_SEPARATOR . "manager.php";
        }

        $cmd = escapeshellarg(PHP_BINARY) . " " . escapeshellarg($managerPath);
        foreach ($args as $arg) {
            $cmd .= " " . escapeshellarg((string)$arg);
        }

        $output = [];
        $returnCode = 0;
        exec($cmd, $output, $returnCode);
    }

    private static function payloadToArray($payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $payload = trim((string)$payload);
        if ($payload === '') {
            return [];
        }

        $json = json_decode($payload, true);
        if (is_array($json)) {
            return $json;
        }

        return [];
    }

    private static function textFromPayload($payload): string
    {
        $payloadText = is_string($payload) ? trim($payload) : '';
        $parsed = self::payloadToArray($payload);

        foreach (["text", "speech", "message", "instruction", "prompt"] as $key) {
            if (isset($parsed[$key]) && trim((string)$parsed[$key]) !== '') {
                return trim((string)$parsed[$key]);
            }
        }

        if (isset($parsed["payload"])) {
            $nested = self::textFromPayload($parsed["payload"]);
            if ($nested !== '') {
                return $nested;
            }
        }

        if (isset($parsed["json"]) && is_array($parsed["json"])) {
            $nested = self::textFromPayload($parsed["json"]);
            if ($nested !== '') {
                return $nested;
            }
        }

        if ($payloadText === '') {
            return '';
        }

        return trim(preg_replace('/^[^:]+:\s*/', '', $payloadText));
    }

    private static function extractPlayerText(array $gameRequest, string $receivedData): string
    {
        $text = self::textFromPayload($gameRequest[3] ?? '');
        if ($text === '') {
            $decoded = json_decode($receivedData, true);
            if (is_array($decoded)) {
                $text = self::textFromPayload($decoded);
            }
        }

        return trim(preg_replace('/^[^:]+:\s*/', '', $text));
    }

    private static function targetFromPayload(array $gameRequest): string
    {
        $payload = (string)($gameRequest[3] ?? '');

        if (strpos($payload, '=') !== false) {
            $parsed = self::payloadToArray($payload);
            foreach (["npc", "target", "listener", "actor_name"] as $key) {
                if (isset($parsed[$key]) && is_scalar($parsed[$key])) {
                    $target = trim((string)$parsed[$key]);
                    if ($target !== '') {
                        return $target;
                    }
                }
            }
        }

        if (function_exists('synth_extract_conversation_target')) {
            $target = synth_extract_conversation_target($payload);
            if ($target !== '' && strcasecmp($target, 'The Narrator') !== 0) {
                return $target;
            }
        }

        return '';
    }

    private static function readablePayloadWithTarget(array $gameRequest, string $text): string
    {
        $display = "(" . trim($text) . ")";
        $target = self::targetFromPayload($gameRequest);
        if ($target === '') {
            return $display;
        }

        $target = trim(str_replace(["\r", "\n", "|", "(", ")"], " ", $target));
        $target = preg_replace('/\s+/', ' ', $target);
        return $target !== '' ? "{$display} (Talking to {$target})" : $display;
    }

    private static function valueFromArray(array $data): string
    {
        foreach (["synth_mode", "mode", "execution_mode"] as $key) {
            if (isset($data[$key]) && trim((string)$data[$key]) !== '') {
                return strtoupper(trim((string)$data[$key]));
            }
        }

        if (isset($data["payload"])) {
            $nested = self::payloadToArray($data["payload"]);
            if (!empty($nested)) {
                $mode = self::valueFromArray($nested);
                if ($mode !== '') {
                    return $mode;
                }
            }
        }

        if (isset($data["json"]) && is_array($data["json"])) {
            $mode = self::valueFromArray($data["json"]);
            if ($mode !== '') {
                return $mode;
            }
        }

        return '';
    }

    private static function extractRequestedMode(array $gameRequest, string $receivedData): string
    {
        $allowedModes = [
            "STANDARD",
            "WHISPER",
            "CLOSE",
            "SHOUT",
            "NARRATOR",
            "DIRECTOR",
            "INJECTION_LOG",
            "INJECTION_CHAT",
            "CHEATMODE",
        ];

        $mode = self::valueFromArray(self::payloadToArray($gameRequest[3] ?? ''));
        if ($mode === '') {
            $decoded = json_decode($receivedData, true);
            if (is_array($decoded)) {
                $mode = self::valueFromArray($decoded);
            }
        }

        return in_array($mode, $allowedModes, true) ? $mode : '';
    }

    // Legacy global mode write through the shared audience gate; it commits before any later service call.
    private static function writeGlobal($db, string $mode): void
    {
        require_once __DIR__.'/Native/synth_control.php';
        try {
            synth_control_write_global_mode($db, $mode);
        } catch (\Throwable $error) {
            \Logger::error("Mode change failed: ".$error->getMessage());
        }
    }

    private static function resetToStandard($db): void
    {
        self::writeGlobal($db, 'STANDARD');
    }

    private static function notify(string $message): void
    {
        $message = trim(str_replace(["\r", "\n", "@"], [" ", " ", " at "], $message));
        if ($message === '') {
            return;
        }

        if (function_exists('synth_buffer_command_response_line')) {
            synth_buffer_command_response_line("rolemaster", "DebugNotification", ["message" => $message]);
            return;
        }

        if (function_exists('synthQueueCommandResponse')) {
            synthQueueCommandResponse("rolemaster", "DebugNotification", ["message" => $message]);
        }
    }

    private static function flushQueuedRolecommands(): void
    {
        if (!function_exists('DataDequeue') || !function_exists('synth_buffer_command_response_line')) {
            return;
        }

        $rows = DataDequeue(time() + 1);
        foreach ($rows as $row) {
            if (Spectator::enabled(\Synth\Bootstrap::db())) return;
            $command = trim((string)($row["action"] ?? ""));
            if ($command === '') {
                continue;
            }
            $speaker = trim((string)($row["actor"] ?? ""));
            if ($speaker === '') {
                $speaker = "rolemaster";
            }
            synth_buffer_command_response_line($speaker, $command, [
                "text" => (string)($row["text"] ?? ""),
                "rowid" => (string)($row["rowid"] ?? ""),
            ]);
        }
    }
}

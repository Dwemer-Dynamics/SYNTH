<?php

namespace Synth\Managers\DialogueManager;

// The model call of an admitted legacy turn: the AVOID_LLM_CALL stop, the diary request (written without a reply),
// then call_llm() inside the request-active checks and the configured retry when the output was invalid. call_llm()
// reads the turn's messages and request from the pipeline's globals ($contextData, $request, ...), as before. Moved
// unchanged from main_synth_pipeline.php (R07b).
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnModelCall
{
    // $talkedSoFar and $alreadysent are the pipeline's spoken lines and sent actions, by reference: call_llm() fills them
    // and the llm phase log counts them.
    public static function run(TurnContext $turn, &$talkedSoFar, &$alreadysent): void
    {
        $gameRequest = &$turn->gameRequest;

        // Global switch. Needed id we need to stop processing because sme function requires it. Example, funcret conditions.
        if (\Synth\Bootstrap::has('AVOID_LLM_CALL')&&(\Synth\Bootstrap::config("AVOID_LLM_CALL"))) {
            \Logger::info("Terminated by AVOID_LLM_CALL");
            terminate();
        }

        // Diary stuff
        if ($gameRequest[0] == "diary") {
            // TO-DO move this to its own processor file.

            generateFollowerDiary(\Synth\Bootstrap::config("SYNTH_NAME"),$gameRequest,"diary");
            \Logger::info("Terminated after diary request");
            terminate();
        }

        /**********************
        CALL INITIALIZATION
        ***********************/


        audit_log(__FILE__." [PRE LLM CALL]  ".__LINE__);

        \Logger::phaseStart("llm", [
            "type" => $gameRequest[0] ?? "",
            "speaker" => \Synth\Bootstrap::config("SYNTH_NAME") ?? "",
            "connector" => (\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_CONNECTOR_DATA")["driver"] ?? ""),
            "model" => (\Synth\Bootstrap::config("SYNTH_CORE_CURRENT_CONNECTOR_DATA")["model"] ?? ""),
        ]);

        synth_protocol_assert_request_active();
        $outputWasValid = call_llm();
        synth_protocol_assert_request_active();

        \Logger::phaseEnd("llm", [
            "status" => $outputWasValid ? "ok" : "invalid",
            "lines_sent" => is_array($talkedSoFar) ? count($talkedSoFar) : 0,
            "actions_sent" => is_array($alreadysent) ? count($alreadysent) : 0,
        ], $outputWasValid ? "info" : "warn");

        if (!$outputWasValid) {
            // A failed stream can already have sent a partial line or a fallback error message.
            $turn->extensionReplyContext = null;
            \Logger::warn("LLM returned invalid output.");
            if (!TurnState::current()->replyStarted && empty($talkedSoFar) && empty($alreadysent)
                && \Synth\Bootstrap::has('LLM_RETRY_FNCT')) {
                \Synth\Bootstrap::config("LLM_RETRY_FNCT")();
            }
        }
    }
}

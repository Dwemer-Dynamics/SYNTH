<?php

namespace Synth\Managers\Relationships;

use Synth\Managers\DialogueManager\TurnContext;

// The relationship context for a legacy dialogue turn, formerly Legacy/context_pre.php: native (protocol v2) turns get
// the saved canonical graph and the authored view; legacy turns start the relationship worker when a dedicated
// connector is set (RELLLM_CONNECTOR), then get the speaker's relationships with the nearby and mentioned NPCs. Both
// append to SYNTH_PERS (the <character> block) and, without a dedicated connector, add the #REL: command
// instructions to COMMAND_PROMPT. Moved unchanged (R07c); it creates no plain globals.
// No strict_types: the moved code calls legacy functions with the same loosely typed values as before.
final class TurnRelationshipContext
{
    private static bool $workerChecked = false;

    public static function run(TurnContext $turn): void
    {
        $relationshipContextStartTime = \Synth\Bootstrap::config("startTime") ?? microtime(true);
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'context_pre', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $relationshipContextStartTime));

        require_once \Synth\Bootstrap::enginePath() . "managers/Relationships/Native/relationship_runtime.php";

        // Master toggle - if disabled, skip everything
        if (!synthRelationshipSettingEnabled()) {
            return;
        }

        require_once \Synth\Bootstrap::enginePath() . "lib/legacy_logger.php";

        // Native requests use only their saved canonical graph. Never start or consult the legacy profile worker.
        if ((\Synth\Bootstrap::requestEvent()['json']['protocol_version'] ?? 1)===2) {
            require_once \Synth\Bootstrap::enginePath().'managers/Relationships/Native/synth_relationship_prompt.php';
            try {
                $relationshipContext=synth_relationship_prompt_context(\Synth\Bootstrap::db(),strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $error) {
                \Logger::warn('[REL] Saved native relationship context unavailable');
                $relationshipContext='[RELATIONSHIPS] Saved actor context unavailable; do not infer relationship state.';
            }
            if ($relationshipContext!=='') \Synth\Bootstrap::set('SYNTH_PERS', strval(\Synth\Bootstrap::config('SYNTH_PERS') ?? '')."\n\n".$relationshipContext);
            // Feature-flagged authored view (docs/AUTHORED-RELATIONSHIPS.md); empty and DB-free while the flag is off.
            try {
                $authoredContext=AuthoredRelationships::promptBlock(\Synth\Bootstrap::db(),strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? ''));
            } catch (\SYNTHProtocolCancelled $error) {
                throw $error;
            } catch (\Throwable $error) {
                \Logger::warn('[REL] Authored relationship context unavailable');
                $authoredContext='';
            }
            if ($authoredContext!=='') \Synth\Bootstrap::set('SYNTH_PERS', strval(\Synth\Bootstrap::config('SYNTH_PERS') ?? '')."\n\n".$authoredContext);
            if (!synthRelationshipUsesDedicatedConnector() && !empty(\Synth\Bootstrap::config('COMMAND_PROMPT'))) {
                \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . ("\n\n".\RelationshipManager::getSystemPromptAddition()));
            }
            return;
        }

        // AUTO-START WORKER DAEMON
        // When RELLLM_CONNECTOR is set, ensure the background worker is running
        // Uses proc_open for proper detachment - no cron, no sudo, no permissions needed
        $useRelLLM = synthRelationshipUsesDedicatedConnector();
        if ($useRelLLM) {
            self::ensureWorkerRunning();
        }

        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'context_pre', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $relationshipContextStartTime));

        // Get the current NPC name
        $npcName = \Synth\Bootstrap::config("SYNTH_NAME") ?? null;

        \Logger::info("[REL-CONTEXT] npcName=" . ($npcName ?? 'NULL') . ", CACHE_PEOPLE=" . substr(\Synth\Bootstrap::config("CACHE_PEOPLE") ?? 'NULL', 0, 100));

        if ($npcName && strcasecmp(trim((string)$npcName), 'The Narrator') !== 0) {
            // Parse nearby NPCs from CACHE_PEOPLE
            $nearbyNpcs = [];
            if (!empty(\Synth\Bootstrap::config('CACHE_PEOPLE'))) {
                // SYNTH usually stores nearby people as |Name|Name|, but older paths may use commas.
                $nearbyNpcs = self::peopleList(\Synth\Bootstrap::config("CACHE_PEOPLE"));
            }

            // Also include NPCs mentioned in recent dialogue
            // This ensures relationships are shown for NPCs being discussed, not just physically present
            $mentionedNpcs = [];
            if (!empty(\Synth\Bootstrap::config('SYNTH_CONTEXT'))) {
                // Get this NPC's known relationships to check for mentions
                $knownRels = \RelationshipManager::getRelationships($npcName);
                $knownNames = array_keys($knownRels);

                // Scan recent context for mentions of known NPCs
                $contextLower = strtolower(\Synth\Bootstrap::config("SYNTH_CONTEXT"));
                foreach ($knownNames as $knownNpc) {
                    if ($knownNpc === 'Player') continue; // Player always included
                    if (stripos($contextLower, strtolower($knownNpc)) !== false) {
                        $mentionedNpcs[] = $knownNpc;
                    }
                }
            }

            // Merge nearby + mentioned, remove duplicates
            $relevantNpcs = array_values(array_filter(
                array_unique(array_merge($nearbyNpcs, $mentionedNpcs)),
                static function ($name) use ($npcName) {
                    $name = trim((string)$name);
                    return $name !== ''
                        && strcasecmp($name, (string)$npcName) !== 0
                        && strcasecmp($name, 'The Narrator') !== 0;
                }
            ));

            // Build the relationship context block
            // This automatically uses tier-only mode if RELLLM_CONNECTOR is set
            $relationshipContext = \RelationshipManager::buildContext($npcName, $relevantNpcs);

            \Logger::debug("[REL-CONTEXT] buildContext returned " . strlen($relationshipContext) . " chars for " . $npcName);

            // Inject into the character section of the prompt
            // We append to SYNTH_PERS which gets included in the <character> block
            if (!empty($relationshipContext)) {
                \Synth\Bootstrap::set('SYNTH_PERS', \Synth\Bootstrap::config('SYNTH_PERS') . ("\n\n" . $relationshipContext));
                \Logger::debug("[REL-CONTEXT] Injected " . strlen($relationshipContext) . " chars for {$npcName}");
            } else {
                \Logger::warn("[REL-CONTEXT] No context to inject for {$npcName}");
            }

            // Only add #REL: command instructions if NOT using dedicated RelationshipLLM
            // When RELLLM_CONNECTOR is set, the relationship model handles all scoring
            // and the conversation model doesn't need to embed commands
            $useRelLLM = synthRelationshipUsesDedicatedConnector();

            if (!$useRelLLM) {
                // Add the relationship system instructions to COMMAND_PROMPT
                // This teaches the AI how to use #REL: and #TYPE: commands
                $relationshipInstructions = \RelationshipManager::getSystemPromptAddition();
                if (!empty(\Synth\Bootstrap::config('COMMAND_PROMPT'))) {
                    \Synth\Bootstrap::set('COMMAND_PROMPT', \Synth\Bootstrap::config('COMMAND_PROMPT') . ("\n\n" . $relationshipInstructions));
                }
            }
        }

        $relationshipTraceStart = (float)(\Synth\Bootstrap::config('SYNTH_TURN_START_TIME') ?? microtime(true));
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::INFO, 'context_pre', "TRACE:\t".__LINE__. "\t".__FILE__.":\t".(microtime(true) - $relationshipTraceStart));
    }

    // The names in a nearby-people list (|Name|Name| or comma-separated), deduplicated case-insensitively, without
    // The Narrator (formerly _relSplitPeopleList()). TurnRelationshipEvaluation uses it too.
    public static function peopleList($people): array
    {
        $raw = trim(strval($people));
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[|,]+/', $raw);
        $names = [];
        foreach ($parts as $part) {
            $name = trim($part);
            if ($name !== '' && strcasecmp($name, 'The Narrator') !== 0) {
                $names[strtolower($name)] = $name;
            }
        }

        return array_values($names);
    }

    /**
     * Ensure the relationship worker daemon is running
     * Spawns it in background if not already active - instant, non-blocking
     * Uses proc_open for proper process detachment (Apache can't kill it)
     */
    private static function ensureWorkerRunning(): void
    {
        if (self::$workerChecked) return; // Only check once per PHP request
        self::$workerChecked = true;

        $pidFile = \Synth\Bootstrap::enginePath() . 'log/relationship_worker.pid';
        $workerPath = __DIR__.'/Legacy/worker.php';
        $logPath = \Synth\Bootstrap::enginePath() . 'log/relationship_worker.log';

        \Logger::trace("[REL-WORKER-START] Checking worker status...");

        // Check PID file first (fast path)
        if (file_exists($pidFile)) {
            $pid = trim(file_get_contents($pidFile));
            \Logger::trace("[REL-WORKER-START] PID file exists with PID: {$pid}");
            if (!empty($pid) && self::workerProcessRunning((int)$pid)) {
                \Logger::trace("[REL-WORKER-START] Worker already running at PID {$pid}");
                return; // Worker is running
            }
            // Stale PID file - worker died, clean up
            \Logger::debug("[REL-WORKER-START] Stale PID file, process {$pid} not running, deleting");
            @unlink($pidFile);
        }

        \Logger::info("[REL-WORKER-START] No worker running, spawning new one...");

        // Worker not running - spawn it using proc_open for full detachment
        // This creates a process that survives Apache request termination

        // Ensure log file exists and is writable
        if (!file_exists($logPath)) {
            @touch($logPath);
            \Logger::debug("[REL-WORKER-START] Created log file: {$logPath}");
        } elseif (!is_writable($logPath)) {
            @unlink($logPath);
            @touch($logPath);
            \Logger::debug("[REL-WORKER-START] Recreated log file (was not writable)");
        }

        $logTarget = is_writable($logPath) ? $logPath : (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null');
        \Logger::debug("[REL-WORKER-START] Log target: {$logTarget}");

        $phpBinary = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php';
        if (DIRECTORY_SEPARATOR === '\\') {
            $cmd = 'start "" /B ' . self::workerCmdQuote($phpBinary) . ' ' . self::workerCmdQuote($workerPath) . ' --daemon';
            \Logger::debug("[REL-WORKER-START] Windows command: {$cmd}");
            $proc = @popen($cmd, 'r');
            if (is_resource($proc)) {
                pclose($proc);
            } else {
                \Logger::error("[REL-WORKER-START] popen FAILED!");
                return;
            }
        } else {
            $cmd = escapeshellarg($phpBinary) . ' ' . escapeshellarg($workerPath) . ' --daemon';
            \Logger::debug("[REL-WORKER-START] Command: {$cmd}");

            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $logTarget, 'a'],
                2 => ['file', $logTarget, 'a'],
            ];

            $proc = proc_open($cmd, $descriptors, $pipes, dirname($workerPath));
            if (is_resource($proc)) {
                \Logger::debug("[REL-WORKER-START] proc_open succeeded, closing handle");
                proc_close($proc);
            } else {
                \Logger::error("[REL-WORKER-START] proc_open FAILED!");
                return;
            }
        }

        // Do not wait/verify in the prompt hot path. The worker is best-effort
        // background maintenance; response latency should not depend on tasklist
        // checks or PID-file creation timing.
        \Logger::info("[REL-WORKER-START] Worker daemon launch requested");
    }

    private static function workerProcessRunning(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $output = [];
            @exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH', $output);
            foreach ($output as $line) {
                if (preg_match('/^"[^"]+","' . preg_quote((string)$pid, '/') . '"/', trim($line)) === 1) {
                    return true;
                }
            }
            return false;
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return file_exists("/proc/{$pid}");
    }

    private static function workerCmdQuote(string $value): string
    {
        return '"' . str_replace('"', '\"', $value) . '"';
    }
}

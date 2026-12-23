<?php

// Runs one legacy manager task once, in a fresh process: the entry point of the dynamicprofile
// and player2health workers (workers/Legacy/LegacyTaskWorker.php), and "middleterm-legacy", the
// legacy-store half of the middleterm task that the native middleterm worker still launches.
// The task body is the one workers/Legacy/manager.php runs; only the fork is replaced by the process boundary.
require_once __DIR__ . '/../../lib/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const SYNTH_TASK_DISPATCH_TASKS = ['dynamicprofile', 'middleterm', 'middleterm-legacy', 'player2health'];
if ($argc !== 2 || !in_array($argv[1], SYNTH_TASK_DISPATCH_TASKS, true)) {
    fwrite(STDERR, "Usage: php workers/Legacy/task_dispatch.php <" . implode('|', SYNTH_TASK_DISPATCH_TASKS) . ">\n");
    exit(2);
}
$taskname = $argv[1];
@ob_end_clean();
\Synth\Bootstrap::set('ENGINE_ROOT', __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR);
error_reporting(E_ALL);

require_once __DIR__ . '/lib/core_utils.php';
require_once \Synth\Bootstrap::engineRoot() . '/lib/runtime_bootstrap.php';
try {
    synthRuntimeBootstrap(\Synth\Bootstrap::engineRoot(), [
        'load_general_settings' => true,
        'load_stt_connector' => false,
        'load_player_name' => true,
        'load_narrator' => true,
    ]);
    \Synth\Bootstrap::set('argv', $argv);
    Logger::setCustomLog(\Synth\Bootstrap::engineRoot() . 'log/manager.log');
    Logger::deleteLogIfTooLarge(\Synth\Bootstrap::engineRoot() . 'log/manager.log');

    if ($taskname === 'middleterm-legacy') {
        require_once __DIR__ . '/processors/middleterm/entrypoint.php';
        Logger::info("Starting task execution: $taskname");
        synth_middleterm_legacy_pass();
    } else {
        require_once __DIR__ . '/processors/' . $taskname . '/entrypoint.php';
        Logger::info("Starting task execution: $taskname");
        \Synth\Bootstrap::config('TASKS')[$taskname]['fn']();
    }
    Logger::info("Completed task execution: $taskname");
    echo "Legacy task completed.\n";
} catch (Throwable $error) {
    // Provider bodies and credentials must not be echoed by the process supervisor.
    if (class_exists('Logger')) {
        Logger::error("Task failed: $taskname");
    }
    fwrite(STDERR, "Legacy task failed.\n");
    exit(1);
}

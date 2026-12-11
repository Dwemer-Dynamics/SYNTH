<?php

// Thin hook over the worker registry: the legacy manager runs the memory chain (memory-context, memory-sources,
// memory-embedding) through bin/worker.php, so the registry is the one place that knows how. Each run is a fresh
// process: a fork of the legacy manager must not share its PostgreSQL socket.
if (!function_exists('synth_manager_run_worker')) {
    function synth_manager_run_worker(string $worker): bool
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 4) . '/bin/worker.php', $worker, '--max-units=1', '--max-seconds=120'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        // Exit codes: 0 done, 3 more pending, 4 idle; 1 failed. Provider output is never relayed.
        return is_resource($process) && proc_close($process) !== 1;
    }
}
\Synth\Bootstrap::setPath('TASKS', ['native_memory', 'fn'], static function() {
    $failed = false;
    foreach (['memory-context', 'memory-sources', 'memory-embedding'] as $worker) {
        $failed = !synth_manager_run_worker($worker) || $failed;
    }
    if ($failed) throw new RuntimeException('Native memory dispatch failed');
});

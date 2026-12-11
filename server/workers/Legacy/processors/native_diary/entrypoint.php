<?php

// Thin hook over the worker registry: the legacy manager writes queued diaries through the wait-diary worker,
// which took this work over from the dynamicprofile task.
\Synth\Bootstrap::setPath('TASKS', ['native_diary', 'fn'], static function() {
    if (!function_exists('synth_manager_run_worker')) require_once dirname(__DIR__) . '/native_memory/entrypoint.php';
    if (!synth_manager_run_worker('wait-diary')) throw new RuntimeException('Native diary dispatch failed');
});

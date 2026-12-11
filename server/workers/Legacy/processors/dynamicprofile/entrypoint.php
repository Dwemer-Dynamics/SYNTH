<?php

\Synth\Bootstrap::setAt('TASKS', 'dynamicprofile', []);
\Synth\Bootstrap::setPath('TASKS', ['dynamicprofile', 'fn'], function () {
    $enginePath = \Synth\Bootstrap::engineRoot();
    \Synth\Bootstrap::set('ENGINE_PATH', $enginePath);

    if (!\Synth\Bootstrap::has('db')) {
        \Synth\Bootstrap::set('db', new sql());
    }

    \Synth\Managers\PromptManager\TurnPrompts::commandPromptsOnce();
    require_once $enginePath . 'lib/chat_helper_functions.php';
    require_once $enginePath . 'lib/data_functions.php';
    require_once $enginePath . 'workers/Profiles/Native/dynamic_update_util.php';
    
triggerImmediateProfileProcessing();
    // Queued diaries are written by the wait-diary worker (workers/WaitDiary), not by this task.
});

<?php

if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
if ($argc!==2 || !preg_match('/^[1-9][0-9]{0,17}$/D',$argv[1])) { fwrite(STDERR,"Usage: php workers/Speech/tts_worker.php <job-id>\n");exit(2); }
$root=dirname(__DIR__, 2);
require_once $root.'/lib/runtime_bootstrap.php';
require_once $root.'/managers/TtsStudio/Native/synth_tts_worker.php';
try {
    synthRuntimeBootstrap($root,['load_general_settings'=>true,'load_stt_connector'=>false,'load_tts_connector'=>true,
        'load_narrator'=>false,'run_db_updates'=>false]);
    $outcome=synth_tts_execute_job_in_process(\Synth\Bootstrap::db(),intval($argv[1]),$root);
} catch (Throwable) {
    error_log('[SYNTH TTS] Durable speech attempt did not complete');
    exit(1);
}
if ($outcome==='failed') exit(1);

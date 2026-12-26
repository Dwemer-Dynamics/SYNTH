<?php

if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
// --max-seconds=N ends the loop after N seconds (the "tts" worker's dispatch window); without it the loop runs until stopped.
$maxSeconds=null;
if ($argc>3 || ($argc>=2 && $argv[1]!=='--loop') || ($argc===3 && !preg_match('/^--max-seconds=([1-9][0-9]{0,4})$/D',$argv[2],$window))) {
    fwrite(STDERR,"Usage: php workers/Speech/tts_dispatch.php [--loop [--max-seconds=N]]\n");exit(2);
}
if ($argc===3) $maxSeconds=intval($window[1]);
$startedAt=microtime(true);
$root=dirname(__DIR__, 2);
require_once $root.'/lib/runtime_bootstrap.php';
require_once $root.'/managers/TtsStudio/Native/synth_tts_worker.php';
$running=true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM,static function() use(&$running): void {$running=false;});
    pcntl_signal(SIGINT,static function() use(&$running): void {$running=false;});
}
try {
    synthRuntimeBootstrap($root,['load_general_settings'=>true,'load_stt_connector'=>false,'load_tts_connector'=>true,
        'load_narrator'=>false,'run_db_updates'=>false]);
    $path=synth_tts_job_input_path($root,str_repeat('0',32),true).'.dispatch-lock';
    // Recovery workers must not inherit and retain their dispatcher's single-instance lock.
    $lock=fopen($path,PHP_OS_FAMILY==='Windows'?'c':'ce');
    if ($lock===false || !chmod($path,0600)) throw new RuntimeException('Speech dispatch lock unavailable');
    if (!flock($lock,LOCK_EX|LOCK_NB)) exit(0);
    do {
        $db=\Synth\Bootstrap::db();
        $due=synth_tts_due_jobs($db);
        if ($due!==[]) {
            // Fan out overflow bursts in parallel while executing the lead job directly in this already-warm process.
            for ($i=1;$i<count($due);$i++) {
                synth_tts_launch_job(intval($due[$i]),$root);
            }
            synth_tts_execute_job_in_process($db,intval($due[0]),$root);
        }
        synth_tts_cleanup_job_inputs($db,$root);
        if ($argc===1) break;
        if ($due===[]) usleep(50000);
    } while ($running && ($maxSeconds===null || microtime(true)-$startedAt<$maxSeconds));
} catch (Throwable) {
    error_log('[SYNTH TTS] Durable speech dispatcher stopped');
    exit(1);
}

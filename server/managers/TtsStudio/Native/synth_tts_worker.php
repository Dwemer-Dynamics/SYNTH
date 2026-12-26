<?php

use Synth\Drivers\Tts\SpeechStorage;

require_once __DIR__.'/synth_tts_jobs.php';
require_once dirname(__DIR__, 3).'/lib'.'/chat_helper_functions.php';
require_once __DIR__.'/speech_cache.php';

// The durable attempt owns provider work; the OS cache lock prevents duplicate synthesis across jobs.
function synth_tts_generate_job_audio(array $entry, string $root): bool|array
{
    $key=$entry['cache_key'];
    while (!SpeechStorage::tryLockCache($key, $root)) {
        synth_protocol_assert_request_active();
        usleep(50000);
    }
    try {
        synth_protocol_assert_request_active();
        $cache=$root.'/soundcache/'.$key.'.wav';
        if (!synth_speech_cache_valid($cache)) {
            $output=synth_call_planned_npc_tts($entry['tts_plan'],$entry['text'],$entry['mood'],$entry['cache_seed']);
            if (!$output) return false;
        }
        $metadata=array_intersect_key($entry,array_flip(['request_id','turn_id','generation','utterance_id',
            'speaker_identity_id','speaker_identity','speaker']));
        $metadata['job_id']=\Synth\Bootstrap::config('SYNTH_TTS_JOB_LEASE')['id'];
        $media = synth_register_npc_tts_media($key,\Synth\Bootstrap::db(),$metadata,$root,$metadata);
        return isset($entry['autochat_message_id']) ? ($media ?? false) : $media !== null;
    } finally {
        SpeechStorage::unlockCache($key, $root);
    }
}

// Detached execution is only a wakeup: PostgreSQL admission, not process creation, guarantees recoverability.
function synth_tts_launch_job(int $id, string $root): bool
{
    if ($id<1) throw new InvalidArgumentException('Invalid speech job');
    $php=synth_npc_tts_php_binary();$worker=$root.'/workers/Speech/tts_worker.php';
    $command=PHP_OS_FAMILY==='Windows'
        ? 'cmd /C start "" /B "'.str_replace('"','\\"',$php).'" "'.str_replace('"','\\"',$worker).'" '.$id.' >NUL 2>NUL'
        : 'nohup '.escapeshellarg($php).' '.escapeshellarg($worker).' '.$id.' >/dev/null 2>&1 </dev/null &';
    $process=@popen($command,'r');
    if (!is_resource($process)) return false;
    return pclose($process)===0;
}

/**
 * Executes one durable speech job inside an already-booted PHP worker process (eliminating cold
 * PHP/Doctrine boot in persistent tts_dispatch.php) while preserving leases, OS cache locks,
 * cancellation, message settlement, and plugin wakeups.
 *
 * @return 'completed'|'skipped'|'cancelled'|'failed'
 */
function synth_tts_execute_job_in_process($db, int $jobId, string $root): string
{
    if ($jobId < 1) {
        throw new InvalidArgumentException('Invalid speech job');
    }
    $wakePlugin = static function (): void {
        try {
            \Synth\Managers\Notification\NotifyPublisher::publish('speech');
        } catch (Throwable) {
            // Best effort wakeup hint only.
        }
    };
    $settleMessage = static function () use ($db, $root, $jobId): void {
        try {
            if (\Synth\Managers\MessageHandler\MessageHandler::enabled() && is_object($db)) {
                \Synth\Managers\MessageHandler\SpeechMessages::settle($db, $jobId, $root);
            }
        } catch (Throwable) {
            error_log('[SYNTH TTS] Unable to settle the queued speech message');
        }
    };

    try {
        try {
            $ran = synth_tts_run_job(
                $db,
                $jobId,
                $root,
                static fn(array $entry): bool|array => synth_tts_generate_job_audio($entry, $root)
            );
        } catch (SYNTHProtocolCancelled) {
            // An expired attempt or old owner cannot publish; durable state decides whether recovery is allowed.
            $settleMessage();
            return 'cancelled';
        } catch (Throwable) {
            error_log('[SYNTH TTS] Durable speech attempt did not complete');
            $settleMessage();
            $wakePlugin();
            return 'failed';
        }

        $settleMessage();
        $wakePlugin();
        return $ran ? 'completed' : 'skipped';
    } finally {
        foreach ([
            'DEBUG_DATA',
            'CARTESIA_LAST_ERROR_MESSAGE',
            'INWORLD_LAST_ERROR_MESSAGE',
            'CARTESIA_REMOTE_VOICES_CACHE',
            'INWORLD_REMOTE_VOICES_CACHE',
            'SYNTH_NPC_TTS_VOICE_RESOLVED_FOR',
            'SYNTH_CLOUD_VOICE_LOOKUP_DEADLINE',
            'SYNTH_ACTIVE_TTS_PLAN',
            'SYNTH_TTS_JOB_LEASE',
            'TRACK',
            'TEMP',
        ] as $ephemeralKey) {
            \Synth\Bootstrap::forget($ephemeralKey);
        }
    }
}

// A failed status query reads as a missing row, as the legacy fetchOne did, so the caller keeps its failed-status
// response instead of an exception escaping the speech stream. Only database errors are absorbed; the rest propagate.
function synth_tts_job_status_read(callable $read): ?array
{
    try {
        return $read();
    } catch (\Doctrine\DBAL\Exception $error) {
        error_log('[SYNTH TTS] Speech job status read failed: '.get_class($error));
        return null;
    }
}

// Polling reflects durable terminal state without publishing audio or modifying jobs/status files.
function synth_tts_resolve_job_status($db, array $status, ?string $root = null): array
{
    $id=intval($status['_job_id'] ?? 0);
    unset($status['_job_id']);
    if ($id<1 || ($status['status'] ?? '')!=='pending') return $status;
    // A later admission cannot hide reusable audio, but a file alone is not proof of completed publication.
    $media=synth_resolve_npc_tts_media($status['cache_key'],$root);
    if ($media!==null) {
        try {
            synth_media_require_ready($db,$media);
            $status['status']='ready';$status['media']=$media;
            return $status;
        } catch (SynthMediaException) {
            // Publication may still be between filesystem and database writes; retain durable job semantics.
        }
    }
    $dao=\Synth\Core\DbManager\Dao\WorkerJobDao::current($db);
    $row=synth_tts_job_status_read(static fn()=>$dao->ttsStatusById(intval($id),strval($status['cache_key'])));
    // The pending file can become visible before admission commits. Match WorkerJob::speechPending.
    $age = time() - intval($status['updated_at'] ?? 0);
    if (!$row && $age >= 0 && $age < 30) return $status;
    if (!$row || in_array($row['state'],['failed','cancelled','stale'],true) || !in_array($row['within_deadline'],[true,'t',1,'1'],true)) {
        // Status belongs to immutable audio, not the last writer: another live owner may still produce it.
        // Keep ordinary polling on the primary key; only failed owners need the active-job lookup.
        $other=synth_tts_job_status_read(static fn()=>$dao->ttsActiveByCacheKey(strval($status['cache_key'])));
        if (!$other || !in_array($other['state'],['pending','running'],true)
            || !in_array($other['within_deadline'],[true,'t',1,'1'],true)) {
            $status['status']='failed';$status['error_code']='synthesis_failed';
        }
    }
    return $status;
}

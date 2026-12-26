<?php

require_once dirname(__DIR__, 3).'/managers/ListenerManager/Native/request.php';
require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/response.php';
require_once __DIR__.'/synth_tts_plan.php';

// Credential-bearing snapshots live outside the document root, with one private directory per server.
function synth_tts_job_input_path(string $root, string $id, bool $create = false): string
{
    $server=realpath($root);
    if ($server===false || !preg_match('/^[a-f0-9]{32}$/D',$id)) throw new LogicException('Invalid speech input identity');
    $euidSuffix = function_exists('posix_geteuid') ? ('-' . posix_geteuid()) : '';
    $directory=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).'/synth-tts-'.substr(hash('sha256',$server),0,24).$euidSuffix;
    if ($create && !is_dir($directory) && !@mkdir($directory,0700) && !is_dir($directory)) {
        throw new RuntimeException('Private speech storage unavailable');
    }
    if (!is_dir($directory) || is_link($directory)
        || (PHP_OS_FAMILY!=='Windows' && ((fileperms($directory)&0077)!==0
            || (function_exists('posix_geteuid') && fileowner($directory)!==posix_geteuid())))) {
        throw new RuntimeException('Private speech storage is not isolated');
    }
    return $directory.'/'.$id.'.json';
}

// Validate the frozen speech role against this exact ingress snapshot, never a display-name registry.
function synth_tts_job_validate_entry($db, array $entry, array $event, string $root): ?int
{
    $plan=$entry['tts_plan'] ?? null;
    if (($event['protocol_version'] ?? null)!==2 || !synth_protocol_owns_dialogue_turn($event)
        || !is_array($plan) || empty($plan['portable'])
        || !in_array($plan['inputs']['TTSFUNCTION'] ?? '',['xtts-fastapi','chatterbox','pockettts','cartesia','inworld'],true)
        || !is_string($entry['speaker'] ?? null) || !is_string($entry['cache_seed'] ?? null)
        || ($entry['cache_key'] ?? null)!==md5($entry['cache_seed'])
        || ($entry['text'] ?? null)!==($plan['text'] ?? null) || ($entry['mood'] ?? null)!==($plan['mood'] ?? null)
        || !is_string($entry['utterance_id'] ?? null)
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D',$entry['utterance_id'])) {
        throw new LogicException('Invalid durable speech input');
    }
    synth_validate_tts_plan($plan,$entry['cache_seed'],$entry['speaker'],$root);
    $identity=synth_protocol_response_speaker($entry['speaker'],$plan['inputs']['SYNTH_SPEECH_ROLE'] ?? 'npc',$event,$db);
    if ($identity===null || synth_protocol_canonical_json($identity)!==synth_protocol_canonical_json($entry['speaker_identity'] ?? null)) {
        throw new LogicException('Durable speech actor mismatch');
    }
    return isset($identity['kind']) ? null : synth_protocol_actor_identity_id($db,$identity);
}

// Admission is idempotent per utterance and stores only an opaque input reference/hash in general job metadata.
// The v2 API passes its explicit claimed owner; legacy callers keep the claimed request globals and leases.
function synth_tts_enqueue_job($db, array $entry, string $root, ?SYNTHClaimedRequest $owner = null, ?int $messageId = null): int
{
    if ($owner!==null) {
        $event=$owner->event;
        synth_protocol_assert_owner_active($db,$event);
    } else {
        if (empty(\Synth\Bootstrap::claimedRequest())) throw new LogicException('Speech admission requires an owner');
        $event=\Synth\Bootstrap::requestEvent()['json'];
        synth_protocol_assert_request_active();
    }
    $actor=synth_tts_job_validate_entry($db,$entry,$event,$root);
    $input=array_intersect_key($entry,array_flip(['speaker','text','mood','cache_seed','cache_key','tts_plan','speaker_identity','utterance_id']));
    if ($messageId !== null) {
        require_once dirname(__DIR__, 2).'/Conversation/Rechat/synth_autochat.php';
        if (!synth_autochat_selected($event) || !synth_tts_requires_single_attempt($entry['tts_plan'], $event)
            || $entry['utterance_id'] !== synth_autochat_utterance_id($event)
            || !in_array('dialogue.autochat_ordered.v1', $event['capabilities'] ?? [], true)) {
            throw new LogicException('Invalid ordered player speech');
        }
        $input['autochat_message_id'] = $messageId;
    }
    $input['protocol_event']=$event;
    $input['request_id']=$event['request_id'];$input['turn_id']=$event['turn_id'];$input['generation']=$event['generation'];
    $input['speaker_identity_id']=$actor;
    $bytes=json_encode($input,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    if (strlen($bytes)>1048576) throw new LengthException('Speech input exceeds its bound');
    $hash=hash('sha256',$bytes);$id=bin2hex(random_bytes(16));
    $path=synth_tts_job_input_path($root,$id,true);
    $file=@fopen($path,'x');$keep=false;
    if ($file===false) throw new RuntimeException('Unable to create private speech input');
    try {
        if (!@chmod($path,0600) || fwrite($file,$bytes)!==strlen($bytes) || !fflush($file)) {
            throw new RuntimeException('Unable to persist private speech input');
        }
        fclose($file);$file=null;
        $admit=static function($connection) use($db,$event,$input,$hash,$id,$actor,$root,&$keep): int {
            if (!\Synth\Core\DbManager\Dao\TtsStudioDao::speechOriginExists($connection,$event,hash('sha256',synth_protocol_canonical_json($event))))
                throw new LogicException('Speech ingress mismatch');
            if ($row=\Synth\Core\DbManager\Dao\TtsStudioDao::admittedJob($connection,$event,$input['utterance_id'])) {
                if (!hash_equals($hash,$row['input_sha256'])) throw new LogicException('Speech utterance input changed');
                $jobId=intval($row['id']);
            } else {
                $payload=json_encode(['schema'=>'synth.tts.job.v1','context_sequence'=>$event['context_sequence'],
                    'input_id'=>$id,'input_sha256'=>$hash] + array_intersect_key($input, ['autochat_message_id'=>true]),JSON_THROW_ON_ERROR);
                $jobId=\Synth\Core\DbManager\Dao\TtsStudioDao::admitJob($connection,$event,$actor,$input['utterance_id'],$input['cache_key'],$payload);
            }
            if (isset($input['autochat_message_id'])) {
                \Synth\Core\Entities\System\WorkerJob::bindAutoChat($connection, $input, $jobId);
            }
            // Attach the durable id even on replay. Storage preserves ready audio and other live owners.
            if (!synth_write_npc_tts_status($input['cache_key'],'pending',
                ['job_id'=>$jobId,'utterance_id'=>$input['utterance_id']],$root)) {
                throw new RuntimeException('Unable to publish admitted speech status');
            }
            // Retain the input even if an outer transaction later fails; no recovery ever trusts an unregistered file.
            $keep=!$row;
            return $jobId;
        };
        return $owner!==null ? $db->withClaimedRequestLock($owner,$admit,2000) : $db->withNativeRequestLock($admit,2000);
    } finally {
        if (is_resource($file)) fclose($file);
        if (!$keep) @unlink($path);
    }
}

// Every provider wait and publication checks the exact attempt token; only a live token may renew itself.
function synth_tts_assert_job_lease($db, array $lease): void
{
    $id=intval($lease['id'] ?? 0);$token=strval($lease['token'] ?? '');
    $event=\Synth\Bootstrap::requestEvent()['json'];
    if (!\Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->ttsLeaseActive($id,$token,strval($event['session_id']),strval($event['request_id']),intval($event['generation']),
        strval($event['turn_id']),strval($event['context_sequence']))) throw new SYNTHProtocolCancelled('speech_lease_lost');
    if (isset($lease['binding']) && !\Synth\Core\Entities\System\WorkerJob::autoChatPending($db,$id,$token,$lease['binding'])) {
        throw new SYNTHProtocolCancelled('speech_binding_changed');
    }
    if (microtime(true)-($lease['heartbeat_at'] ?? 0)>=1) {
        if (!\Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->renewTtsLease($id,$token)) throw new SYNTHProtocolCancelled('speech_lease_lost');
        \Synth\Bootstrap::setAt('SYNTH_TTS_JOB_LEASE', 'heartbeat_at', microtime(true));
    }
}

// Bind verified ingress and immutable input, claim a bounded attempt, then generate without a database lock.
function synth_tts_run_job($db, int $jobId, string $root, callable $generate): bool
{
    if (!$db->isTransactionIdle()) throw new LogicException('Speech worker requires an idle database connection');
    $job=\Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->ttsJobWithEvent(intval($jobId));
    if (!$job) return false;
    $keys=['db','SYNTH_REQUEST_EVENT','SYNTH_PROTOCOL_REQUEST_CLAIMED','SYNTH_TTS_JOB_LEASE'];
    $saved=array_intersect_key(\Synth\Bootstrap::snapshot(),array_flip($keys));$token=null;
    try {
        $event=synth_protocol_decode_json($job['canonical_event']);
        $payload=synth_protocol_decode_json($job['payload']);
        if (!is_array($event) || !is_array($payload)
            || !hash_equals($job['event_sha256'],hash('sha256',synth_protocol_canonical_json($event)))
            || ($event['context_sequence'] ?? null)!==($payload['context_sequence'] ?? null)) throw new LogicException('Speech job ingress mismatch');
        \Synth\Bootstrap::set('db', $db);\Synth\Bootstrap::set('SYNTH_REQUEST_EVENT', synth_normalize_json_event($event));
        \Synth\Bootstrap::set('SYNTH_PROTOCOL_REQUEST_CLAIMED', true);
        \Synth\Bootstrap::forget('SYNTH_TTS_JOB_LEASE');
        synth_protocol_assert_request_active();
        $path=synth_tts_job_input_path($root,strval($payload['input_id'] ?? ''));
        $size=@filesize($path);
        if (is_link($path) || !is_int($size) || $size<1 || $size>1048576
            || (PHP_OS_FAMILY!=='Windows' && (fileperms($path)&0077)!==0)) throw new LogicException('Speech input unavailable');
        $bytes=file_get_contents($path);
        if (!hash_equals(strval($payload['input_sha256'] ?? ''),hash('sha256',$bytes))) throw new LogicException('Speech input changed');
        $input=json_decode($bytes,true,64,JSON_THROW_ON_ERROR);
        if (($input['autochat_message_id'] ?? null) !== ($payload['autochat_message_id'] ?? null)
            || synth_protocol_canonical_json($input['protocol_event'] ?? null)!==synth_protocol_canonical_json($event)
            || ($input['cache_key'] ?? null)!==$job['cache_key'] || ($input['utterance_id'] ?? null)!==$job['utterance_id']) {
            throw new LogicException('Speech input owner mismatch');
        }
        $actor=synth_tts_job_validate_entry($db,$input,$event,$root);
        if ($actor!==($job['actor_identity_id']===null ? null : intval($job['actor_identity_id']))) throw new LogicException('Speech job actor mismatch');
        // Pin before claiming. A cancelled or expired attempt can still be inside provider I/O.
        $driver = $input['tts_plan']['inputs']['TTSFUNCTION'];
        if (in_array($driver, ['cartesia', 'inworld'], true)) {
            require_once dirname(__DIR__, 3) . '/drivers/tts/TtsProviderRegistry.php';
            \Synth\Drivers\Tts\TtsProviderRegistry::load($driver);
            $pin = \Synth\Managers\TtsStudio\CloudVoiceClone::speechPin($driver);
        }
        $messageId = $input['autochat_message_id'] ?? null;
        $attempt=$db->withNativeRequestLock(static function($connection) use($jobId,$messageId): ?array {
            return \Synth\Core\Entities\System\WorkerJob::claimSpeechAttempt($connection,$jobId,$messageId);
        },2000);
        if ($attempt===null) return false;
        $token=$attempt['lease_token'];
        \Synth\Bootstrap::set('SYNTH_TTS_JOB_LEASE', ['id'=>$jobId,'token'=>$token,'heartbeat_at'=>microtime(true)]);
        // An expired lease cannot tell us whether the player provider already accepted the request.
        $autoChat = synth_tts_requires_single_attempt($input['tts_plan'], $event);
        if ($autoChat && intval($attempt['attempts']) !== 1) throw new LogicException('Uncertain player speech attempt');
        if ($messageId !== null) {
            \Synth\Bootstrap::setAt('SYNTH_TTS_JOB_LEASE', 'binding', [
                'message_id'=>$messageId, 'utterance_id'=>$input['utterance_id'], 'cache_key'=>$input['cache_key'],
                'actor'=>$actor, 'input_sha256'=>$payload['input_sha256'], 'input_id'=>$payload['input_id'],
            ]);
            synth_protocol_assert_request_active();
        }
        $generated = $generate($input);
        if (!$generated) throw new RuntimeException('Speech generation failed');
        return $db->withNativeRequestLock(static function($connection) use($db,$jobId,$token,$input,$root,$generated): bool {
            $status=\Synth\Drivers\Tts\SpeechStorage::completedStatus($input['cache_key'],$root,$db);
            if (($status['status'] ?? '')!=='ready' || !is_array($status['media'] ?? null)) throw new RuntimeException('Speech media unavailable');
            // Pin the object actually registered under this attempt's cache lock.
            $mediaId = null;
            if (isset($input['autochat_message_id'])) {
                if (!is_array($generated) || $generated !== $status['media']) throw new RuntimeException('Player speech media changed');
                $mediaId = $generated['media_id'];
            }
            \Synth\Core\Entities\System\WorkerJob::finishSpeechAttempt($connection,$jobId,$token,$mediaId);
            return true;
        },2000);
    } catch (Throwable $error) {
        if ($token!==null) {
            $ownerCancelled=$error instanceof SYNTHProtocolCancelled && $error->getMessage()!=='speech_lease_lost';
            $terminal=($autoChat ?? false) || $ownerCancelled || $error instanceof LogicException || $error instanceof JsonException;
            $state=$ownerCancelled ? 'cancelled' : 'failed';
            try { \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->failTtsAttempt(intval($jobId),$token,$terminal,$state); }
            catch (Throwable $failure) { throw new RuntimeException('Unable to record speech failure', 0, $failure); }
        } elseif ($error instanceof SYNTHProtocolCancelled || $error instanceof LogicException || $error instanceof JsonException) {
            // Invalid queued input is terminal, but a competing live attempt keeps its state/token.
            $state=$error instanceof SYNTHProtocolCancelled ? 'cancelled' : 'failed';
            try { \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->retireInvalidTtsInput(intval($jobId),$state); }
            catch (Throwable $failure) { throw new RuntimeException('Unable to retire invalid speech input', 0, $failure); }
        }
        throw $error;
    } finally {
        foreach($keys as $key) {
            \Synth\Bootstrap::forget($key);
            if(array_key_exists($key,$saved)) \Synth\Bootstrap::set($key, $saved[$key]);
        }
    }
}

// A scheduler selects only bounded, attributable current work; legacy/unowned jobs are never adopted.
function synth_tts_due_jobs($db): array
{
    if (!$db->isTransactionIdle()) throw new LogicException('Speech dispatch requires an idle database connection');
    try { \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->retireExpiredTtsWork(); }
    catch (Throwable $failure) { throw new RuntimeException('Unable to retire expired speech work', 0, $failure); }
    return \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->dueTtsJobIds();
}

// Retire only hash-matching private inputs belonging to terminal native jobs; preserve altered files for inspection.
function synth_tts_cleanup_job_inputs($db, string $root): int
{
    $removed=0;
    foreach(\Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->ttsJobsToClean() as $row) {
        $payload=synth_protocol_decode_json($row['payload']);
        $path=synth_tts_job_input_path($root,strval($payload['input_id'] ?? ''));
        $state='missing';
        if (file_exists($path) || is_link($path)) {
            $state='changed';
            if (!is_link($path) && is_file($path) && hash_equals(strval($payload['input_sha256'] ?? ''),strval(@hash_file('sha256',$path)))) {
                if (!@unlink($path)) throw new RuntimeException('Unable to retire private speech input');
                $state='removed';++$removed;
            }
        }
        try { \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->markTtsInputCleanup(intval($row['id']),$state); }
        catch (Throwable $failure) { throw new RuntimeException('Unable to record speech input cleanup', 0, $failure); }
    }
    return $removed;
}

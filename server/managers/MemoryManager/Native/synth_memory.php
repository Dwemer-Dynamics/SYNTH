<?php

use Synth\Managers\MemoryManager\ConversationWindow;

require_once dirname(__DIR__, 3).'/managers/MessageHandler/Native/synth_protocol_state.php';

// Match the existing 384-dimensional embedding service without accepting SQL-shaped or nonfinite values.
function synth_memory_vector_json(array $vector): string
{
    if (!array_is_list($vector) || count($vector)!==384) throw new InvalidArgumentException('Invalid memory vector dimensions');
    foreach ($vector as $value) {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || abs($value)>3.402823466e38) {
            throw new InvalidArgumentException('Invalid memory vector value');
        }
    }
    return json_encode($vector,JSON_THROW_ON_ERROR);
}

// Optional enrichment may fail without losing accepted text, but cancellation must still fence publication.
function synth_memory_optional_embedding(string $text, ?callable $embed): ?array
{
    try {
        $embedding = $embed === null ? null : $embed($text);
        if ($embedding !== null) synth_memory_vector_json($embedding);
        return $embedding;
    } catch (SYNTHProtocolCancelled $error) {
        throw $error;
    } catch (Throwable $error) {
        Logger::warn('Native memory embedding unavailable; retaining text recall.');
        return null;
    }
}

// Queue only a fully visible frozen batch; current actor/request ownership is checked under both locks.
function synth_memory_enqueue($db, int $batchId): ?int
{
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db,$batchId) {
        $batches = \Synth\Core\DbManager\Dao\MemoryBatchDao::current($db);
        $jobs = \Synth\Core\DbManager\Dao\WorkerJobDao::current($db);
        $batch = synth_memory_dao_call('Unable to resolve memory job input',
            static fn() => $batches->visibleBatch(synth_memory_visible_batch_cte($db,$event),$batchId));
        if (!$batch) return null;
        $owner=synth_memory_response_context($connection,$db,$event);
        if (intval($owner['target_identity_id'] ?? 0)!==intval($batch['actor_identity_id'])) return null;
        synth_memory_dao_call('Unable to lock memory job owner',static fn() => $batches->lockActorMemory($batch['actor_identity_id']));
        // The initial read precedes the actor lock; an archive may have committed while we waited.
        $visible = synth_memory_dao_call('Unable to recheck memory input',
            static fn() => $batches->isBatchVisible(synth_memory_visible_batch_cte($db,$event),$batchId));
        if (!$visible) return null;
        synth_memory_dao_call('Unable to retire expired memory jobs',static fn() => $jobs->retireExpiredMemoryJobsForActor($batch['actor_identity_id']));
        $created = synth_memory_dao_call('Unable to enqueue native memory',
            static fn() => $jobs->enqueueMemoryJob($event['session_id'],$event['request_id'],$event['turn_id'],$event['generation'],
                $batch['actor_identity_id'],$batchId,$event['context_sequence']));
        if ($created !== null) return $created;
        return synth_memory_dao_call('Unable to read existing memory job',
            static fn() => $jobs->findLiveMemoryJobId($batchId,$event['session_id'],$event['request_id'],$event['generation']));
    },2000);
}

// DAO statements throw Doctrine exceptions; each site keeps the failure message it always reported.
function synth_memory_dao_call(string $message, callable $statement)
{
    try {
        return $statement();
    } catch (\Doctrine\DBAL\Exception $error) {
        throw new RuntimeException($message,0,$error);
    }
}

// Claims and expired-lease replacement are atomic; each attempt receives an independent fencing token.
function synth_memory_claim($db, int $jobId): ?array
{
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db,$jobId) {
        if (!synth_memory_lock_job_input($connection,$db,$event,$jobId)) return null;
        $jobs = \Synth\Core\DbManager\Dao\WorkerJobDao::current($db);
        synth_memory_dao_call('Unable to retire expired memory attempt',
            static fn() => $jobs->retireExpiredMemoryAttempt($jobId,$event['session_id'],$event['request_id'],$event['generation']));
        $token = bin2hex(random_bytes(16));
        $job = synth_memory_dao_call('Unable to claim native memory job',
            static fn() => $jobs->claimMemoryAttempt($token,$jobId,$event['session_id'],$event['request_id'],$event['generation'],(string)$event['context_sequence']));
        if (!$job) return null;
        $batch = synth_memory_dao_call('Claimed memory batch unavailable',
            static fn() => \Synth\Core\DbManager\Dao\MemoryBatchDao::current($db)->claimedInput(intval($job['memory_batch_id'])));
        if (!$batch) throw new RuntimeException('Claimed memory batch unavailable');
        return array_merge($job,$batch);
    },2000);
}

// Normalize accepted text before optional provider work or durable storage.
function synth_memory_validate_summary(string $summary): string
{
    $summary=trim($summary);
    if ($summary==='' || strlen($summary)>65536 || str_contains($summary,"\0") || !mb_check_encoding($summary,'UTF-8')) {
        throw new InvalidArgumentException('Invalid native memory summary');
    }
    return $summary;
}

// Caller holds the request and actor locks. The checkpoint remains private until atomic publication.
function synth_memory_checkpoint_locked($connection,array $event,int $jobId,string $token,?string $inputHash=null,?string $summary=null): ?string
{
    $jobs=\Synth\Core\DbManager\Dao\WorkerJobDao::current();
    $job=synth_memory_dao_call('Unable to read native memory checkpoint',
        static fn() => $jobs->lockMemoryCheckpoint($jobId,$event['session_id'],$event['request_id'],$event['generation'],$event['turn_id'],strval($event['context_sequence']),$token));
    if (!$job) throw new SYNTHProtocolCancelled('memory_lease_lost');
    if ($inputHash!==null && !hash_equals($job['input_sha256'],$inputHash)) throw new LogicException('Native memory input changed');
    $payload=json_decode($job['payload'],true,flags:JSON_THROW_ON_ERROR);
    if (!is_array($payload)) throw new LogicException('Invalid native memory checkpoint');
    if (array_key_exists('accepted_summary',$payload)) {
        $saved=$payload['accepted_summary'];
        $fields=['schema','job_id','batch_id','input_sha256','summary','summary_sha256'];
        if (!is_array($saved) || count($saved)!==count($fields) || array_diff(array_keys($saved),$fields)
            || ($saved['schema'] ?? null)!=='synth.memory.checkpoint.v1' || ($saved['job_id'] ?? null)!==$jobId
            || ($saved['batch_id'] ?? null)!==intval($job['memory_batch_id'])
            || !is_string($saved['input_sha256'] ?? null) || !hash_equals($job['input_sha256'],$saved['input_sha256'])
            || !is_string($saved['summary'] ?? null) || !is_string($saved['summary_sha256'] ?? null)
            || !hash_equals(hash('sha256',$saved['summary']),$saved['summary_sha256'])) {
            throw new LogicException('Invalid native memory checkpoint');
        }
        if (synth_memory_validate_summary($saved['summary'])!==$saved['summary']
            || ($summary!==null && !hash_equals($saved['summary'],$summary))) {
            throw new LogicException('Native memory checkpoint mismatch');
        }
        return $saved['summary'];
    }
    if ($summary===null) return null;
    $summary=synth_memory_validate_summary($summary);
    $checkpoint=['schema'=>'synth.memory.checkpoint.v1','job_id'=>$jobId,'batch_id'=>intval($job['memory_batch_id']),
        'input_sha256'=>$job['input_sha256'],'summary'=>$summary,'summary_sha256'=>hash('sha256',$summary)];
    $written=synth_memory_dao_call('Unable to retain native memory checkpoint',
        static fn() => $jobs->retainMemoryCheckpoint($jobId,json_encode($checkpoint,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$token));
    if (!$written) throw new SYNTHProtocolCancelled('memory_lease_lost');
    return $summary;
}

// Every checkpoint read/write revalidates the original owner, current lease and saved source dependencies.
function synth_memory_checkpoint($db,int $jobId,string $token,string $inputHash,?string $summary=null): ?string
{
    return $db->withNativeRequestLock(static function($connection,array $event) use($db,$jobId,$token,$inputHash,$summary) {
        if (!synth_memory_lock_job_input($connection,$db,$event,$jobId)) throw new SYNTHProtocolCancelled('memory_lease_lost');
        return synth_memory_checkpoint_locked($connection,$event,$jobId,$token,$inputHash,$summary);
    },2000);
}

// Publish a bounded result only from the current lease, atomically marking the job ready.
function synth_memory_complete($db, int $jobId, string $token, string $summary, ?array $embedding = null, int $conversationCount = 0): int
{
    $summary = synth_memory_validate_summary($summary);
    $summaries = ConversationWindow::summaries($summary, $conversationCount);
    $vector = $embedding === null ? null : synth_memory_vector_json($embedding);
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db,$jobId,$token,$summary,$summaries,$vector) {
        if (!synth_memory_lock_job_input($connection,$db,$event,$jobId)) throw new SYNTHProtocolCancelled('memory_lease_lost');
        $checkpoint=synth_memory_checkpoint_locked($connection,$event,$jobId,$token);
        if ($checkpoint!==null && !hash_equals($checkpoint,$summary)) throw new LogicException('Native memory checkpoint mismatch');
        $saved = synth_memory_dao_call('Unable to publish native memory',
            static fn() => \Synth\Core\Entities\System\MemorySummary::publishFromJob(
                $db,$jobId,$event['session_id'],$event['request_id'],$event['generation'],$token,$summaries,(string)$event['context_sequence'],$vector));
        if (!$saved) throw new SYNTHProtocolCancelled('memory_lease_lost');
        foreach ($saved as $entry) {
            \Synth\Managers\ExtensionManager\CommittedEvents::stored($db, 'summary', $entry['playthrough_id'], intval($entry['id']));
        }
        return intval($saved[0]['id']);
    },2000);
}

// Claims and publication serialize with archive decisions, then recheck complete source visibility.
function synth_memory_lock_job_input($connection, $db, array $event, int $jobId): bool
{
    $batches=\Synth\Core\DbManager\Dao\MemoryBatchDao::current($db);
    $job=synth_memory_dao_call('Unable to resolve memory job owner',
        static fn() => \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->memoryJobOwner($jobId,$event['session_id'],$event['request_id'],$event['generation']));
    if (!$job) return false;
    synth_memory_dao_call('Unable to lock memory job input',static fn() => $batches->lockActorMemory($job['actor_identity_id']));
    return synth_memory_dao_call('Unable to validate memory job input',
        static fn() => $batches->isBatchVisibleToActor(synth_memory_visible_batch_cte($db,$event),intval($job['memory_batch_id']),intval($job['actor_identity_id'])));
}

// Store only a fixed failure code; provider bodies and credentials never enter the retry record.
function synth_memory_fail($db, int $jobId, string $token): bool
{
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db,$jobId,$token) {
        return synth_memory_dao_call('Unable to record native memory failure',
            static fn() => \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->failMemoryAttempt($jobId,$event['session_id'],$event['request_id'],$event['generation'],$token,(string)$event['context_sequence']));
    },2000);
}

// The caller binds the original request; generation runs outside locks and cannot publish after lease loss.
function synth_memory_process_job($db, int $jobId, callable $generate, ?callable $embed = null): ?int
{
    if (!$db->isTransactionIdle()) throw new LogicException('Memory providers require an idle database connection');
    $job = synth_memory_claim($db,$jobId);
    if (!$job) return null;
    $previousLease = \Synth\Bootstrap::config('SYNTH_MEMORY_JOB_LEASE') ?? null;
    \Synth\Bootstrap::set('SYNTH_MEMORY_JOB_LEASE', ['id'=>$jobId,'token'=>$job['lease_token'],'transport_started'=>false]);
    try {
        $input = json_decode($job['input_payload'],true,flags:JSON_THROW_ON_ERROR);
        $count = count(ConversationWindow::starts($input));
        $summary = synth_memory_checkpoint($db,$jobId,$job['lease_token'],$job['input_sha256']);
        if ($summary===null) {
            $summary=synth_memory_validate_summary($generate($input));
            ConversationWindow::summaries($summary, $count);
            $summary=synth_memory_checkpoint($db,$jobId,$job['lease_token'],$job['input_sha256'],$summary);
        }
        $embedding = $count === 0 ? synth_memory_optional_embedding($summary,$embed) : null;
        return synth_memory_complete($db,$jobId,$job['lease_token'],$summary,$embedding,$count);
    } catch (\Synth\Drivers\Llm\ModelBusy) {
        if (\Synth\Drivers\Llm\ModelSlot::canDeferAttempt('SYNTH_MEMORY_JOB_LEASE', $jobId, $job['lease_token'])) {
            \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->deferModelAttempt($jobId, $job['lease_token']);
        } else {
            synth_memory_fail($db, $jobId, $job['lease_token']);
        }
        return null;
    } catch (SYNTHProtocolCancelled $error) {
        throw $error;
    } catch (Throwable $error) {
        synth_memory_fail($db,$jobId,$job['lease_token']);
        throw $error;
    } finally {
        if ($previousLease === null) \Synth\Bootstrap::forget('SYNTH_MEMORY_JOB_LEASE');
        else \Synth\Bootstrap::set('SYNTH_MEMORY_JOB_LEASE', $previousLease);
    }
}

// Derived memory is usable only when every direct and inherited source is visible to this exact reader/save.
function synth_memory_visible_batch_cte($db, array $event, string $actor = '', ?int $journalReaderIdentityId = null): string
{
    // Management may inspect one exact saved NPC, but never union different readers' source visibility.
    if ($journalReaderIdentityId!==null && ($journalReaderIdentityId<1 || $actor!=='')) {
        throw new InvalidArgumentException('Memory inspection requires one exact saved actor.');
    }
    // Cache visible IDs and their captured game clocks; dependency probes share actor/audience resolution.
    // Reject frozen UTC/unknown clocks before checkpoint recovery or prior-summary reuse.
    return \Synth\Core\DbManager\Dao\MemoryHistorySql::visibleBatches(synth_protocol_history_cte($db,$event,$actor,null,false,false,$journalReaderIdentityId,false,
        $journalReaderIdentityId===null?'diary':'middleterm'));
}

// Select one chronological scene/time group; do not truncate a line or mix unknown locations.
function synth_memory_build_batch(array $rows, int $minimumEvents, int $intervalTicks, int $settledCutoff = PHP_INT_MAX, int $tokens = 1024): ?array
{
    return ConversationWindow::capture($rows, $minimumEvents, $intervalTicks, $settledCutoff, $tokens);
}

// Memory work uses persisted actors only. A write here would invert the memory and identity lock order.
function synth_memory_persisted_actor_id($db, array $identity): ?int
{
    if (isset($identity['kind'])) return null;
    return \Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->idByIdentity(
        '0x'.synthNormalizeRuntimeFormId($identity['form_id']), $identity['origin_plugin'], $identity['playthrough_id']);
}

// Resolve coverage, scheduling and execution to the same proven responder under the native owner lock.
function synth_memory_response_context($connection, $db, array $event): ?array
{
    // Rechat validates the prepared NPC role inside the history scope itself.
    if (!synth_protocol_owns_rechat($event) && synth_protocol_owned_response_role()!=='npc') return null;
    // The same ancestry row supplies the reader, save and clock even without a fresh rechat scene.
    $row=synth_memory_dao_call('Unable to read memory owner',
        static fn() => \Synth\Core\DbManager\Dao\HistoryEventDao::current($db)->readerFrontier(synth_protocol_history_cte($db,$event)));
    if (intval($row['reader_identity_id'] ?? 0)<1) return null;
    return ['target_identity_id'=>$row['reader_identity_id'],'playthrough_id'=>$row['playthrough_id'],
        'context_payload'=>$row['context_payload']];
}

// Rebase one eligible descendant; manual corrections require approval for this exact frozen input.
function synth_memory_rebuild_batch($db): ?int
{
    return $db->withNativeRequestLock(static function($connection,array $event) use ($db) {
        $context=synth_memory_response_context($connection,$db,$event);
        if (!$context || !$context['target_identity_id']) return null;
        $batches=\Synth\Core\DbManager\Dao\MemoryBatchDao::current($db);
        synth_memory_dao_call('Unable to lock memory rebuild',static fn() => $batches->lockActorMemory($context['target_identity_id']));
        $source=synth_memory_dao_call('Unable to select memory rebuild',
            static fn() => $batches->nextRebuildSource(synth_memory_visible_batch_cte($db,$event)));
        if (!$source) return null;
        $input=json_decode($source['input_payload'],true,flags:JSON_THROW_ON_ERROR);
        $input['previous_summary']=['id'=>intval($source['previous_id']),'summary'=>$source['previous_text']];
        if (intval($source['summary_revision'])>0) $input['previous_summary']['revision']=intval($source['summary_revision']);
        $json=json_encode($input,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $id=synth_memory_dao_call('Unable to freeze rebuilt memory',
            static fn() => $batches->insertRebuiltBatch($source['actor_identity_id'],$source['playthrough_id'],$event['session_id'],$event['generation'],$source['capture_sequence'],
                hash('sha256',$json),$json,$source['packed_message'],$source['first_gamets'],$source['last_gamets']));
        synth_memory_dao_call('Unable to freeze rebuild dependencies',static function() use ($batches,$id,$source) {
            $batches->copySources($id,$source['id']);
            $batches->freezeSummarySource($id,$source['previous_id'],$source['summary_revision']);
            $batches->freezeRebuildLink($id,$source['root_id']);
        });
        synth_memory_dao_call('Unable to retire replaced memory work',
            static fn() => \Synth\Core\DbManager\Dao\WorkerJobDao::current($db)->cancelRebuiltMemoryJobs(intval($source['id'])));
        return $id;
    },2000);
}

// Capture immutable inputs only. Scheduling/provider execution is a separate integration boundary.
function synth_memory_capture_batch($db, int $minimumEvents = 5, int $intervalTicks = 1000000): ?int
{
    if ($minimumEvents < 1 || $minimumEvents > 150 || $intervalTicks < 1) {
        throw new InvalidArgumentException('Invalid native memory batch limits');
    }
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db, $minimumEvents, $intervalTicks) {
        $context=synth_memory_response_context($connection,$db,$event);
        if (!$context || !$context['target_identity_id']) return null;
        // Different runtime sessions can share an actor. Serialize coverage decisions for that actor too.
        $batches=\Synth\Core\DbManager\Dao\MemoryBatchDao::current($db);
        synth_memory_dao_call('Unable to lock native memory coverage',static fn() => $batches->lockActorMemory($context['target_identity_id']));
        $payload = json_decode($context['context_payload'], true, flags: JSON_THROW_ON_ERROR);
        $gameTime = intval($payload['world']['game_time_ticks'] ?? 0);
        $settledCutoff = $gameTime - intval(1 / 0.0000024);
        if ($settledCutoff <= 0) return null;
        // Reuse the existing one-game-hour settlement window; ancestry is the authority, not game time.
        $rows = synth_memory_dao_call('Unable to read native memory sources',
            static fn() => $batches->uncoveredMemoryEvents(synth_memory_visible_batch_cte($db, $event), $intervalTicks, $settledCutoff, $minimumEvents, ConversationWindow::QUIET_TICKS));
        if (!$rows) return null;
        $settings = (new \Synth\Core\DbManager\Connectors\LLMConnector())->getById(intval(\Synth\Drivers\Llm\ModelSlot::role('CORE_CONNECTOR_SUMMARY') ?? 0));
        $batch = synth_memory_build_batch($rows, $minimumEvents, $intervalTicks, $settledCutoff, ConversationWindow::tokenBudget($settings ?: []));
        if ($batch === null) return null;
        // Freeze the latest strictly earlier, fully visible summary; never attach mutable/latest-global memory at execution.
        $previous = synth_memory_dao_call('Unable to resolve prior native memory',
            static fn() => $batches->priorSummary(synth_memory_visible_batch_cte($db,$event),$batch['first_gamets']));
        if ($previous) $batch['input_payload']['previous_summary']=['id'=>intval($previous['id']),'summary'=>$previous['summary']];
        if ($previous && intval($previous['summary_revision'])>0) {
            $batch['input_payload']['previous_summary']['revision']=intval($previous['summary_revision']);
        }
        $json = json_encode($batch['input_payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $batch['source_hash'] = hash('sha256',$json);
        // Pin the snapshot that supplied the evidence. A rechat scene can be newer than its owning request.
        $createdId = synth_memory_dao_call('Unable to freeze native memory input',
            static fn() => $batches->insertFrozenBatch($context['target_identity_id'],$context['playthrough_id'],$event['session_id'],$event['generation'],
                $rows[0]['capture_sequence'],$batch['source_hash'],$json,$batch['packed_message'],$batch['first_gamets'],$batch['last_gamets']));
        if ($createdId === null) {
            // READ COMMITTED sees a concurrently committed identical batch on this new statement.
            $existing = synth_memory_dao_call('Native memory batch conflict unavailable',
                static fn() => $batches->findBatchIdBySourceHash($context['target_identity_id'],$batch['source_hash']));
            if ($existing === null) throw new RuntimeException('Native memory batch conflict unavailable');
            return $existing;
        }
        synth_memory_dao_call('Unable to freeze native memory dependencies',static fn() => $batches->freezeSourcesFromInput($createdId,$json));
        if ($previous) {
            synth_memory_dao_call('Unable to freeze prior native memory dependency',
                static fn() => $batches->freezeSummarySource($createdId,$previous['id'],$previous['summary_revision']));
        }
        return $createdId;
    }, 2000);
}

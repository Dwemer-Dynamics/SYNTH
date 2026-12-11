<?php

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
function synth_memory_complete($db, int $jobId, string $token, string $summary, ?array $embedding = null): int
{
    $summary = synth_memory_validate_summary($summary);
    $vector = $embedding === null ? null : synth_memory_vector_json($embedding);
    return $db->withNativeRequestLock(static function ($connection, array $event) use ($db,$jobId,$token,$summary,$vector) {
        if (!synth_memory_lock_job_input($connection,$db,$event,$jobId)) throw new SYNTHProtocolCancelled('memory_lease_lost');
        $checkpoint=synth_memory_checkpoint_locked($connection,$event,$jobId,$token);
        if ($checkpoint!==null && !hash_equals($checkpoint,$summary)) throw new LogicException('Native memory checkpoint mismatch');
        $summaries = \Synth\Core\DbManager\Dao\MemorySummaryDao::current($db);
        $saved = synth_memory_dao_call('Unable to publish native memory',
            static fn() => $summaries->publishFromJob($jobId,$event['session_id'],$event['request_id'],$event['generation'],$token,$summary,(string)$event['context_sequence'],$vector));
        if ($saved === null) throw new SYNTHProtocolCancelled('memory_lease_lost');
        return $saved;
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
    \Synth\Bootstrap::set('SYNTH_MEMORY_JOB_LEASE', ['id'=>$jobId,'token'=>$job['lease_token']]);
    try {
        $input = json_decode($job['input_payload'],true,flags:JSON_THROW_ON_ERROR);
        $summary = synth_memory_checkpoint($db,$jobId,$job['lease_token'],$job['input_sha256']);
        if ($summary===null) {
            $summary=synth_memory_validate_summary($generate($input));
            $summary=synth_memory_checkpoint($db,$jobId,$job['lease_token'],$job['input_sha256'],$summary);
        }
        $embedding = synth_memory_optional_embedding($summary,$embed);
        return synth_memory_complete($db,$jobId,$job['lease_token'],$summary,$embedding);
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
    return synth_protocol_history_cte($db,$event,$actor,null,false,false,$journalReaderIdentityId,false,
        $journalReaderIdentityId===null?'diary':'middleterm').", native_memory_visible_sources AS MATERIALIZED (
        SELECT DISTINCT history_event_id,gamets FROM native_history
    ), native_memory_owned_batches AS MATERIALIZED (
        SELECT b.id FROM public.core_memory_batch b
        WHERE EXISTS (SELECT 1 FROM native_history_scopes s
            WHERE s.reader_identity_id=b.actor_identity_id AND s.playthrough_id=b.playthrough_id)
    ), native_memory_source_counts AS MATERIALIZED (
        SELECT d.batch_id,count(*) AS source_count,count(h.history_event_id) AS visible_count,
            count(*) FILTER (WHERE h.gamets IS NOT NULL AND h.gamets=frozen.gamets) AS clock_count,
            min(h.gamets) AS first_gamets,max(h.gamets) AS last_gamets
        FROM native_memory_owned_batches owned JOIN public.core_memory_batch_source d ON d.batch_id=owned.id
        JOIN public.core_memory_batch b ON b.id=owned.id
        LEFT JOIN native_memory_visible_sources h ON h.history_event_id=d.history_event_id
        LEFT JOIN LATERAL (
            SELECT CASE WHEN jsonb_typeof(b.input_payload->'events'->(d.position-1)->'gamets')='number'
                AND (b.input_payload->'events'->(d.position-1)->>'gamets') ~ '^[1-9][0-9]{0,15}$'
                THEN CASE WHEN (b.input_payload->'events'->(d.position-1)->>'gamets')::bigint<=9007199254740991
                    THEN (b.input_payload->'events'->(d.position-1)->>'gamets')::bigint END END AS gamets
        ) frozen ON TRUE
        GROUP BY d.batch_id
    ), native_memory_direct_batches AS MATERIALIZED (
        SELECT b.* FROM public.core_memory_batch b JOIN native_memory_source_counts sources ON sources.batch_id=b.id
        WHERE sources.visible_count=sources.source_count AND sources.clock_count=sources.source_count
            AND sources.source_count=jsonb_array_length(b.input_payload->'events')
            AND b.first_gamets=sources.first_gamets AND b.last_gamets=sources.last_gamets
    ), native_memory_batch_families AS MATERIALIZED (
        SELECT b.id,b.id AS root_id FROM native_memory_direct_batches b
        WHERE NOT EXISTS (SELECT 1 FROM public.core_memory_batch_rebuild rebuild WHERE rebuild.batch_id=b.id)
        UNION ALL
        SELECT b.id,rebuild.root_batch_id FROM public.core_memory_batch_rebuild rebuild
        JOIN native_memory_direct_batches b ON b.id=rebuild.batch_id
        JOIN native_memory_direct_batches original ON original.id=rebuild.root_batch_id
        WHERE original.actor_identity_id=b.actor_identity_id
            AND original.playthrough_id=b.playthrough_id AND original.first_gamets=b.first_gamets
            AND original.last_gamets=b.last_gamets AND original.packed_message=b.packed_message
            AND original.input_payload->'events'=b.input_payload->'events'
            AND NOT EXISTS (SELECT 1 FROM public.core_memory_batch_rebuild nested WHERE nested.batch_id=original.id)
            AND NOT EXISTS (SELECT history_event_id,position FROM public.core_memory_batch_source WHERE batch_id=b.id
                EXCEPT SELECT history_event_id,position FROM public.core_memory_batch_source WHERE batch_id=original.id)
    ), native_memory_latest_batches AS MATERIALIZED (
        SELECT root_id,max(id) AS id FROM native_memory_batch_families GROUP BY root_id
    ), native_memory_effective_summaries AS (
        SELECT s.id,s.batch_id,s.job_id,s.created_at,s.status,s.summary AS original_summary,
            COALESCE(edit.revision,0) AS summary_revision,COALESCE(edit.summary,s.summary) AS summary,
            CASE WHEN edit.revision IS NULL THEN s.embedding ELSE NULL::public.vector END AS embedding,
            COALESCE(edit.native_vec,s.native_vec) AS native_vec
        FROM public.core_memory_summary s JOIN native_memory_batch_families b ON b.id=s.batch_id
        LEFT JOIN LATERAL (SELECT revision,summary,native_vec FROM public.core_memory_summary_revision
            WHERE summary_id=s.id ORDER BY revision DESC LIMIT 1) edit ON TRUE
    ), native_memory_summary_edges AS MATERIALIZED (
        SELECT b.id,s.batch_id AS parent_id,
            d.summary_revision=current.summary_revision AND latest.id=s.batch_id AS current_reference
        FROM native_memory_direct_batches b
        JOIN native_memory_batch_families child_family ON child_family.id=b.id
        JOIN public.core_memory_batch_summary_source d ON d.batch_id=b.id
        JOIN public.core_memory_summary s ON s.id=d.summary_id
        JOIN native_memory_effective_summaries current ON current.id=s.id
        JOIN native_memory_batch_families family ON family.id=s.batch_id
        JOIN native_memory_latest_batches latest ON latest.root_id=family.root_id
        LEFT JOIN public.core_memory_summary_revision frozen ON frozen.summary_id=s.id AND frozen.revision=d.summary_revision
        JOIN native_memory_direct_batches parent ON parent.id=s.batch_id
        WHERE parent.actor_identity_id=b.actor_identity_id AND parent.playthrough_id=b.playthrough_id
            AND parent.last_gamets<b.first_gamets
            AND b.input_payload->'previous_summary'->>'id'=s.id::text
            AND ((NOT jsonb_exists(b.input_payload->'previous_summary','revision') AND d.summary_revision=0)
                OR (jsonb_typeof(b.input_payload->'previous_summary'->'revision')='number'
                    AND b.input_payload->'previous_summary'->>'revision'=d.summary_revision::text))
            AND b.input_payload->'previous_summary'->>'summary'=CASE WHEN d.summary_revision=0 THEN s.summary ELSE frozen.summary END
    ), native_memory_valid_batches(id) AS (
        SELECT b.id FROM native_memory_direct_batches b JOIN native_memory_batch_families family ON family.id=b.id
        WHERE NOT jsonb_exists(b.input_payload,'previous_summary')
            AND NOT EXISTS (SELECT 1 FROM public.core_memory_batch_summary_source d WHERE d.batch_id=b.id)
        UNION
        SELECT edge.id FROM native_memory_valid_batches valid
            JOIN native_memory_summary_edges edge ON edge.parent_id=valid.id
    ), native_memory_evidence_batches AS MATERIALIZED (
        SELECT b.* FROM native_memory_direct_batches b JOIN native_memory_valid_batches valid USING (id)
    ), native_memory_unarchived AS MATERIALIZED (
        SELECT b.* FROM native_memory_evidence_batches b
        JOIN native_memory_latest_batches latest ON latest.id=b.id
        LEFT JOIN public.core_memory_batch_control control ON control.batch_id=latest.root_id
        WHERE NOT COALESCE(control.archived,FALSE)
    ), native_memory_recallable(id) AS (
        SELECT b.id FROM native_memory_unarchived b WHERE NOT jsonb_exists(b.input_payload,'previous_summary')
        UNION
        SELECT edge.id FROM native_memory_recallable parent
            JOIN native_memory_summary_edges edge ON edge.parent_id=parent.id
            JOIN native_memory_unarchived child ON child.id=edge.id
            WHERE edge.current_reference
    ), native_memory_batches AS MATERIALIZED (
        SELECT b.* FROM native_memory_unarchived b JOIN native_memory_recallable valid USING(id)
    ) ";
}

// Select one chronological scene/time group; do not truncate a line or mix unknown locations.
function synth_memory_build_batch(array $rows, int $minimumEvents, int $intervalTicks): ?array
{
    if ($minimumEvents < 1 || $minimumEvents > 150 || $intervalTicks < 1) {
        throw new InvalidArgumentException('Invalid native memory batch limits');
    }
    $events = [];
    $text = '';
    $group = null;
    foreach (array_slice($rows, 0, 150) as $row) {
        $gamets = intval($row['gamets']);
        $location = trim(preg_replace('/\s+/u', ' ', strval($row['source_location'] ?? '')));
        $key = [strtolower($location), (int)round($gamets / $intervalTicks)];
        if ($group !== null && ($location === '' || $key !== $group)) {
            if (count($events) >= $minimumEvents) break;
            $events = [];
            $text = '';
        }
        $line = trim(strval($row['data']));
        $nextText = $text === '' ? $line : $text."\n\n".$line;
        if ($line === '' || strlen($nextText) > 65536) break;
        $events[] = [
            'history_event_id'=>intval($row['history_event_id']), 'type'=>strval($row['type']),
            'gamets'=>$gamets, 'location'=>$location, 'data'=>$line,
        ];
        $text = $nextText;
        $group = $key;
    }
    if (count($events) < $minimumEvents) return null;
    $payload = ['schema'=>'synth.memory.input.v1','events'=>$events];
    return ['input_payload'=>$payload,'packed_message'=>$text,
        'source_hash'=>hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'first_gamets'=>$events[0]['gamets'],'last_gamets'=>$events[array_key_last($events)]['gamets']];
}

// Resolve coverage, scheduling and execution to the same proven responder under the native owner lock.
function synth_memory_response_context($connection, $db, array $event): ?array
{
    require_once dirname(__DIR__, 3).'/managers/Conversation/Rechat/synth_rechat_routes.php';
    $scene=synth_rechat_response_scene_locked($connection,$event);
    if ($scene!==null) {
        $actor=synth_protocol_response_actor_identity($db,$event,$scene);
        if ($actor===null) return null;
        $identityId=synth_memory_dao_call('Unable to resolve memory scene actor',
            static fn() => \Synth\Core\DbManager\Dao\ActorIdentityDao::current($db)->findFo4IdentityId(strval($actor['form_id']),strval($actor['origin_plugin']),strval($actor['playthrough_id'])));
        return $identityId!==null ? ['target_identity_id'=>$identityId,'playthrough_id'=>$actor['playthrough_id'],
            'context_payload'=>json_encode($scene['payload'],JSON_THROW_ON_ERROR)] : null;
    }
    return synth_memory_dao_call('Unable to read memory owner',
        static fn() => \Synth\Core\DbManager\Dao\RuntimeContextDao::current($db)->memoryOwner($event['session_id'],$event['generation'],$event['context_sequence']));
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
            static fn() => $batches->insertRebuiltBatch($source['actor_identity_id'],$source['playthrough_id'],$event['session_id'],$event['generation'],$event['context_sequence'],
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
            static fn() => $batches->uncoveredMemoryEvents(synth_memory_visible_batch_cte($db, $event), $intervalTicks, $settledCutoff, $minimumEvents));
        $batch = synth_memory_build_batch($rows, $minimumEvents, $intervalTicks);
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
        $createdId = synth_memory_dao_call('Unable to freeze native memory input',
            static fn() => $batches->insertFrozenBatch($context['target_identity_id'],$context['playthrough_id'],$event['session_id'],$event['generation'],
                $event['context_sequence'],$batch['source_hash'],$json,$batch['packed_message'],$batch['first_gamets'],$batch['last_gamets']));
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

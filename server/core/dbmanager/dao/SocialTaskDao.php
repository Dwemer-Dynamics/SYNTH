<?php

// The social task statements of managers/ActionsManager/Native/synth_social_tasks.php: core_social_task_input, _event and
// _claim, their history notes and the protocol evidence they check. The static methods run on the connection of the
// caller's native request lock; the instance methods on the legacy session. Statements, parameters and failure messages are
// the ones that file used.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads and writes social tasks. */
final class SocialTaskDao
{
    public function __construct(private readonly object $db) {}

    /** True when the three social task tables exist. */
    public function schemaReady(): bool
    {
        $row = $this->db->fetchOne("SELECT to_regclass('public.core_social_task_input') IS NOT NULL AND to_regclass('public.core_social_task_event') IS NOT NULL AND to_regclass('public.core_social_task_claim') IS NOT NULL AS ready");

        return in_array($row['ready'] ?? false, [true, 't', '1', 1], true);
    }

    /**
     * The newest visible state of each of the player's tasks (at most 16, open ones first). $historyCte is the native history
     * CTE of the scoped event; $scope is that event; $event the request itself.
     */
    public function visibleRows(string $historyCte, array $scope, array $event, mixed $player): array
    {
        $eligible = $this->eligibleEvents($scope, $event, $player);
        return $this->db->fetchAll($historyCte." SELECT * FROM (SELECT DISTINCT ON (i.task_id) i.task_id,i.input_payload,e.history_event_id,e.status,e.execution_id,e.event_payload,
            progress_history.session_id AS progress_session,progress_history.generation AS progress_generation,
            origin.event_sha256 AS input_origin_sha256,progress_origin.event_sha256 AS progress_origin_sha256,
            CASE WHEN octet_length(origin.canonical_event::text)<=1048576 THEN origin.canonical_event::text END AS input_origin,
            CASE WHEN octet_length(progress_origin.canonical_event::text)<=1048576 THEN progress_origin.canonical_event::text END AS progress_origin
        FROM $eligible
        ORDER BY i.task_id,e.history_event_id DESC) latest_tasks
        ORDER BY CASE WHEN status IN ('completed','cancelled','failed') THEN 1 ELSE 0 END,history_event_id DESC LIMIT 16") ?: [];
    }

    /** Share native admission and history checks without changing which rows win the pending-first window. */
    private function eligibleEvents(array $scope, array $event, mixed $player): string {
        $currentSession = $this->db->escapeLiteral($event['session_id']);
        $currentRequest = $this->db->escapeLiteral($event['request_id']);
        $inputVisible = $this->visibility($scope, 'input_history');
        $progressVisible = $this->visibility($scope, 'progress_history');

        return "public.core_social_task_input i JOIN public.core_history_event input_history ON input_history.id=i.history_event_id
        JOIN public.core_social_task_event e ON e.task_id=i.task_id
        JOIN public.core_history_event progress_history ON progress_history.id=e.history_event_id
        JOIN public.core_protocol_event origin ON origin.session_id=input_history.session_id AND origin.request_id=input_history.request_id
        JOIN public.core_request_execution accepted ON accepted.session_id=origin.session_id AND accepted.request_id=origin.request_id
        JOIN public.core_protocol_event progress_origin ON progress_origin.session_id=progress_history.session_id AND progress_origin.request_id=progress_history.request_id
        JOIN public.core_request_execution progress_execution ON progress_execution.session_id=progress_origin.session_id AND progress_execution.request_id=progress_origin.request_id
        WHERE i.player_identity_id=$player AND $inputVisible AND $progressVisible
            AND accepted.request_sha256=origin.event_sha256 AND accepted.state='complete'
            AND progress_execution.request_sha256=progress_origin.event_sha256 AND progress_execution.generation=progress_history.generation
            AND (progress_execution.state='complete' OR (progress_execution.state IN ('claimed','streaming') AND progress_origin.session_id=$currentSession AND progress_origin.request_id=$currentRequest))
            AND (e.prior_revision IS NULL OR EXISTS(SELECT 1 FROM public.core_social_task_event prior WHERE prior.history_event_id=e.prior_revision AND prior.task_id=e.task_id))
            AND (e.status NOT IN ('travelling','arrived','completed','cancelled','failed') OR
                (progress_origin.event_type='social_task_progress' AND progress_origin.canonical_event->'payload'->>'task_id'=i.task_id
                    AND progress_origin.canonical_event->'payload'->>'phase'=CASE e.status WHEN 'travelling' THEN 'started' WHEN 'completed' THEN 'spoken' ELSE e.status END
                    AND (e.execution_id IS NULL OR progress_origin.canonical_event->'payload'->>'execution_id'=e.execution_id)))
            AND origin.event_type IN ('social_task_request','input_text','input_audio')
            AND i.input_payload->'owner'=origin.canonical_event
            AND (origin.event_type<>'input_audio' OR EXISTS(SELECT 1 FROM public.core_dialogue_origin_policy transcript
                WHERE transcript.session_id=origin.session_id AND transcript.request_id=origin.request_id
                    AND transcript.input_text=i.input_payload->'source'->>'source_text'))
            AND i.input_sha256=encode(sha256(convert_to(i.input_payload::text,'UTF8')),'hex')
            AND e.event_payload->>'status'=e.status
            AND COALESCE(e.event_payload->'prior_revision','null'::jsonb)=COALESCE(to_jsonb(e.prior_revision),'null'::jsonb)
            AND e.event_payload->>'execution_id' IS NOT DISTINCT FROM e.execution_id
            AND e.event_sha256=encode(sha256(convert_to(e.event_payload::text,'UTF8')),'hex')
            AND progress_history.event_payload->>'social_task_id'=i.task_id
            AND progress_history.event_payload->'social_task_state'=e.event_payload";
    }

    /** Only the immediately preceding visible revision can explain an unsuccessful result. */
    public function previousSteps(string $historyCte, array $scope, int $player, array $heads): array {
        if (!$heads || count($heads) > 5) {
            return [];
        }
        $ids = implode(',', array_map('intval', $heads));
        $eligible = $this->eligibleEvents($scope, $scope + ['request_id' => ''], $player);
        $visible = $this->visibility($scope, 'other_history');

        // Reuse the same input and completed requests. A reset or reclaim must not bridge attempts.
        return $this->db->fetchAll($historyCte . " SELECT result.history_event_id AS result_id,
                i.task_id, i.input_payload, e.history_event_id, e.prior_revision, e.status, e.execution_id,
                r.event_sha256 AS result_hash, result.event_payload AS result_state,
                progress_origin.event_sha256 AS progress_origin_sha256,
                CASE WHEN octet_length(progress_origin.canonical_event::text)<=1048576
                    THEN progress_origin.canonical_event::text END AS progress_origin
            FROM public.core_social_task_event result
            JOIN public.core_history_event h ON h.id=result.history_event_id
            JOIN public.core_protocol_event r ON r.session_id=h.session_id AND r.request_id=h.request_id
            JOIN public.core_request_execution x ON x.session_id=h.session_id AND x.request_id=h.request_id
            CROSS JOIN $eligible
            AND result.history_event_id IN ($ids) AND result.status IN ('failed','cancelled')
            AND result.task_id=i.task_id AND i.input_payload->>'task_id'=i.task_id
            AND result.prior_revision=e.history_event_id AND e.history_event_id<h.id
            AND input_history.playthrough_id=h.playthrough_id AND progress_history.playthrough_id=h.playthrough_id
            AND accepted.generation=input_history.generation AND progress_execution.state='complete'
            AND x.state='complete' AND x.generation=h.generation AND x.request_sha256=r.event_sha256
            AND r.event_type='social_task_progress' AND r.canonical_event->'payload'->>'task_id'=i.task_id
            AND r.canonical_event->'payload'->>'phase'=result.status
            AND NOT EXISTS (SELECT 1 FROM public.core_social_task_event other
                JOIN public.core_history_event other_history ON other_history.id=other.history_event_id
                WHERE other.task_id=i.task_id AND other.history_event_id>e.history_event_id
                    AND other.history_event_id<h.id AND $visible)
            AND ((e.history_event_id=i.history_event_id AND e.prior_revision IS NULL)
                OR (e.history_event_id>i.history_event_id AND e.prior_revision>=i.history_event_id
                    AND e.prior_revision<e.history_event_id AND progress_origin.event_type=
                        CASE WHEN e.execution_id IS NULL THEN 'context' ELSE 'social_task_progress' END))
            AND ((e.execution_id IS NULL AND result.execution_id IS NULL AND result.status='cancelled'
                    AND e.status IN ('waiting_departure','waiting_return','ready'))
                OR (e.execution_id=result.execution_id AND e.status IN ('travelling','arrived')
                    AND progress_history.session_id=h.session_id AND progress_history.generation=h.generation))
            AND origin.generation=input_history.generation AND accepted.event_type=origin.event_type
            AND origin.canonical_event @> jsonb_build_object('session_id',input_history.session_id,'request_id',input_history.request_id,
                'generation',input_history.generation,'type',origin.event_type,'game','fo4','runtime_variant','flat')
            AND progress_origin.generation=progress_history.generation AND progress_execution.event_type=progress_origin.event_type
            AND progress_origin.canonical_event @> jsonb_build_object('session_id',progress_history.session_id,'request_id',progress_history.request_id,
                'generation',progress_history.generation,'type',progress_origin.event_type,'game','fo4','runtime_variant','flat')
            AND to_jsonb(progress_history.context_sequence)=CASE WHEN progress_origin.event_type='context'
                THEN progress_origin.canonical_event#>'{payload,snapshot_sequence}'
                ELSE progress_origin.canonical_event->'context_sequence' END
            AND to_jsonb(input_history.context_sequence)=origin.canonical_event->'context_sequence'
            AND to_jsonb(h.context_sequence)=r.canonical_event->'context_sequence'
            AND r.generation=h.generation AND x.event_type=r.event_type
            AND r.canonical_event @> jsonb_build_object('session_id',h.session_id,'request_id',h.request_id,
                'generation',h.generation,'type',r.event_type,'game','fo4','runtime_variant','flat')") ?: [];
    }

    /** The runtime context payloads the scoped event's ancestry and its own runtime have observed. */
    public function knownContextRows(string $historyCte, array $scope): array
    {
        $session = $this->db->escapeLiteral($scope['session_id']);
        $generation = intval($scope['generation']);
        $sequence = intval($scope['context_sequence']);

        return $this->db->fetchAll($historyCte." SELECT DISTINCT c.context_payload FROM public.core_runtime_context c
        WHERE EXISTS(SELECT 1 FROM native_ancestry scope WHERE scope.session_id=c.session_id AND scope.generation=c.generation
            AND scope.playthrough_id=c.playthrough_id AND c.snapshot_sequence<=scope.snapshot_sequence AND c.history_event_id<=scope.history_event_id)
        OR (c.session_id=$session AND c.generation=$generation AND c.snapshot_sequence<=$sequence)") ?: [];
    }

    /** The captured transcript of an audio request, as fetchOne returns it. */
    public function originTranscript(array $event): array
    {
        return $this->db->fetchOne('SELECT input_text FROM public.core_dialogue_origin_policy WHERE session_id='.$this->db->escapeLiteral($event['session_id']).' AND request_id='.$this->db->escapeLiteral($event['request_id']));
    }

    /** True when this execution still holds a live claim on the task in the event's runtime. */
    public function leaseHeld(mixed $taskId, array $event, mixed $executionId): bool
    {
        return (bool) $this->db->fetchOne('SELECT 1 FROM public.core_social_task_claim WHERE task_id='.$this->db->escapeLiteral($taskId)
            .' AND session_id='.$this->db->escapeLiteral($event['session_id']).' AND generation='.intval($event['generation'])
            .' AND execution_id='.$this->db->escapeLiteral($executionId).' AND deadline_at>clock_timestamp()');
    }

    /** True when the request's canonical event is stored and its execution is claimed, streaming or complete. */
    public static function canonicalOwnerExists($connection, array $event, string $canonical): bool
    {
        $proof = @pg_query_params($connection, "SELECT 1 FROM public.core_protocol_event p JOIN public.core_request_execution e USING(session_id,request_id)
            WHERE p.session_id=$1 AND p.request_id=$2 AND p.generation=$3 AND p.canonical_event=$4::jsonb
                AND p.event_sha256=$5 AND e.request_sha256=p.event_sha256 AND e.generation=p.generation
                AND p.event_type=$6 AND e.event_type=p.event_type AND e.state IN ('claimed','streaming','complete')",
            [$event['session_id'], $event['request_id'], $event['generation'], $canonical, hash('sha256', $canonical), $event['type']]);

        return $proof && pg_fetch_assoc($proof);
    }

    /** Publishes one owned social note (eventlog row and its history event) and returns the history event id. */
    public static function publishNote($connection, array $event, mixed $contextSequence, mixed $playthrough, int $gameTime, int $now,
        mixed $taskId, array $state, string $note): int
    {
        $result = @pg_query_params($connection, "WITH publication AS (
        INSERT INTO public.core_context_event(type,data,sess,gamets,localts,ts,people,location,party,delivery_state,
            synth_session_id,synth_generation,synth_context_sequence,synth_request_id)
        VALUES('social_task_note',$1,$2,$3,$4,$4,'','','','derived',$5,$6,$7,$8) RETURNING *
      ) INSERT INTO public.core_history_event(session_id,generation,context_sequence,request_id,playthrough_id,eventlog_rowid,event_payload)
        SELECT synth_session_id,synth_generation,synth_context_sequence,synth_request_id,sess,rowid,to_jsonb(publication)
            ||jsonb_build_object('social_task_id',$9::text,'social_task_state',$10::jsonb)
        FROM publication RETURNING id",
            [$note, $playthrough, $gameTime, $now, $event['session_id'], $event['generation'],
             $contextSequence, $event['request_id'], $taskId, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        if (!$result || !($row = pg_fetch_assoc($result))) throw new \RuntimeException('Unable to publish owned social note');

        return intval($row['id']);
    }

    /** Stores one progress state of a task. */
    public static function appendEvent($connection, int $historyId, mixed $taskId, mixed $priorRevision, string $status, mixed $execution, array $state): void
    {
        if (!@pg_query_params($connection, "INSERT INTO public.core_social_task_event(history_event_id,task_id,prior_revision,status,execution_id,event_payload,event_sha256)
        VALUES($1,$2,$3,$4,$5,$6::jsonb,encode(sha256(convert_to(($6::jsonb)::text,'UTF8')),'hex'))",
            [$historyId, $taskId, $priorRevision, $status, $execution, json_encode($state, JSON_THROW_ON_ERROR)])) throw new \RuntimeException('Unable to persist social progress');
    }

    /** Stores an accepted task and its first state. */
    public static function admit($connection, mixed $taskId, int $historyId, mixed $playerId, mixed $performerId, mixed $recipientId,
        array $input, string $status, array $state): void
    {
        if (!@pg_query_params($connection, "INSERT INTO public.core_social_task_input(task_id,history_event_id,player_identity_id,performer_identity_id,recipient_identity_id,input_payload,input_sha256)
        VALUES($1,$2,$3,$4,$5,$6::jsonb,encode(sha256(convert_to(($6::jsonb)::text,'UTF8')),'hex'))",
            [$taskId, $historyId, $playerId, $performerId, $recipientId, json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)])) throw new \RuntimeException('Unable to store accepted social task');
        if (!@pg_query_params($connection, "INSERT INTO public.core_social_task_event(history_event_id,task_id,prior_revision,status,event_payload,event_sha256)
        VALUES($1,$2,NULL,$3,$4::jsonb,encode(sha256(convert_to(($4::jsonb)::text,'UTF8')),'hex'))",
            [$historyId, $taskId, $status, json_encode($state, JSON_THROW_ON_ERROR)])) throw new \RuntimeException('Unable to store initial social state');
    }

    /** Removes the expired claims on a task in the event's runtime. */
    public static function retireExpiredClaims($connection, mixed $taskId, array $event): void
    {
        if (!@pg_query_params($connection, 'DELETE FROM public.core_social_task_claim WHERE task_id=$1 AND session_id=$2 AND generation=$3 AND deadline_at<=clock_timestamp()', [$taskId, $event['session_id'], $event['generation']])) throw new \RuntimeException('Unable to retire expired social fence');
    }

    /** Serializes progress on one task of one runtime for the rest of the transaction. */
    public static function fenceProgress($connection, string $key): void
    {
        if (!@pg_query_params($connection, 'SELECT pg_advisory_xact_lock(hashtext($1))', [$key])) throw new \RuntimeException('Unable to fence social progress');
    }

    /** Claims a task for one execution for two minutes; false when another claim exists. */
    public static function claim($connection, mixed $taskId, array $event, string $execution): bool
    {
        $claim = @pg_query_params($connection, "INSERT INTO public.core_social_task_claim(task_id,session_id,generation,execution_id,deadline_at)
                VALUES($1,$2,$3,$4,clock_timestamp()+INTERVAL '2 minutes') ON CONFLICT DO NOTHING RETURNING task_id", [$taskId, $event['session_id'], $event['generation'], $execution]);

        return $claim && pg_fetch_assoc($claim);
    }

    /** True when this execution holds the task's claim (a live one, or any when $anyDeadline), locking it. */
    public static function claimHeld($connection, mixed $taskId, array $event, string $execution, bool $anyDeadline): bool
    {
        $claim = @pg_query_params($connection, 'SELECT 1 FROM public.core_social_task_claim WHERE task_id=$1 AND session_id=$2 AND generation=$3 AND execution_id=$4 AND (deadline_at>clock_timestamp() OR $5::boolean) FOR UPDATE', [$taskId, $event['session_id'], $event['generation'], $execution, $anyDeadline ? 'true' : 'false']);

        return $claim && pg_fetch_assoc($claim);
    }

    /** Releases this execution's claim on the task. */
    public static function releaseClaim($connection, mixed $taskId, array $event, string $execution): void
    {
        if (!@pg_query_params($connection, 'DELETE FROM public.core_social_task_claim WHERE task_id=$1 AND session_id=$2 AND generation=$3 AND execution_id=$4', [$taskId, $event['session_id'], $event['generation'], $execution])) throw new \RuntimeException('Unable to release social execution fence');
    }

    /** The completed route row of one delivered line with its response body and origin event, or false. */
    public static function deliveredRoute($connection, array $event, mixed $requestId, mixed $lineId): array|false
    {
        $result = @pg_query_params($connection, "SELECT r.speaker,r.listener,r.listener_state,r.line_sha256,e.response_body,p.canonical_event
        FROM public.core_dialogue_route r JOIN public.core_request_execution e USING(session_id,request_id)
        JOIN public.core_protocol_event p USING(session_id,request_id)
        WHERE r.session_id=$1 AND r.request_id=$2 AND r.line_id=$3 AND r.generation=$4
            AND e.state='complete' AND e.request_sha256=p.event_sha256 AND e.generation=r.generation",
            [$event['session_id'], $requestId, $lineId, $event['generation']]);

        return $result ? pg_fetch_assoc($result) : false;
    }

    /** The canonical event of a completed request in the event's runtime, or false. */
    public static function completedOrigin($connection, array $event, mixed $requestId): array|false
    {
        $r = @pg_query_params($connection, "SELECT p.canonical_event FROM public.core_protocol_event p JOIN public.core_request_execution e USING(session_id,request_id) WHERE p.session_id=$1 AND p.request_id=$2 AND p.generation=$3 AND e.state='complete' AND e.request_sha256=p.event_sha256", [$event['session_id'], $requestId, $event['generation']]);

        return $r ? pg_fetch_assoc($r) : false;
    }

    /** True when an arrival progress event is stored as the task execution's 'arrived' state. */
    public static function arrivalStored($connection, array $parent, string $canonical): bool
    {
        $r = @pg_query_params($connection, "SELECT 1 FROM public.core_social_task_event e JOIN public.core_history_event h ON h.id=e.history_event_id
        JOIN public.core_protocol_event p ON p.session_id=h.session_id AND p.request_id=h.request_id
        WHERE e.task_id=$1 AND e.execution_id=$2 AND e.status='arrived' AND h.session_id=$3 AND h.generation=$4 AND h.request_id=$5
            AND p.canonical_event=$6::jsonb AND p.event_sha256=$7 AND e.event_payload=h.event_payload->'social_task_state'",
            [$parent['payload']['task_id'], $parent['payload']['execution_id'], $parent['session_id'], $parent['generation'], $parent['request_id'], $canonical, hash('sha256', $canonical)]);

        return $r && pg_fetch_assoc($r) !== false;
    }

    /** Whether a history row is visible: in a saved ancestor up to its cutoff, or in the scoped event's own runtime so far. */
    private function visibility(array $scope, string $history): string
    {
        $session = $this->db->escapeLiteral($scope['session_id']);
        $generation = intval($scope['generation']);
        $sequence = intval($scope['context_sequence']);

        return "(EXISTS(SELECT 1 FROM native_history_scopes scope WHERE scope.session_id=$history.session_id AND scope.generation=$history.generation AND scope.playthrough_id=$history.playthrough_id AND $history.id<=scope.cutoff) OR ($history.session_id=$session AND $history.generation=$generation AND $history.context_sequence<=$sequence))";
    }
}

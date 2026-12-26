<?php

// The one place that reads and changes core_message_queue. Every state change is one guarded statement
// (UPDATE ... WHERE status = <expected> ... RETURNING). Delivery also holds the session lock against cancellation
// and runtime retirement. Statuses only move forward (docs/CHEVO-PARITY.md, MessageHandler):
// pending -> completed -> delivered, and pending or completed -> cancelled or expired. Terminal rows never change, except
// that a delivered row with ack_required stays deliverable until acknowledge() sets acknowledged_at (at-least-once).

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Doctrine\DBAL\ParameterType;
use Synth\Core\Entities\Base\AbstractMessageQueueEntry;

/** Admits, completes, delivers, cancels, expires and purges queued messages. */
final class MessageQueueDao
{
    use UsesEntityManager;

    /** The columns a delivery returns, in one place so the statements and the reader agree. */
    private const COLUMNS = 'id, message_type, session_id, request_id, generation, status, payload, completed_at, delivered_at, expires_at';
    /** A delivered row that must stay fetchable: it asked for an acknowledgement and has none. */
    private const UNACKNOWLEDGED = "(status = 'delivered' AND ack_required AND acknowledged_at IS NULL)";

    /** One row by id, or null. */
    public function find(int $id): ?AbstractMessageQueueEntry
    {
        return $this->fresh()->find(AbstractMessageQueueEntry::class, $id);
    }

    /** Rows ordered by id, at most $limit. @return list<AbstractMessageQueueEntry> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractMessageQueueEntry::class)->findBy([], ['id' => 'ASC'], max(1, $limit)));
    }

    /**
     * Admits one message as pending and returns its id. Admitting the same (session, request, dedup key) again returns the
     * existing id and changes nothing, so a retried admission never creates a second message.
     */
    public function admit(string $type, string $sessionId, string $requestId, int $generation, string $dedupKey, int $lifetimeSeconds,
        bool $ackRequired = false): int
    {
        $row = $this->connection()->fetchAssociative(
            'INSERT INTO public.core_message_queue (message_type, session_id, request_id, generation, dedup_key, expires_at, ack_required)'
            ." VALUES (?, ?, ?, ?, ?, now() + CAST(? AS integer) * interval '1 second', ?)"
            .' ON CONFLICT (session_id, request_id, dedup_key) DO UPDATE SET dedup_key = EXCLUDED.dedup_key RETURNING id',
            [$type, $sessionId, $requestId, $generation, $dedupKey, $lifetimeSeconds, $ackRequired],
            [6 => ParameterType::BOOLEAN]
        );

        return is_array($row) ? intval($row['id']) : 0;
    }

    /** The id of an admitted message, or null. */
    public function idFor(string $sessionId, string $requestId, string $dedupKey): ?int
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT id FROM public.core_message_queue WHERE session_id = ? AND request_id = ? AND dedup_key = ?',
            [$sessionId, $requestId, $dedupKey]
        );

        return is_array($row) ? intval($row['id']) : null;
    }

    /** pending -> completed with the final payload. False when the message is not pending or already past its expiry. */
    public function complete(int $id, string $payloadJson): bool
    {
        return $this->completeForOwner($id, $payloadJson, null);
    }

    // Only locked recovery may supply a job ID after validating its owner and result.
    private function completeForOwner(int $id, string $payloadJson, ?int $autoChatJob): bool
    {
        $row = $this->connection()->fetchAssociative(
            // Evaluate expiry on the locked tuple, even when a competing lock made no row change.
            "WITH locked AS MATERIALIZED (
                SELECT id, expires_at FROM public.core_message_queue
                WHERE id = ? AND status = 'pending' AND autochat_job_id IS NOT DISTINCT FROM CAST(? AS bigint) FOR UPDATE
             )
             UPDATE public.core_message_queue SET status = 'completed', payload = CAST(? AS jsonb), completed_at = clock_timestamp(), last_error = NULL
             WHERE id IN (SELECT id FROM locked WHERE expires_at > clock_timestamp()) RETURNING id",
            [$id, $autoChatJob, $payloadJson]
        );

        return is_array($row);
    }

    /**
     * completed -> delivered, returning the row, or null when the message is not completed (pending, delivered, cancelled,
     * expired, past its expiry or unknown). The status change and the read are one statement: of any number of concurrent
     * callers exactly one gets the row. A row with ack_required is returned again until it is acknowledged.
     *
     * @return array<string,mixed>|null
     */
    public function deliver(int $id): ?array
    {
        return $this->readMessage($id, true);
    }

    /** HEAD applies the same ownership checks as GET without consuming the message. */
    public function visibleStatus(int $id): ?string
    {
        return $this->readMessage($id, false)['status'] ?? null;
    }

    // Called inside the original request transaction, before the new job becomes visible to dispatch.
    public static function bindAutoChat($connection, array $input, int $jobId): void
    {
        $event = $input['protocol_event'];
        $bound = pg_query_params($connection, "UPDATE public.core_message_queue SET autochat_job_id = $1
            WHERE id = $2 AND session_id = $3 AND request_id = $4 AND generation = $5 AND dedup_key = $6
              AND message_type = 'speech' AND ack_required AND status = 'pending' AND expires_at > clock_timestamp()
              AND (autochat_job_id IS NULL OR autochat_job_id = $1)",
            [$jobId, $input['autochat_message_id'], $event['session_id'], $event['request_id'], $event['generation'], $input['utterance_id']]);
        if (!$bound || pg_affected_rows($bound) !== 1) throw new \LogicException('Player speech owner changed');
    }

    // Settle the matching job without consuming the client delivery.
    public function settleAutoChat(int $id, int $jobId): string
    {
        return $this->readMessage($id, false, $jobId)['transition'] ?? 'skipped';
    }

    /** Look up only the immutable owner before locking. The locked read rechecks that owner. */
    private function readMessage(int $id, bool $deliver, ?int $workerJob = null): ?array
    {
        $owner = $this->connection()->fetchAssociative(
            'SELECT session_id, request_id, generation, message_type, dedup_key, autochat_job_id FROM public.core_message_queue WHERE id = ?',
            [$id]
        );
        if ($owner === false) {
            return null;
        }

        return RequestExecutionDao::using($this->entityManager)->withReplayLock($owner['session_id'], $owner['request_id'],
            function (string $state, ?int $generation) use ($owner, $id, $deliver, $workerJob): ?array {
                // Speech can finish independently, even while the reply is still streaming.
                $speech = $owner['message_type'] === 'speech';
                if ($generation !== intval($owner['generation']) || $state === 'cancelled'
                    || (!$speech && !in_array($state, ['complete', 'failed'], true))) {
                    return $deliver ? null : ['status' => 'cancelled'];
                }
                $where = ' WHERE id = ? AND session_id = ? AND request_id = ? AND generation = ? AND message_type = ?';
                $params = [$id, $owner['session_id'], $owner['request_id'], $generation, $owner['message_type']];
                $bound = isset($owner['autochat_job_id']);
                $where .= ' AND autochat_job_id IS NOT DISTINCT FROM CAST(? AS bigint)';
                $params[] = $owner['autochat_job_id'];
                if ($deliver || $bound) {
                    // Session and request locks precede the queue lock. Read the job only after any queue wait.
                    $locked = $this->connection()->fetchAssociative(
                        'SELECT dedup_key FROM public.core_message_queue'.$where.' FOR UPDATE',
                        $params
                    );
                    if (!$locked || $locked['dedup_key'] !== $owner['dedup_key'] || ($bound && !$speech)) {
                        return null;
                    }
                }
                if ($bound) {
                    $transition = $this->recoverAutoChat($id, $workerJob);
                    if ($workerJob !== null) return ['transition' => $transition === 'invalid' ? 'skipped' : $transition];
                    if ($transition === 'invalid') return $deliver ? null : ['status' => 'cancelled'];
                } elseif ($workerJob !== null) {
                    return null;
                }
                if ($deliver) {
                    $row = $this->connection()->fetchAssociative(
                        "UPDATE public.core_message_queue SET status = 'delivered', delivered_at = COALESCE(delivered_at, clock_timestamp())"
                        .$where." AND expires_at > clock_timestamp()"
                        ." AND (status = 'completed' OR ".self::UNACKNOWLEDGED.') RETURNING '.self::COLUMNS,
                        $params
                    );
                } else {
                    $row = $this->connection()->fetchAssociative(
                        "SELECT CASE WHEN (status IN ('pending', 'completed') OR ".self::UNACKNOWLEDGED.")"
                        ." AND expires_at <= statement_timestamp() THEN 'expired'"
                        .' WHEN '.self::UNACKNOWLEDGED." THEN 'completed' ELSE status END AS status"
                        .' FROM public.core_message_queue'.$where,
                        $params
                    );
                }

                return $row === false ? null : $row;
            });
    }

    // Already inside the session replay lock. Read one bound job by primary key, never wait on
    // a worker or acquire its cache lock. Recheck current ownership even for unacknowledged replay.
    private function recoverAutoChat(int $id, ?int $workerJob): string
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT q.status, q.autochat_job_id, j.id, j.state, j.cache_key, m.media_id, m.byte_length, m.sha256
             FROM public.core_message_queue q
             LEFT JOIN (public.core_worker_job j
                JOIN public.core_runtime_session s ON s.session_id = j.session_id AND s.state = 'active'
                    AND s.active_generation = j.generation AND s.active_turn_id = j.turn_id
                    AND to_jsonb(s.active_turn_sequence) = j.payload->'context_sequence'
                JOIN public.core_runtime_context c ON c.session_id = j.session_id AND c.generation = j.generation
                    AND c.snapshot_sequence = s.active_turn_sequence AND c.player_identity_id = j.actor_identity_id
                JOIN public.core_request_execution e ON e.session_id = j.session_id AND e.request_id = j.request_id
                    AND e.generation = j.generation AND e.turn_id = j.turn_id AND e.state IN ('claimed','streaming','complete')
             ) ON j.id = q.autochat_job_id AND j.job_type = 'tts' AND j.payload->>'schema' = 'synth.tts.job.v1'
                AND j.payload->'autochat_message_id' = to_jsonb(q.id) AND q.ack_required AND q.acknowledged_at IS NULL
                AND j.cache_key ~ '^[0-9a-f]{32}$' AND j.session_id = q.session_id
                AND j.request_id = q.request_id AND j.generation = q.generation AND j.utterance_id = q.dedup_key
             LEFT JOIN public.core_media_object m ON m.media_id = j.payload->>'autochat_media_id'
                AND m.media_id = 'media/' || m.sha256 AND m.content_type = 'audio/wav' AND m.state = 'ready'
                AND (m.expires_at IS NULL OR m.expires_at > clock_timestamp())
             WHERE q.id = ? AND q.message_type = 'speech' AND q.expires_at > clock_timestamp()
                AND (q.status IN ('pending','completed') OR (q.status = 'delivered' AND q.acknowledged_at IS NULL))",
            [$id]
        );
        if (!isset($row['autochat_job_id'])) return 'skipped';
        if (!isset($row['id']) || ($workerJob !== null && $workerJob !== (int) $row['id'])) return 'invalid';
        if ($row['state'] === 'ready' && !isset($row['media_id'])) return 'invalid';
        if (!in_array($row['state'], ['ready', 'failed'], true)) {
            if ($row['status'] !== 'pending') return 'invalid';
            if (!in_array($row['state'], ['cancelled', 'stale'], true)) return 'waiting';

            return $this->cancelSpeechForOwner($id, (int) $row['id']) ? 'cancelled' : 'skipped';
        }
        $payload = ['schema' => 'synth.tts_status.v1', 'cache_key' => $row['cache_key'], 'status' => $row['state']];
        if ($row['state'] === 'ready') {
            $payload['media'] = ['schema' => 'synth.media.v1', 'media_id' => $row['media_id'],
                'content_type' => 'audio/wav', 'sha256' => $row['sha256'], 'size' => (int) $row['byte_length']];
        } else {
            $payload['error_code'] = 'synthesis_failed';
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        if ($row['status'] !== 'pending') {
            // A legacy writer may have completed this row with another result. Never rewrite or replay it.
            $matches = $this->connection()->fetchOne(
                'SELECT 1 FROM public.core_message_queue WHERE id = ? AND payload = CAST(? AS jsonb)',
                [$id, $json]
            );

            return $matches ? 'skipped' : 'invalid';
        }

        return $this->completeForOwner($id, $json, (int) $row['id']) ? 'completed' : 'skipped';
    }

    /**
     * Stores the lines of one reply as completed messages, in their order, and returns each id by line id. Every line asks for
     * an acknowledgement; only $announcedLineId is announced. A line already stored (same session, request and line id) keeps
     * its row, so recording the same reply again changes nothing.
     *
     * @param list<array{type: string, line_id: string, json: string}> $lines
     * @return array<string,int>
     */
    public function recordLines(string $sessionId, string $requestId, int $generation, array $lines, string $announcedLineId,
        int $lifetimeSeconds): array
    {
        $ids = [];
        foreach ($lines as $line) {
            $row = $this->connection()->fetchAssociative(
                'INSERT INTO public.core_message_queue (message_type, session_id, request_id, generation, dedup_key, payload, status,'
                .' completed_at, expires_at, ack_required, notify_clients)'
                ." VALUES (?, ?, ?, ?, ?, CAST(? AS jsonb), 'completed', now(), now() + CAST(? AS integer) * interval '1 second', true, ?)"
                .' ON CONFLICT (session_id, request_id, dedup_key) DO UPDATE SET dedup_key = EXCLUDED.dedup_key RETURNING id',
                [$line['type'], $sessionId, $requestId, $generation, 'line:'.$line['line_id'], $line['json'], $lifetimeSeconds,
                    $line['line_id'] === $announcedLineId],
                [7 => ParameterType::BOOLEAN]
            );
            if (is_array($row)) {
                $ids[$line['line_id']] = intval($row['id']);
            }
        }

        return $ids;
    }

    /**
     * The unacknowledged reply lines of one request, oldest first, marked delivered; at most $limit. Speech results are not
     * reply lines; they are fetched by id.
     *
     * @return list<array<string,mixed>> id, message_type and payload of each line
     */
    public function replayRequest(string $sessionId, string $requestId, int $generation, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "UPDATE public.core_message_queue SET status = 'delivered', delivered_at = COALESCE(delivered_at, statement_timestamp())"
            .' WHERE id IN (SELECT id FROM public.core_message_queue WHERE session_id = ? AND request_id = ?'
            ." AND generation = ? AND message_type <> 'speech' AND dedup_key LIKE 'line:%'"
            ." AND expires_at > statement_timestamp() AND (status = 'completed' OR ".self::UNACKNOWLEDGED.')'
            .' ORDER BY id LIMIT ? FOR UPDATE) RETURNING id, message_type, payload',
            [$sessionId, $requestId, $generation, $limit]
        );
        usort($rows, static fn(array $a, array $b): int => intval($a['id']) <=> intval($b['id']));

        return $rows;
    }

    /**
     * Acknowledges messages of one session: the reply lines of the listed requests and the listed message ids. A message
     * never fetched counts as delivered too; acknowledging again changes nothing. Returns how many it acknowledged.
     *
     * @param list<string> $requestIds
     * @param list<int> $ids
     */
    public function acknowledge(string $sessionId, array $requestIds, array $ids): int
    {
        // PostgreSQL array literals: request ids are double-quoted with their quotes and backslashes escaped.
        $requests = '{'.implode(',', array_map(static fn(string $id): string => '"'.addcslashes($id, '"\\').'"', $requestIds)).'}';
        $messages = '{'.implode(',', array_map('intval', $ids)).'}';
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'delivered', delivered_at = COALESCE(delivered_at, now()), acknowledged_at = now()"
            ." WHERE session_id = ? AND status IN ('completed', 'delivered') AND acknowledged_at IS NULL"
            ." AND ((request_id = ANY(CAST(? AS text[])) AND message_type <> 'speech' AND dedup_key LIKE 'line:%') OR id = ANY(CAST(? AS bigint[])))",
            [$sessionId, $requests, $messages]
        );
    }

    /** Withdraw one unused reservation without affecting completed lines or worker-owned jobs. */
    public function cancelPending(int $id): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'cancelled', cancelled_at = NOW()
              WHERE id = ? AND status = 'pending' AND autochat_job_id IS NULL",
            [$id]
        ) > 0;
    }

    public function cancelSpeech(int $id): bool
    {
        return $this->cancelSpeechForOwner($id, null);
    }

    // Legacy speech lookup cannot cancel a bound job, even when its reverse marker is missing.
    private function cancelSpeechForOwner(int $id, ?int $jobId): bool
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'cancelled', cancelled_at = now()"
            ." WHERE id = ? AND message_type = 'speech' AND status IN ('pending', 'completed')"
            ." AND autochat_job_id IS NOT DISTINCT FROM CAST(? AS bigint)",
            [$id, $jobId]
        ) > 0;
    }

    /** pending or completed -> cancelled for one request of a session; returns the number of messages cancelled. */
    public function cancelRequest(string $sessionId, string $requestId): int
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'cancelled', cancelled_at = now()"
            ." WHERE session_id = ? AND request_id = ? AND status IN ('pending', 'completed')",
            [$sessionId, $requestId]
        );
    }

    /** pending or completed -> cancelled for every message of the session from an older generation; returns the count. */
    public function cancelOlderGenerations(string $sessionId, int $generation): int
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'cancelled', cancelled_at = now()"
            ." WHERE session_id = ? AND generation < ? AND status IN ('pending', 'completed')",
            [$sessionId, $generation]
        );
    }

    /**
     * pending or completed -> cancelled for messages whose speech job was cancelled (a cancelled turn or a halt), for one
     * session or, with null, for all; returns the count.
     */
    public function cancelWhereJobCancelled(?string $sessionId): int
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue q SET status = 'cancelled', cancelled_at = now()"
            ." WHERE q.message_type = 'speech' AND q.status IN ('pending', 'completed') AND (CAST(? AS text) IS NULL OR q.session_id = CAST(? AS text))"
            ." AND EXISTS (SELECT 1 FROM public.core_worker_job j WHERE j.job_type = 'tts' AND j.state IN ('cancelled', 'stale')"
            .' AND (q.autochat_job_id IS NULL OR j.id = q.autochat_job_id)'
            .' AND j.session_id = q.session_id AND j.request_id = q.request_id AND j.utterance_id = q.dedup_key)',
            [$sessionId, $sessionId]
        );
    }

    /** pending or completed -> expired once past the expiry time; returns the count. */
    public function expire(): int
    {
        return $this->connection()->executeStatement(
            "UPDATE public.core_message_queue SET status = 'expired'"
            ." WHERE status IN ('pending', 'completed') AND expires_at <= now()"
        );
    }

    /** Deletes terminal messages older than $days; active work is never deleted. Returns the count. */
    public function purgeTerminal(int $days): int
    {
        return $this->connection()->executeStatement(
            "DELETE FROM public.core_message_queue WHERE status IN ('delivered', 'cancelled', 'expired')"
            ." AND created_at < now() - CAST(? AS integer) * interval '1 day'",
            [$days]
        );
    }

    /** How many terminal messages are older than $days (what purgeTerminal would delete). */
    public function terminalOlderThan(int $days): int
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT count(*) AS n FROM public.core_message_queue WHERE status IN ('delivered', 'cancelled', 'expired')"
            ." AND created_at < now() - CAST(? AS integer) * interval '1 day'",
            [$days]
        );

        return is_array($row) ? intval($row['n']) : 0;
    }

    /** Records that the message was announced to the notification channel. */
    public function markNotified(int $id): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_message_queue SET notified_at = now(), notify_attempts = notify_attempts + 1 WHERE id = ?',
            [$id]
        );
    }

    /** Records a failed announcement (the channel absent or no client connected). */
    public function markNotifyFailed(int $id, string $reason): void
    {
        $this->connection()->executeStatement(
            'UPDATE public.core_message_queue SET notify_attempts = notify_attempts + 1, last_error = ? WHERE id = ?',
            [substr($reason, 0, 200), $id]
        );
    }

    /**
     * Completed, undelivered messages whose announcement has not succeeded and has attempts left, oldest first.
     *
     * @return list<int>
     */
    public function unannounced(int $maximumAttempts, int $limit): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT id FROM public.core_message_queue WHERE status = 'completed' AND notify_clients AND expires_at > now()"
            .' AND notified_at IS NULL AND notify_attempts < ? ORDER BY id LIMIT ?',
            [$maximumAttempts, $limit]
        );

        return array_map(static fn(array $row): int => intval($row['id']), $rows);
    }

    /** @return array<string,int> row count per status */
    public function counts(): array
    {
        $counts = ['pending' => 0, 'completed' => 0, 'delivered' => 0, 'cancelled' => 0, 'expired' => 0];
        foreach ($this->connection()->fetchAllAssociative('SELECT status, count(*) AS n FROM public.core_message_queue GROUP BY status') as $row) {
            $counts[strval($row['status'])] = intval($row['n']);
        }

        return $counts;
    }

    /** Seconds the oldest pending message has waited, or null when none is pending. */
    public function oldestPendingSeconds(): ?int
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT floor(extract(epoch FROM now() - min(created_at))) AS age FROM public.core_message_queue WHERE status = 'pending'"
        );

        return is_array($row) && $row['age'] !== null ? intval($row['age']) : null;
    }
}

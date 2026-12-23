<?php

// The TtsStudio statements outside the pronunciation dictionary: the narrator preview's connector reads, the Studio's NPC
// voice list and the speech job admission, claim and finish of managers/TtsStudio/Native/synth_tts_jobs.php. Same SQL,
// parameters and failure messages; the job statements run on the connection of the caller's request lock.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Reads profile voices and writes speech jobs. */
final class TtsStudioDao
{
    public function __construct(private readonly object $db) {}

    /** One profile's tts_connector_id, as fetchOne returns it. */
    public function profileTtsConnector(int $profileId): array
    {
        return $this->db->fetchOne(
            'SELECT tts_connector_id FROM public.core_profiles WHERE id = ' . intval($profileId) . ' LIMIT 1'
        );
    }

    /** The default narrator profile's tts_connector_id, as fetchOne returns it. */
    public function defaultNarratorTtsConnector(): array
    {
        return $this->db->fetchOne(
            "SELECT tts_connector_id
             FROM public.core_profiles
             WHERE LOWER(COALESCE(default_narrator, '')) IN ('1', 't', 'true', 'yes', 'on')
             ORDER BY id
             LIMIT 1"
        );
    }

    /** NPCs with a saved voice, by name; $limit is already clamped. */
    public function npcsWithVoice(int $limit): array
    {
        return $this->db->fetchAll(
            "SELECT id, npc_name, voiceid FROM core_npc WHERE coalesce(voiceid, '') <> '' ORDER BY lower(npc_name) LIMIT "
            . $limit
        );
    }

    /** True when the request is stored with this canonical hash and its execution matches it. */
    public static function speechOriginExists($connection, array $event, string $eventSha256): bool
    {
        $origin = @pg_query_params($connection, "SELECT 1 FROM public.core_protocol_event p JOIN public.core_request_execution e
                USING(session_id,request_id,generation,turn_id) WHERE p.session_id=$1 AND p.request_id=$2 AND p.generation=$3
                AND p.event_sha256=e.request_sha256 AND p.event_sha256=$4", [$event['session_id'], $event['request_id'], $event['generation'],
            $eventSha256]);

        return $origin && pg_fetch_assoc($origin);
    }

    /** The job already admitted for this utterance (id and input_sha256), or false; throws when unreadable. */
    public static function admittedJob($connection, array $event, mixed $utteranceId): array|false
    {
        $prior = @pg_query_params($connection, "SELECT id,payload->>'input_sha256' AS input_sha256 FROM public.core_worker_job
                WHERE job_type='tts' AND payload->>'schema'='synth.tts.job.v1' AND session_id=$1 AND request_id=$2
                    AND generation=$3 AND utterance_id=$4 ORDER BY id LIMIT 1", [$event['session_id'], $event['request_id'], $event['generation'], $utteranceId]);
        if (!$prior) throw new \RuntimeException('Unable to check speech admission');

        return pg_fetch_assoc($prior);
    }

    /** Admits one speech job due within 30 seconds and returns its id; throws when it was not stored. */
    public static function admitJob($connection, array $event, mixed $actor, mixed $utteranceId, mixed $cacheKey, string $payload): int
    {
        $insert = @pg_query_params($connection, "INSERT INTO public.core_worker_job
                (job_type,session_id,request_id,turn_id,generation,actor_identity_id,utterance_id,cache_key,payload,deadline_at)
                VALUES('tts',$1,$2,$3,$4,$5,$6,$7,$8::jsonb,clock_timestamp()+INTERVAL '30 seconds') RETURNING id",
            [$event['session_id'], $event['request_id'], $event['turn_id'], $event['generation'], $actor, $utteranceId, $cacheKey, $payload]);
        if (!$insert || !($row = pg_fetch_assoc($insert))) throw new \RuntimeException('Unable to admit speech job');

        return intval($row['id']);
    }

    /** Read the attempt number with the lease so competing worker wake-ups cannot both see a first attempt.
     * @return array{lease_token:string,attempts:string}|null
     */
    public static function claimAttempt($connection, int $jobId, ?int $messageId = null): ?array
    {
        $claimed = @pg_query_params($connection, "UPDATE public.core_worker_job SET state='running',attempts=attempts+1,
                lease_token=$2,lease_until=LEAST(deadline_at,clock_timestamp()+INTERVAL '5 seconds'),updated_at=clock_timestamp()
                WHERE id=$1 AND attempts<3 AND available_at<=clock_timestamp() AND deadline_at>clock_timestamp()
                    AND (state='pending' OR (state='running' AND lease_until<=clock_timestamp())) RETURNING lease_token,attempts",
            [$jobId, bin2hex(random_bytes(16))]);
        if (!$claimed) throw new \RuntimeException('Unable to claim speech attempt');

        $attempt = pg_fetch_assoc($claimed);
        if (!$attempt) return null;

        // Serialize with queue cancellation. Check expiry after the wait, outside the claim transaction.
        $queue = pg_query_params($connection, "SELECT id FROM public.core_message_queue
            WHERE autochat_job_id = $1 FOR UPDATE", [$jobId]);
        if (!$queue) throw new \RuntimeException('Unable to check speech binding');
        $bound = pg_fetch_assoc($queue);
        if (($bound ? (int) $bound['id'] : null) !== $messageId) {
            throw new \SYNTHProtocolCancelled('speech_binding_changed');
        }

        return $attempt;
    }

    /** Marks the running attempt ready while its lease holds; throws when it did not. */
    public static function finishAttempt($connection, int $jobId, string $token, ?string $mediaId = null): void
    {
        $done = @pg_query_params($connection, "UPDATE public.core_worker_job SET state='ready',lease_token=NULL,
                lease_until=NULL,last_error=NULL,updated_at=clock_timestamp(),
                payload = CASE WHEN $3::text IS NULL THEN payload ELSE payload || jsonb_build_object('autochat_media_id',$3::text) END WHERE id=$1 AND state='running' AND lease_token=$2
                AND lease_until>clock_timestamp() AND deadline_at>clock_timestamp()", [$jobId, $token, $mediaId]);
        if (!$done || pg_affected_rows($done) !== 1) throw new \RuntimeException('Unable to finish speech attempt');
    }

    // Only inspect job states and scoped binding keys. Speech input files contain provider credentials.
    public static function deletionBlocker($db, string $driver, string $key, string $metaKey, string $id, string $metadata): string
    {
        $connection = $db->getCatalogueSqlConnection();
        if (pg_transaction_status($connection) !== PGSQL_TRANSACTION_IDLE) {
            throw new \RuntimeException('Deletion requires a fresh snapshot.');
        }
        $result = @pg_query_params($connection, <<<'SQL'
            SELECT CASE
                WHEN EXISTS (SELECT FROM public.core_worker_job WHERE job_type='tts'
                    AND state IN ('pending','running')) THEN 'Speech is queued or running. Wait for the queue to drain and retry.'
                WHEN NOT EXISTS (SELECT FROM public.core_config_setting WHERE scope='conf'
                    AND config_key=$1 AND config_value=$2)
                  OR NOT EXISTS (SELECT FROM public.core_config_setting WHERE scope='conf'
                    AND config_key=$3 AND config_value=$4) THEN 'The binding changed. Refresh Studio and confirm the current ID.'
                WHEN EXISTS (SELECT FROM public.core_config_setting WHERE scope='conf'
                    AND starts_with(config_key,$5) AND config_key<>$1 AND btrim(config_value)=$2)
                  THEN 'Another cached voice uses this ID. Review other connectors and forget unused aliases first.'
                ELSE '' END AS blocker
            SQL, [$key, $id, $metaKey, $metadata, $driver . '_voice_']);
        $row = $result ? pg_fetch_assoc($result) : false;
        if (!isset($row['blocker'])) throw new \RuntimeException('Voice references unavailable.');
        return $row['blocker'];
    }
}

<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Closure;
use DomainException;
use LogicException;
use RuntimeException;
use Synth\Core\Doctrine\SharedSessionDriver;

final class DirectorSceneDao
{
    use UsesEntityManager;

    public static function withDedicatedSession(Closure $work): ?string
    {
        // Never borrow Bootstrap's session. Lazy PDO opens only when the validated request needs SQL.
        require_once dirname(__DIR__, 3).'/lib/db_connection_settings.php';
        $cfg = \synthDbConnectionSettings();
        $db = \Doctrine\DBAL\DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => $cfg['host'], 'port' => $cfg['port'],
            'dbname' => $cfg['dbname'], 'user' => $cfg['username'], 'password' => $cfg['password'],
            'driverOptions' => [\PDO::ATTR_PERSISTENT => false],
        ]);
        try {
            $config = new \Doctrine\ORM\Configuration();
            $config->setMetadataDriverImpl(new \Doctrine\ORM\Mapping\Driver\AttributeDriver([]));
            if (PHP_VERSION_ID >= 80400) {
                $config->enableNativeLazyObjects(true);
            } else {
                $config->setProxyDir(sys_get_temp_dir());
                $config->setProxyNamespace('Synth\Core\Entities\Proxies');
            }
            $em = new \Doctrine\ORM\EntityManager($db, $config);
            return $work($em);
        } finally {
            $db->close();
        }
    }

    // Never nest inside a caller transaction or use the externally owned legacy driver.
    public function requireIdle(): void
    {
        $db = $this->connection();
        $driver = $db->getDriver();
        if ($db->isTransactionActive() || !($driver instanceof \Doctrine\DBAL\Driver\PDO\PgSQL\Driver
            || $driver instanceof \Doctrine\DBAL\Driver\PgSQL\Driver)) {
            throw new LogicException('Director admission requires a dedicated PostgreSQL connection.');
        }
        $native = $db->getNativeConnection();
        if ($native instanceof \PDO) {
            if (!$native->inTransaction()) return;
        } else {
            // DBAL pgsql consumes the statement result but may leave its end marker pending.
            if (pg_transaction_status($native) === PGSQL_TRANSACTION_ACTIVE
                && (pg_connection_busy($native) || pg_get_result($native) !== false)) {
                throw new LogicException('Director connection busy.');
            }
            if (pg_transaction_status($native) === PGSQL_TRANSACTION_IDLE) return;
        }
        throw new LogicException('Director admission requires an idle PostgreSQL connection.');
    }

    // Keep duplicate work out across short transactions without blocking session cancellation.
    public function withAudioOwner(string $session, string $request, Closure $work): ?array
    {
        $this->requireIdle();
        $db = $this->connection();
        $key = json_encode(['director.audio.v1', $session, $request], JSON_THROW_ON_ERROR);
        // PostgreSQL session locks are reentrant. Reject a recursive call on this dedicated backend.
        if ($db->fetchOne("SELECT 1 FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'")) {
            return null;
        }
        if ((int) $db->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))::int', [$key]) !== 1) {
            return null;
        }
        try {
            return $work();
        } finally {
            if ((int) $db->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))::int', [$key]) !== 1) {
                throw new LogicException('Director audio ownership lost.');
            }
        }
    }

    // Only an exact previously journalled execution may replay. Never adopt an ordinary claim.
    public function claim(array $owner, string $type, string $canonical, string $verifier, string $policy, ?string $text,
        bool $trial, ?string $attempt): ?bool
    {
        $db = $this->connection();
        if (!$db->isTransactionActive()) throw new LogicException('Director claim outside transaction.');
        $em = $this->entityManager;
        $requests = RequestExecutionDao::using($em);
        $session = $owner['session_id'];
        $request = $owner['request_id'];
        $generation = $owner['generation'];
        $sequence = $owner['context_sequence'];
        $turn = $owner['turn_id'];
        $hash = $owner['request_sha256'];
        if (!$requests->lockSession($session)) throw new RuntimeException('Director session lock failed.');
        $runtime = $db->fetchAssociative(
            'SELECT spectator_verifier, active_generation, active_turn_id, active_turn_sequence
             FROM public.core_runtime_session WHERE session_id = ? FOR UPDATE', [$session]
        );
        if (!$runtime || !hash_equals((string) $runtime['spectator_verifier'], $verifier)) return null;
        $existing = $db->fetchAssociative(
            'SELECT request_sha256, spectator_epoch, spectator_revision FROM public.core_request_execution
             WHERE session_id = ? AND request_id = ? FOR UPDATE', [$session, $request]
        );
        if ($existing) {
            if ($existing['request_sha256'] !== $hash || $existing['spectator_epoch'] !== $owner['spectator_epoch']
                || (string) $existing['spectator_revision'] !== $owner['spectator_revision']) return null;
            return $db->fetchOne(
                'SELECT 1 FROM public.core_director_scene WHERE session_id = ? AND request_id = ? FOR UPDATE',
                [$session, $request]
            ) === false ? null : true;
        }

        // The session lock serializes both carriers, including the gap during recognition.
        if ($type === 'input_text' && $db->fetchOne(
            'SELECT 1 FROM public.core_director_audio_attempt WHERE session_id = ? AND request_id = ?',
            [$session, $request]
        )) return null;
        if ($type === 'input_audio') {
            if ($attempt === null) return null;
            $attempts = DirectorAudioAttemptDao::using($em);
            if ($trial) {
                // Keep only the reservation when undoing speculative turn adoption and journal writes.
                if (!$attempts->reserve($session, $request, $hash, $attempt)) return null;
                $db->createSavepoint('director_trial');
            } elseif (!$attempts->markCommitted($session, $request, $hash, $attempt)) {
                return null;
            }
        }
        $current = (int) $runtime['active_turn_sequence'];
        if ($text === null || (int) $runtime['active_generation'] !== $generation || $sequence < $current
            || ($sequence === $current && $runtime['active_turn_id'] !== $turn)
            || $requests->hasCancelledContext($session, $generation, $sequence)) return null;
        if ($sequence > $current && (!RuntimeSessionDao::using($em)->adoptTurn($session, $generation, $turn, $sequence)
            || !$requests->cancelSupersededTurn($session, $generation, $turn, $sequence)
            || !WorkerJobDao::using($em)->cancelSupersededTurn($session, $generation, $turn, $sequence))) {
            throw new RuntimeException('Director turn adoption failed.');
        }
        $stamp = SpectatorPolicyDao::using($em)->insertClaim($session, $request, $turn, $generation, $hash, $type, $sequence);
        if (!$stamp['enabled'] || $stamp['epoch'] !== $owner['spectator_epoch']
            || $stamp['revision'] !== $owner['spectator_revision']) return null;
        $origins = DialogueOriginPolicyDao::using($em);
        // captureForClaim ignores conflicts. A new claim must never inherit an earlier origin.
        if (!ProtocolEventDao::using($em)->insertClaim($session, $request, $turn, $generation, $type, $canonical, $hash)
            || $origins->inputPolicy($session, $request) !== []
            || !$origins->captureForClaim($session, $request, 'DIRECTOR', $policy, $canonical, $hash, $generation, $turn, $text)
            || !$origins->isCapturedForClaim($session, $request, $canonical, $hash, $generation, $turn)) {
            throw new RuntimeException('Director evidence write failed.');
        }
        return false;
    }

    // The caller commits the resulting journal and any delivery effects on this same connection.
    public function transition(object $sessionOwner, array $owner, string $scene, Closure $advance): ?array
    {
        $db = $this->connection();
        $driver = $db->getDriver();
        if (($driver instanceof SharedSessionDriver ? $driver->session() : $db) !== $sessionOwner) {
            throw new LogicException('Director scene transaction owner mismatch.');
        }
        $active = $driver instanceof SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();
        if (!$active) throw new LogicException('Director scene requires a transaction.');

        $key = [$owner['session_id'], $owner['request_id']];
        $session = $db->fetchAssociative(
            "SELECT game, spectator_verifier, capabilities, client_version, runtime_version, playthrough_id, runtime_variant, active_generation, active_turn_id, active_turn_sequence,
                    spectator_epoch, spectator_generation, spectator_applied, state,
                    (spectator_verifier ~ '^[0-9a-f]{64}$' AND capabilities @> '[\"dialogue.spectator.v1\"]'::jsonb)::int AS bound
             FROM public.core_runtime_session WHERE session_id = ? FOR UPDATE", [$key[0]]
        );
        $execution = $db->fetchAssociative(
            'SELECT generation, turn_id, request_sha256, spectator_context_sequence, spectator_enabled::int,
                    spectator_epoch, spectator_revision, state, error_code
             FROM public.core_request_execution WHERE session_id = ? AND request_id = ? FOR UPDATE', $key
        );
        $row = $db->fetchAssociative(
            'SELECT scene_id, journal, checksum, cancelled::int FROM public.core_director_scene
             WHERE session_id = ? AND request_id = ? FOR UPDATE', $key
        );
        $journal = null;
        if ($row !== false) {
            if ($row['scene_id'] !== $scene) throw new DomainException('director_scene_conflict');
            if ((int) $row['cancelled'] === 1) return null;
            if (!hash_equals($row['checksum'], hash('sha256', $scene."\n".$row['journal']))) {
                throw new DomainException('director_checksum');
            }
            $journal = json_decode($row['journal'], true, 32, JSON_THROW_ON_ERROR);
            if (($journal['version'] ?? null) !== 2) return null;
            if (!is_array($journal) || ($journal['owner'] ?? null) !== $owner
                || json_encode($journal, JSON_THROW_ON_ERROR, 32) !== $row['journal']) {
                throw new DomainException('director_journal');
            }
        }
        $policy = $db->fetchAssociative(
            "SELECT spectator_epoch, spectator_revision, config_value FROM public.core_config_setting
             WHERE scope = 'general' AND config_key = 'player.spectator' FOR SHARE"
        );
        $live = $session && $execution && $policy && $session['game'] === 'fo4' && $session['state'] === 'active' && (int) $session['bound'] === 1
            && $session['playthrough_id'] === $owner['playthrough_id'] && $session['runtime_variant'] === $owner['runtime_variant']
            && (string) $session['active_generation'] === (string) $owner['generation']
            && (string) $session['spectator_generation'] === (string) $owner['generation']
            && $session['active_turn_id'] === $owner['turn_id']
            && (string) $session['active_turn_sequence'] === (string) $owner['context_sequence']
            && $session['spectator_epoch'] === $owner['spectator_epoch']
            && (string) $session['spectator_applied'] === $owner['spectator_revision']
            && in_array($execution['state'], ['claimed', 'streaming'], true) && $execution['error_code'] === null
            && $execution['request_sha256'] === $owner['request_sha256'] && $execution['turn_id'] === $owner['turn_id']
            && (string) $execution['generation'] === (string) $owner['generation']
            && (string) $execution['spectator_context_sequence'] === (string) $owner['context_sequence']
            && (int) $execution['spectator_enabled'] === 1 && $execution['spectator_epoch'] === $owner['spectator_epoch']
            && (string) $execution['spectator_revision'] === $owner['spectator_revision']
            && $policy['config_value'] === '1' && $policy['spectator_epoch'] === $owner['spectator_epoch']
            && (string) $policy['spectator_revision'] === $owner['spectator_revision']
            && ($proof = $db->fetchAssociative(
                "SELECT p.canonical_event, e.event_type, c.player_identity_id,
                        c.target_identity_id, c.audience_identity_ids,
                        cp.canonical_event AS context_event, cp.event_sha256 AS context_sha256,
                        cp.request_id AS context_request_id, cp.turn_id AS context_turn_id
                 FROM public.core_request_execution e
                 JOIN public.core_protocol_event p USING (session_id, request_id, generation, turn_id, event_type)
                 JOIN public.core_dialogue_origin_policy d USING (session_id, request_id)
                 JOIN public.core_protocol_event init ON init.session_id = e.session_id AND init.generation = e.generation
                    AND init.event_type = 'init' AND init.canonical_event->'protocol_version' = '2'::jsonb
                    AND init.canonical_event->>'runtime_variant' = ? AND init.canonical_event->'capabilities' = ?::jsonb
                 JOIN public.core_runtime_context c ON c.session_id = e.session_id AND c.generation = e.generation
                    AND c.snapshot_sequence = e.spectator_context_sequence
                 JOIN public.core_protocol_event cp ON cp.session_id = c.session_id AND cp.generation = c.generation
                    AND cp.event_type = 'context' AND cp.canonical_event->'payload' = c.context_payload
                    AND jsonb_typeof(cp.canonical_event->'capabilities') = 'array'
                 JOIN public.core_request_execution ce ON ce.session_id = cp.session_id AND ce.request_id = cp.request_id
                    AND ce.generation = cp.generation AND ce.turn_id = cp.turn_id AND ce.event_type = cp.event_type
                    AND ce.request_sha256 = cp.event_sha256 AND ce.state = 'complete' AND ce.error_code IS NULL
                 JOIN public.core_actor_identity player ON player.id = c.player_identity_id
                    AND player.game = 'fo4' AND player.playthrough_id = c.playthrough_id
                    AND upper(player.full_form_id) = upper(c.context_payload->'player'->>'form_id')
                    AND lower(player.origin_plugin) = lower(c.context_payload->'player'->>'origin_plugin')
                 WHERE e.session_id = ? AND e.request_id = ? AND c.playthrough_id = ?
                    AND p.event_sha256 = e.request_sha256 AND e.event_type IN ('input_text','input_audio')
                    AND p.canonical_event->>'context_sequence' = e.spectator_context_sequence::text
                    AND d.execution_mode = 'DIRECTOR'
                    AND jsonb_typeof(p.canonical_event->'payload'->'director_cast') = 'array'
                    AND c.received_at <= e.claimed_at
                    AND NOT EXISTS (
                        SELECT 1 FROM public.core_protocol_event x
                        WHERE x.session_id = e.session_id AND x.generation = e.generation AND x.event_type = 'cancel'
                          AND (x.canonical_event #>> '{payload,cancel_request_id}' = e.request_id
                            OR (x.canonical_event #>> '{payload,scope}' = 'conversation'
                              AND x.canonical_event #>> '{payload,conversation_id}' = p.canonical_event #>> '{payload,conversation_id}'))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM public.core_protocol_event cp
                        JOIN public.core_request_execution ce USING (session_id, request_id)
                        WHERE cp.session_id = e.session_id AND cp.generation = e.generation AND cp.event_type = 'context'
                          AND cp.canonical_event->'payload'->>'snapshot_sequence' = e.spectator_context_sequence::text
                          AND ce.state = 'cancelled'
                    ) FOR SHARE OF p, d, c, player, cp, ce, init",
                [$owner['runtime_variant'], $session['capabilities'], ...$key, $owner['playthrough_id']]
            ));
        if ($live) {
            // Resolve only the explicit selection, in request order, on the same locked connection.
            $rows = $db->fetchAllAssociative(
                "SELECT picked.ordinal, a.id AS actor_identity_id, to_jsonb(n) AS npc
                 FROM public.core_protocol_event p
                 CROSS JOIN LATERAL jsonb_array_elements(p.canonical_event->'payload'->'director_cast')
                     WITH ORDINALITY picked(actor, ordinal)
                 JOIN public.core_actor_identity a ON a.game = 'fo4' AND a.playthrough_id = ?
                     AND upper(a.full_form_id) = upper(picked.actor->>'form_id')
                     AND lower(a.origin_plugin) = lower(picked.actor->>'origin_plugin')
                 JOIN public.core_npc n ON n.actor_identity_id = a.id
                 JOIN public.core_profiles profile ON profile.id = n.profile_id
                 WHERE p.session_id = ? AND p.request_id = ?
                 ORDER BY picked.ordinal LIMIT 7 FOR SHARE OF a, n, profile",
                [$session['playthrough_id'], ...$key]
            );
            $proof['execution_state'] = $execution['state'];
            $proof += array_intersect_key($session, array_flip(['capabilities','client_version','runtime_version','spectator_verifier']));
            // Sample database time after potentially blocking cast locks.
            $proof['age'] = $db->fetchOne(
                'SELECT EXTRACT(EPOCH FROM clock_timestamp() - c.received_at)
                 FROM public.core_runtime_context c WHERE session_id = ? AND generation = ? AND snapshot_sequence = ?',
                [$key[0], $owner['generation'], $owner['context_sequence']]
            );
        }
        if (!$live && !$row) return null;

        // No stale operation may call the adapter, including an otherwise exact duplicate.
        [$next, $result, $cancelled] = $live ? $advance($journal, $proof, $rows) : [$journal, null, true];
        if ($next === null && !$row) return null;
        if (!is_array($next) || ($next['owner'] ?? null) !== $owner || !is_bool($cancelled)) {
            throw new LogicException('Invalid Director transition.');
        }
        // The reducer can append one event. Replacing the seed or rewriting accepted history is never a transition.
        $events = $next['events'] ?? null;
        $prior = $journal['events'] ?? [];
        // A pending admission can acquire one immutable plan, before any events.
        $planning = $row && !$cancelled && $journal['plan'] === null && is_array($next['plan'])
            && $prior === [] && $events === [];
        $mutable = $planning ? ['plan' => true] : ['events' => true];
        if (($next['version'] ?? null) !== 2 || !is_array($events) || !array_is_list($events)
            || count($events) > 15 || !is_array($prior) || !array_is_list($prior)
            || ($row && array_diff_key($next, $mutable) !== array_diff_key($journal, $mutable))
            || array_slice($events, 0, count($prior)) !== $prior
            || count($events) > count($prior) + ($row && !$cancelled ? 1 : 0)) {
            throw new LogicException('Invalid Director history mutation.');
        }
        $bytes = json_encode($next, JSON_THROW_ON_ERROR, 32);
        // Reserve 192 KiB for five lines, each with six identities, two escaped texts and receipt metadata.
        if (strlen($bytes) > ($row && !$planning ? 262144 : 65536)) throw new DomainException('director_size');
        if ((!$row || $planning) && json_decode($bytes, true, 32, JSON_THROW_ON_ERROR) !== $next) {
            throw new DomainException('director_journal');
        }
        if ($row && !$cancelled && $bytes === $row['journal']) return $result;
        $digest = hash('sha256', $scene."\n".$bytes.($cancelled ? "\ncancelled" : ''));
        $values = [$bytes, $digest, $cancelled ? 'true' : 'false', ...$key, $scene];
        $count = $row ? $db->executeStatement(
            'UPDATE public.core_director_scene SET journal = ?, checksum = ?, cancelled = ?
             WHERE session_id = ? AND request_id = ? AND scene_id = ? AND NOT cancelled AND checksum = ?',
            [...$values, $row['checksum']]
        ) : $db->executeStatement(
            'INSERT INTO public.core_director_scene (journal, checksum, cancelled, session_id, request_id, scene_id)
             VALUES (?, ?, ?, ?, ?, ?)', $values
        );
        if ($count !== 1) throw new RuntimeException('Director scene write conflict.');

        return $cancelled ? null : $result;
    }
}

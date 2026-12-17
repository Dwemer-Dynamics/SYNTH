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
            "SELECT capabilities, client_version, runtime_version, playthrough_id, runtime_variant, active_generation, active_turn_id, active_turn_sequence,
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
            if (!is_array($journal) || ($journal['owner'] ?? null) !== $owner
                || json_encode($journal, JSON_THROW_ON_ERROR, 32) !== $row['journal']) {
                throw new DomainException('director_journal');
            }
        }
        $policy = $db->fetchAssociative(
            "SELECT spectator_epoch, spectator_revision, config_value FROM public.core_config_setting
             WHERE scope = 'general' AND config_key = 'player.spectator' FOR SHARE"
        );
        $live = $session && $execution && $policy && $session['state'] === 'active' && (int) $session['bound'] === 1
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
                "SELECT p.canonical_event, e.event_type, c.context_payload, c.player_identity_id,
                        c.target_identity_id, c.audience_identity_ids
                 FROM public.core_request_execution e
                 JOIN public.core_protocol_event p USING (session_id, request_id, generation, turn_id, event_type)
                 JOIN public.core_dialogue_origin_policy d USING (session_id, request_id)
                 JOIN public.core_runtime_context c ON c.session_id = e.session_id AND c.generation = e.generation
                    AND c.snapshot_sequence = e.spectator_context_sequence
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
                    AND EXISTS (
                        SELECT 1 FROM public.core_protocol_event cp
                        JOIN public.core_request_execution ce USING (session_id, request_id, generation, turn_id, event_type)
                        WHERE cp.session_id = e.session_id AND cp.generation = e.generation AND cp.event_type = 'context'
                          AND cp.event_sha256 = ce.request_sha256 AND ce.state = 'complete' AND ce.error_code IS NULL
                          AND cp.canonical_event->>'schema' = 'synth.event.v2'
                          AND cp.canonical_event->>'session_id' = e.session_id
                          AND cp.canonical_event->>'generation' = e.generation::text
                          AND cp.canonical_event->>'runtime_variant' = p.canonical_event->>'runtime_variant'
                          AND cp.canonical_event->'payload' = c.context_payload
                        FOR SHARE OF cp, ce
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM public.core_protocol_event cp
                        JOIN public.core_request_execution ce USING (session_id, request_id)
                        WHERE cp.session_id = e.session_id AND cp.generation = e.generation AND cp.event_type = 'context'
                          AND cp.canonical_event->'payload'->>'snapshot_sequence' = e.spectator_context_sequence::text
                          AND ce.state = 'cancelled'
                    ) FOR SHARE OF p, d, c, player",
                [...$key, $owner['playthrough_id']]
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
            $proof += array_intersect_key($session, array_flip(['capabilities','client_version','runtime_version']));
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
        if (($next['version'] ?? null) !== 1 || !is_array($events) || !array_is_list($events)
            || count($events) > 15 || !is_array($prior) || !array_is_list($prior)
            || ($row && array_diff_key($next, ['events' => true]) !== array_diff_key($journal, ['events' => true]))
            || array_slice($events, 0, count($prior)) !== $prior
            || count($events) > count($prior) + ($row && !$cancelled ? 1 : 0)) {
            throw new LogicException('Invalid Director history mutation.');
        }
        $bytes = json_encode($next, JSON_THROW_ON_ERROR, 32);
        // Reserve 192 KiB for five lines, each with six identities, two escaped texts and receipt metadata.
        if (strlen($bytes) > ($row ? 262144 : 65536)) throw new DomainException('director_size');
        if (!$row && json_decode($bytes, true, 32, JSON_THROW_ON_ERROR) !== $next) {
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

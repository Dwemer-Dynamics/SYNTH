<?php

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use LogicException;
use RuntimeException;

/** Lock order for caller-owned transactions: session, execution, policy. Never keep locks over delivery. */
final class SpectatorPolicyDao
{
    use UsesEntityManager;

    private const POLICY = "scope = 'general' AND config_key = 'player.spectator'";

    private function requireTransaction(): void
    {
        // The legacy driver has an external transaction owner. Native DBAL tracks its own BEGIN.
        $db = $this->connection();
        $active = $db->getDriver() instanceof \Synth\Core\Doctrine\SharedSessionDriver
            ? pg_transaction_status($db->getNativeConnection()) === PGSQL_TRANSACTION_INTRANS
            : $db->isTransactionActive();
        if (!$active) {
            throw new LogicException('An open PostgreSQL transaction is required.');
        }
    }

    /** @return array{epoch:string,revision:string,enabled:bool} */
    public function snapshot(): array
    {
        return $this->lockedPolicy(false);
    }

    /** snapshot() in its own transaction, for management endpoints without an outer transaction. */
    public function readPolicy(): array
    {
        return $this->inTransaction(fn (): array => $this->snapshot());
    }

    private function lockedPolicy(bool $exclusive): array
    {
        $this->requireTransaction();
        $row = $this->connection()->fetchAssociative(
            'SELECT spectator_epoch AS epoch, spectator_revision::text AS revision, config_value
             FROM public.core_config_setting WHERE '.self::POLICY.
            ' AND spectator_revision >= 0 AND spectator_epoch IS NOT NULL
              AND config_value = (spectator_revision % 2)::text FOR '.($exclusive ? 'UPDATE' : 'SHARE')
        );
        if (!$row) {
            throw new RuntimeException('Spectator policy unavailable.');
        }

        return ['epoch' => $row['epoch'], 'revision' => $row['revision'], 'enabled' => $row['config_value'] === '1'];
    }

    /** The editor owns no outer transaction. A conflict carries the authoritative snapshot. */
    public function compareAndSet(string $epoch, string $revision, bool $enabled): array
    {
        if ($this->connection()->isTransactionActive()) {
            throw new LogicException('Policy edit requires its own transaction.');
        }

        return $this->inTransaction(function () use ($epoch, $revision, $enabled): array {
            $current = $this->lockedPolicy(true);
            $conflict = $epoch !== $current['epoch'] || $revision !== $current['revision'];
            if (!$conflict && $enabled !== $current['enabled']) {
                $this->connection()->executeStatement(
                    'UPDATE public.core_config_setting SET config_value = ?, spectator_revision = spectator_revision + 1,
                     updated_at = CURRENT_TIMESTAMP WHERE '.self::POLICY,
                    [$enabled ? '1' : '0']
                );
                $current = $this->snapshot();
                if ($current['enabled'] !== $enabled) {
                    throw new RuntimeException('Spectator edit failed.');
                }
            }

            return ['conflict' => $conflict, 'policy' => $current];
        });
    }

    /** Offline restore/reset only. Previous bindings and admissions then fail the epoch check. */
    public function rotateEpoch(): array
    {
        $this->lockedPolicy(true);
        $this->connection()->executeStatement(
            'UPDATE public.core_config_setting SET spectator_epoch = gen_random_uuid() WHERE '.self::POLICY
        );

        return $this->snapshot();
    }

    private function lockOwner(string $session, int $generation): array
    {
        $this->requireTransaction();
        $owner = $this->connection()->fetchAssociative(
            "SELECT spectator_epoch, spectator_generation, spectator_verifier, spectator_applied::text
             FROM public.core_runtime_session WHERE session_id = ? AND active_generation = ? AND state = 'active'
             AND capabilities @> '[\"dialogue.spectator.v1\"]'::jsonb FOR UPDATE",
            [$session, $generation]
        );
        if (!$owner) {
            throw new RuntimeException('Spectator owner unavailable.');
        }

        return $owner;
    }

    /** Only after an accepted, non-replayed v2 init. Never persist or log the returned binding. */
    public function bind(string $session, int $generation): array
    {
        $this->lockOwner($session, $generation);
        $policy = $this->snapshot();
        $binding = bin2hex(random_bytes(32));
        $this->connection()->executeStatement(
            'UPDATE public.core_runtime_session SET spectator_epoch = ?, spectator_generation = ?,
             spectator_verifier = ?, spectator_applied = NULL WHERE session_id = ?',
            [$policy['epoch'], $generation, hash('sha256', $binding), $session]
        );

        return ['policy' => $policy, 'binding' => $binding];
    }

    /** One init's grant: bound only once the policy has left revision 0, so a never-enabled policy changes no wire. */
    public function grant(string $session, int $generation): ?array
    {
        return $this->inTransaction(function () use ($session, $generation): ?array {
            $this->lockOwner($session, $generation);
            return $this->snapshot()['revision'] === '0' ? null : $this->bind($session, $generation);
        });
    }

    /** sync() in its own transaction, for the sync endpoint. */
    public function syncOwner(string $session, int $generation, #[\SensitiveParameter] string $binding, string $epoch,
        ?string $applied): array
    {
        return $this->inTransaction(fn (): array => $this->sync($session, $generation, $binding, $epoch, $applied));
    }

    /** The admitted revision of a request of a session bound in that generation and epoch; null when not negotiated. */
    public function boundAdmission(string $session, string $request, int $generation): ?string
    {
        $revision = $this->connection()->fetchOne(
            'SELECT e.spectator_revision::text FROM public.core_request_execution e
             JOIN public.core_runtime_session s ON s.session_id = e.session_id AND s.spectator_generation = e.generation
               AND s.spectator_epoch = e.spectator_epoch AND s.spectator_verifier IS NOT NULL
             WHERE e.session_id = ? AND e.request_id = ? AND e.generation = ? AND e.spectator_revision IS NOT NULL',
            [$session, $request, $generation]
        );

        return is_string($revision) ? $revision : null;
    }

    /** Read-only polling leaves confirmation unchanged. A late ACK never advances or regresses it. */
    public function sync(string $session, int $generation, #[\SensitiveParameter] string $binding, string $epoch, ?string $applied = null): array
    {
        $owner = $this->lockOwner($session, $generation);
        if ($epoch !== $owner['spectator_epoch'] || (string) $generation !== (string) $owner['spectator_generation']
            || !is_string($owner['spectator_verifier']) || !hash_equals($owner['spectator_verifier'], hash('sha256', $binding))) {
            throw new RuntimeException('Invalid Spectator binding.');
        }
        $policy = $this->snapshot();
        if ($epoch !== $policy['epoch']) {
            throw new RuntimeException('Spectator reinitialization required.');
        }
        $accepted = $owner['spectator_applied'];
        foreach ([$applied, $accepted] as $revision) {
            if ($revision !== null && (!preg_match('/^(0|[1-9][0-9]{0,18})$/D', $revision)
                || (int) $revision > (int) $policy['revision'] || (string) (int) $revision !== $revision)) {
                throw new RuntimeException('Invalid Spectator acknowledgement.');
            }
        }
        if ($applied === $policy['revision'] && $accepted !== $applied) {
            $this->connection()->executeStatement(
                'UPDATE public.core_runtime_session SET spectator_applied = ? WHERE session_id = ?',
                [$applied, $session]
            );
            $accepted = $applied;
        }

        return ['policy' => $policy, 'applied_revision' => $accepted];
    }

    // Read only. sync(null) locks the active bound session and policy without acknowledging a revision.
    public function directorManifest(array $probe, #[\SensitiveParameter] string $binding): ?array
    {
        return $this->inTransaction(function () use ($probe, $binding): ?array {
            $state = $this->sync($probe['session_id'], $probe['generation'], $binding, $probe['epoch']);
            if (!$state['policy']['enabled'] || $state['policy']['revision'] !== $probe['revision']
                || $state['applied_revision'] !== $probe['revision']) return null;

            $json = $this->connection()->fetchOne(
                "SELECT r.capabilities::text FROM public.core_runtime_session r
                 WHERE r.session_id = ? AND r.active_generation = ? AND r.runtime_variant = ?
                   AND r.game = 'fo4' AND r.state = 'active'
                   AND EXISTS (SELECT 1 FROM public.core_protocol_event p
                       WHERE p.session_id = r.session_id AND p.generation = r.active_generation AND p.event_type = 'init'
                         AND p.canonical_event->'protocol_version' = '2'::jsonb
                         AND p.canonical_event->>'runtime_variant' = r.runtime_variant
                         AND p.canonical_event->'capabilities' = r.capabilities)",
                [$probe['session_id'], $probe['generation'], $probe['runtime_variant']]
            );
            $caps = is_string($json) ? json_decode($json, false, 3, JSON_THROW_ON_ERROR) : null;
            return is_array($caps) ? $caps : null;
        });
    }

    /** Replaces insertClaim for new sensitive work only. A duplicate aborts, never updating the first admission. */
    public function insertClaim(string $session, string $request, string $turn, int $generation, string $sha256,
        string $eventType, int $contextSequence): array
    {
        $this->requireTransaction();
        $this->connection()->executeStatement(
            "INSERT INTO public.core_request_execution
             (session_id, request_id, turn_id, generation, request_sha256, event_type, state, spectator_context_sequence)
             VALUES (?, ?, ?, ?, ?, ?, 'claimed', ?)",
            [$session, $request, $turn, $generation, $sha256, $eventType, $contextSequence]
        );
        $policy = $this->snapshot();
        $this->connection()->executeStatement(
            'UPDATE public.core_request_execution SET spectator_epoch = ?, spectator_revision = ?, spectator_enabled = ?
             WHERE session_id = ? AND request_id = ?',
            [$policy['epoch'], $policy['revision'], $policy['enabled'] ? 'true' : 'false', $session, $request]
        );

        return $policy;
    }

    /** Null means unknown or mismatched. Compare to snapshot() under the same transaction before release. */
    public function admission(string $session, string $request, string $turn, int $generation, string $sha256,
        int $contextSequence): ?array
    {
        $this->requireTransaction();
        $row = $this->connection()->fetchAssociative(
            'SELECT spectator_epoch AS epoch, spectator_revision::text AS revision, spectator_enabled::int AS enabled
             FROM public.core_request_execution WHERE session_id = ? AND request_id = ? AND turn_id = ?
             AND generation = ? AND request_sha256 = ? AND spectator_context_sequence = ?
             AND spectator_epoch IS NOT NULL AND spectator_revision >= 0
             AND spectator_enabled::int = spectator_revision % 2 FOR SHARE',
            [$session, $request, $turn, $generation, $sha256, $contextSequence]
        );

        return $row ? ['epoch' => $row['epoch'], 'revision' => $row['revision'], 'enabled' => (int) $row['enabled'] === 1] : null;
    }
}

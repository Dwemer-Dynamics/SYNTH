<?php

/**
 * Reads and writes public.core_interact_run and public.core_interact_receipt under the caller's transaction.
 *
 * A repeated insert does not change the first row. ON CONFLICT preserves idempotency and detects immutable
 * field mismatches. This class does not write core_action_receipt.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use RuntimeException;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

final class InteractRunDao
{
    use UsesEntityManager;

    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';
    public const MISMATCH = 'mismatch';
    public const SESSION_MISMATCH = 'session_mismatch';
    public const ACCEPTED = 'accepted';
    public const INACTIVE = 'inactive';

    private const LOCK_PREFIX = 'synth.interact.playthrough:';

    /**
     * Serializes work for one active playthrough inside a transaction, locking active runtime session row(s) FOR UPDATE.
     *
     * @template T
     * @param Closure(?int): T $work
     * @return array{outcome: string, result: T|null}
     */
    public function withActivePlaythrough(string $playthroughId, Closure $work, string $sessionId): array
    {
        return $this->inTransaction(function () use ($playthroughId, $work, $sessionId): array {
            $connection = $this->connection();
            $isPostgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
            if ($isPostgres) {
                // Replay and init take this same session lock before locking the runtime row.
                $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtext(?))', [$sessionId]);
                $connection->executeStatement(
                    'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                    [self::LOCK_PREFIX . $playthroughId]
                );
            }
            // Lock the requested runtime row before any run or receipt, in the same order as init.
            $active = $this->activeSessionGeneration($playthroughId, $sessionId);
            if ($active === null && !$connection->fetchOne(
                "SELECT 1 FROM public.core_runtime_session WHERE playthrough_id = ? AND state = 'active' LIMIT 1",
                [$playthroughId]
            )) {
                return ['outcome' => self::INACTIVE, 'result' => null];
            }

            return ['outcome' => self::ACCEPTED, 'result' => $work($active)];
        });
    }

    /**
     * Locks and returns the active_generation of $sessionId while it is active on $playthroughId, or null otherwise.
     */
    public function activeSessionGeneration(string $playthroughId, string $sessionId): ?int
    {
        $connection = $this->connection();
        $lockClause = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
        $value = $connection->fetchOne(
            "SELECT active_generation
               FROM public.core_runtime_session
              WHERE session_id = ? AND playthrough_id = ? AND state = 'active'" . $lockClause,
            [$sessionId, $playthroughId]
        );

        return $value === false || $value === null ? null : (int) $value;
    }

    /**
     * Tells whether $sessionId is currently active on $playthroughId (and matches $expectedGeneration when given).
     */
    public function sessionMatches(string $playthroughId, string $sessionId, ?int $expectedGeneration = null): bool
    {
        $generation = $this->activeSessionGeneration($playthroughId, $sessionId);
        if ($generation === null) {
            return false;
        }

        return $expectedGeneration === null || $generation === $expectedGeneration;
    }

    /**
     * Inserts one run. The same session and request id keeps the first row.
     *
     * @param array{run_id: string, request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, plan: string, created_at: DateTimeImmutable, expires_at: DateTimeImmutable, request_digest?: string} $run
     * @return array{status: string, row: array<string, mixed>}
     */
    public function insert(array $run): array
    {
        $connection = $this->connection();
        $affected = $connection->executeStatement(
            'INSERT INTO public.core_interact_run ('
            . 'run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ' . $this->jsonSlot() . ', ?, ?) '
            . 'ON CONFLICT (session_id, request_id) DO NOTHING',
            [
                $run['run_id'],
                $run['request_id'],
                $run['playthrough_id'],
                $run['session_id'],
                $run['composition_id'],
                $run['composition_rev'],
                $run['target_rid'],
                $run['plan'],
                $run['created_at'],
                $run['expires_at'],
            ],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::STRING,
                PreciseDateTimeType::NAME,
                PreciseDateTimeType::NAME,
            ]
        );
        $row = $this->findByRequest($run['session_id'], $run['request_id']);
        if ($row === null) {
            throw new RuntimeException('The interact run was not stored.');
        }
        if ($affected === 1) {
            return ['status' => self::RECORDED, 'row' => $row];
        }
        if (!self::sessionGenerationMatches($row, $run)) {
            return ['status' => self::SESSION_MISMATCH, 'row' => $row];
        }

        return ['status' => self::sameRun($row, $run) ? self::DUPLICATE : self::MISMATCH, 'row' => $row];
    }

    /**
     * Returns the run already stored for this session and request, or null when none exists.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string, session_generation?: int|null} $run
     * @return array{status: string, row: array<string, mixed>}|null
     */
    public function findStored(array $run): ?array
    {
        $row = $this->findByRequest($run['session_id'], $run['request_id']);
        if ($row === null) {
            return null;
        }
        if (!self::sessionGenerationMatches($row, $run)) {
            return ['status' => self::SESSION_MISMATCH, 'row' => $row];
        }

        return ['status' => self::sameRun($row, $run) ? self::DUPLICATE : self::MISMATCH, 'row' => $row];
    }

    /**
     * Locks one run row FOR UPDATE, or returns null when that run does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function lockRun(string $runId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at '
            . 'FROM public.core_interact_run WHERE run_id = ? FOR UPDATE',
            [$runId]
        );

        return $row === false ? null : $row;
    }

    /**
     * Counts the runs of one composition a playthrough opened at or after $since.
     */
    public function countSince(string $playthroughId, string $compositionId, DateTimeImmutable $since): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM public.core_interact_run WHERE playthrough_id = ? AND composition_id = ? AND created_at >= ?',
            [$playthroughId, $compositionId, $since],
            [ParameterType::STRING, ParameterType::STRING, PreciseDateTimeType::NAME]
        );
    }

    /**
     * Returns the stored receipt for one run, or null when none has been written.
     *
     * @return array{steps: array<mixed>, narration: array{text: string, parts: list<string>}}|null
     */
    public function findReceipt(string $runId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT steps, narration FROM public.core_interact_receipt WHERE run_id = ?',
            [$runId]
        );
        if ($row === false) {
            return null;
        }

        return self::receiptPayload($row);
    }

    /**
     * Inserts one receipt. An identical step list keeps the first narration.
     *
     * @return array{status: string, narration: array{text: string, parts: list<string>}}
     */
    public function insertReceipt(string $runId, string $steps, string $narration, DateTimeImmutable $now): array
    {
        $connection = $this->connection();
        $affected = $connection->executeStatement(
            'INSERT INTO public.core_interact_receipt (run_id, steps, narration, recorded_at) VALUES (?, '
            . $this->jsonSlot() . ', ?, ?) ON CONFLICT (run_id) DO NOTHING',
            [$runId, $steps, $narration, $now],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, PreciseDateTimeType::NAME]
        );
        $stored = $this->findReceipt($runId);
        if ($stored === null) {
            throw new RuntimeException('The interact receipt was not stored.');
        }
        if ($affected === 1) {
            return ['status' => self::RECORDED, 'narration' => $stored['narration']];
        }
        $expected = json_decode($steps, true);

        return [
            'status' => is_array($expected) && self::canonicalJson($stored['steps']) === self::canonicalJson($expected) ? self::DUPLICATE : self::MISMATCH,
            'narration' => $stored['narration'],
        ];
    }

    /** The committed receipt owns its history and both queued messages, even if speech later fails. */
    public function recordReceiptOwner(string $sessionId, string $runId, int $generation, string $request, string $response): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO public.core_request_execution
                (session_id, request_id, turn_id, generation, request_sha256, event_type, state,
                 response_content_type, response_body, completed_at)
             VALUES (?, ?, ?, ?, ?, 'interact.receipt', 'complete', 'application/json', convert_to(?, 'UTF8'), NOW())",
            [$sessionId, $runId, $runId, $generation, hash('sha256', $request), $response]
        );
    }

    /**
     * Records a player.action context event for a completed Interact run into core_context_event
     * (and core_history_event when the active session has a runtime context snapshot).
     *
     * @param array<string, mixed> $payload
     */
    public function recordContextEvent(string $playthroughId, string $sessionId, string $runId, string $text, string $people, array $payload, int $gamets, int $localts, ?int $expectedGeneration = null): void
    {
        $connection = $this->connection();
        $partyJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $contextMetaJson = json_encode(['playthrough_id' => $playthroughId, 'interact_run_id' => $runId], JSON_THROW_ON_ERROR);
        $this->inTransaction(function () use ($connection, $playthroughId, $sessionId, $runId, $text, $people, $partyJson, $contextMetaJson, $gamets, $localts, $expectedGeneration): void {
            $activeGeneration = $this->activeSessionGeneration($playthroughId, $sessionId);
            if ($activeGeneration === null || ($expectedGeneration !== null && $activeGeneration !== $expectedGeneration)) {
                return;
            }
            $snapshot = $connection->fetchAssociative(
                "SELECT c.generation, c.snapshot_sequence
                   FROM public.core_runtime_context c
                  WHERE c.session_id = ? AND c.playthrough_id = ? AND c.generation = ?
                  ORDER BY c.snapshot_sequence DESC LIMIT 1",
                [$sessionId, $playthroughId, $activeGeneration]
            );
            $generation = is_array($snapshot) ? (int) $snapshot['generation'] : $activeGeneration;
            $sequence = is_array($snapshot) ? (int) $snapshot['snapshot_sequence'] : null;

            $rowid = $connection->fetchOne(
                "INSERT INTO public.core_context_event (
                    type, data, sess, gamets, localts, ts, people, location, party, delivery_state,
                    synth_session_id, synth_generation, synth_context_sequence, synth_request_id, context_metadata
                ) VALUES (
                    'player.action', ?, ?, ?, ?, ?, ?, '', ?, 'received', ?, ?, ?, ?, CAST(? AS jsonb)
                ) RETURNING rowid",
                [$text, $playthroughId, $gamets, $localts, (string) $localts, $people, $partyJson,
                    $sessionId, $generation, $sequence, $runId, $contextMetaJson]
            );

            if ($rowid !== false && $generation !== null && $sequence !== null) {
                $connection->executeStatement(
                    "INSERT INTO public.core_history_event (
                        session_id, generation, context_sequence, request_id, playthrough_id, eventlog_rowid, event_payload
                    )
                    SELECT ?, ?, ?, ?, ?, rowid, to_jsonb(e)
                      FROM public.core_context_event e
                     WHERE e.rowid = ?",
                    [$sessionId, $generation, $sequence, $runId, $playthroughId, (int) $rowid]
                );
            }
        });
    }

    /**
     * Resolves an 8-digit target reference id in $playthroughId to its registered NPC row, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findTargetNpc(string $playthroughId, string $targetRid): ?array
    {
        $row = $this->connection()->fetchAssociative(
            "SELECT n.id, n.npc_name, n.core, n.npc_static_bio, n.personality, n.occupation, n.goals, n.speechstyle, n.profile_id, n.voiceid
               FROM public.core_actor_identity a
               JOIN public.core_npc n ON n.actor_identity_id = a.id
              WHERE a.game = 'fo4'
                AND a.playthrough_id = ?
                AND upper(a.full_form_id) = ?
                AND (n.scope_playthrough_id IS NULL OR n.scope_playthrough_id = a.playthrough_id)
              ORDER BY n.id LIMIT 1",
            [$playthroughId, '0X' . strtoupper($targetRid)]
        );

        return $row === false ? null : $row;
    }

    private function jsonSlot(): string
    {
        return $this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform
            ? 'CAST(? AS JSONB)'
            : '?';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByRequest(string $sessionId, string $requestId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT run_id, request_id, playthrough_id, session_id, composition_id, composition_rev, '
            . 'target_rid, plan, created_at, expires_at '
            . 'FROM public.core_interact_run WHERE session_id = ? AND request_id = ?',
            [$sessionId, $requestId]
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $run
     */
    private static function sessionGenerationMatches(array $row, array $run): bool
    {
        $plan = json_decode((string) $row['plan'], true);
        if (!is_array($plan) || !is_int($plan['session_generation'] ?? null)) {
            return false;
        }

        return $plan['session_generation'] === ($run['session_generation'] ?? null);
    }

    /**
     * @param array<string, mixed> $row
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string, session_generation?: int|null} $run
     */
    private static function sameRun(array $row, array $run): bool
    {
        $plan = json_decode((string) $row['plan'], true);
        if (!is_array($plan)) {
            return false;
        }

        return strtolower((string) $row['request_id']) === $run['request_id']
            && (string) $row['session_id'] === $run['session_id']
            && (string) $row['playthrough_id'] === $run['playthrough_id']
            && (string) $row['composition_id'] === $run['composition_id']
            && (int) $row['composition_rev'] === $run['composition_rev']
            && (string) $row['target_rid'] === $run['target_rid']
            && ($plan['target_kind'] ?? null) === $run['target_kind']
            && self::canonicalJson($plan['effects_supported'] ?? null) === self::canonicalJson($run['effects_supported'])
            && (!array_key_exists('request_digest', $run) || ($plan['request_digest'] ?? null) === $run['request_digest']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{steps: array<mixed>, narration: array{text: string, parts: list<string>}}
     */
    private static function receiptPayload(array $row): array
    {
        $steps = json_decode((string) $row['steps'], true);
        $narration = json_decode((string) $row['narration'], true);
        if (!is_array($steps) || !is_array($narration) || !is_string($narration['text'] ?? null) || !is_array($narration['parts'] ?? null)) {
            throw new RuntimeException('The interact receipt row is not readable.');
        }
        $parts = [];
        foreach ($narration['parts'] as $part) {
            if (!is_string($part)) {
                throw new RuntimeException('The interact receipt narration is not readable.');
            }
            $parts[] = $part;
        }

        return ['steps' => $steps, 'narration' => ['text' => $narration['text'], 'parts' => $parts]];
    }

    /** PostgreSQL JSONB may reorder object keys. Keep list order and scalar types exact. */
    private static function canonicalJson(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonicalJson(...), $value);
    }
}

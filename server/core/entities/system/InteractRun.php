<?php

// System facade for Interact runs and receipts (core_interact_run and core_interact_receipt).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Closure;
use DateTimeImmutable;
use Synth\Core\DbManager\Dao\InteractRunDao;
use Synth\Core\Entities\Base\AbstractInteractRun;

/** One admitted Interact run and its stored receipt operations. */
final class InteractRun extends AbstractInteractRun
{
    use CopiesMappedEntity;

    public const RECORDED = InteractRunDao::RECORDED;
    public const DUPLICATE = InteractRunDao::DUPLICATE;
    public const MISMATCH = InteractRunDao::MISMATCH;
    public const SESSION_MISMATCH = InteractRunDao::SESSION_MISMATCH;
    public const ACCEPTED = InteractRunDao::ACCEPTED;
    public const INACTIVE = InteractRunDao::INACTIVE;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractInteractRun $mapped): self
    {
        return self::copyOf($mapped);
    }

    /**
     * Runs $work inside a transaction that locks the active runtime session row(s) FOR UPDATE.
     *
     * @template T
     * @param Closure(?int): T $work
     * @return array{outcome: string, result: T|null}
     */
    public static function withActivePlaythrough(string $playthroughId, Closure $work, string $sessionId, ?object $db = null): array
    {
        return InteractRunDao::current($db)->withActivePlaythrough($playthroughId, $work, $sessionId);
    }

    /** Locks and returns the active_generation of $sessionId on $playthroughId, or null when inactive/mismatched. */
    public static function activeSessionGeneration(string $playthroughId, string $sessionId, ?object $db = null): ?int
    {
        return InteractRunDao::current($db)->activeSessionGeneration($playthroughId, $sessionId);
    }

    /** Whether $sessionId is currently active on $playthroughId (and matches $expectedGeneration when given). */
    public static function sessionMatches(string $playthroughId, string $sessionId, ?int $expectedGeneration = null, ?object $db = null): bool
    {
        return InteractRunDao::current($db)->sessionMatches($playthroughId, $sessionId, $expectedGeneration);
    }

    /**
     * Inserts one run. The same session and request id keeps the first row.
     *
     * @param array{run_id: string, request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, plan: string, created_at: DateTimeImmutable, expires_at: DateTimeImmutable, request_digest?: string} $run
     * @return array{status: string, row: array<string, mixed>}
     */
    public static function insert(array $run, ?object $db = null): array
    {
        return InteractRunDao::current($db)->insert($run);
    }

    /**
     * Returns the run already stored for this session and request, or null when none exists.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, composition_id: string, composition_rev: int, target_rid: string, target_kind: string, effects_supported: list<array{name: string, v: int}>, request_digest?: string} $run
     * @return array{status: string, row: array<string, mixed>}|null
     */
    public static function findStored(array $run, ?object $db = null): ?array
    {
        return InteractRunDao::current($db)->findStored($run);
    }

    /**
     * Locks one run row FOR UPDATE, or returns null when that run does not exist.
     *
     * @return array<string, mixed>|null
     */
    public static function lockRun(string $runId, ?object $db = null): ?array
    {
        return InteractRunDao::current($db)->lockRun($runId);
    }

    /** Counts the runs of one composition a playthrough opened at or after $since. */
    public static function countSince(string $playthroughId, string $compositionId, DateTimeImmutable $since, ?object $db = null): int
    {
        return InteractRunDao::current($db)->countSince($playthroughId, $compositionId, $since);
    }

    /**
     * Returns the stored receipt for one run, or null when none has been written.
     *
     * @return array{steps: array<mixed>, narration: array{text: string, parts: list<string>}}|null
     */
    public static function findReceipt(string $runId, ?object $db = null): ?array
    {
        return InteractRunDao::current($db)->findReceipt($runId);
    }

    /**
     * Inserts one receipt. An identical step list keeps the first narration.
     *
     * @return array{status: string, narration: array{text: string, parts: list<string>}}
     */
    public static function insertReceipt(string $runId, string $steps, string $narration, DateTimeImmutable $now, ?object $db = null): array
    {
        return InteractRunDao::current($db)->insertReceipt($runId, $steps, $narration, $now);
    }

    public static function activeContext(string $playthroughId, string $sessionId, int $generation): ?array
    {
        return InteractRunDao::current()->activeContext($playthroughId, $sessionId, $generation);
    }

    public static function recentEvents(array $scope, ?int $reader, int $limit): array
    {
        return InteractRunDao::current()->recentEvents(
            $scope['playthrough_id'], $scope['session_id'], $scope['session_generation'], $scope['context_sequence'] ?? 0, $reader, $limit
        );
    }

    public static function recordReceiptOwner(string $sessionId, string $runId, int $generation, string $request, string $response): void
    {
        InteractRunDao::current()->recordReceiptOwner($sessionId, $runId, $generation, $request, $response);
    }

    /**
     * Records one player.action context event for a completed Interact run.
     *
     * @param array<string, mixed> $payload
     */
    public static function recordContextEvent(string $playthroughId, string $sessionId, string $runId, string $text, string $people, array $payload, int $localts, int $expectedGeneration, ?int $sequence, ?object $db = null): void
    {
        InteractRunDao::current($db)->recordContextEvent($playthroughId, $sessionId, $runId, $text, $people, $payload, $localts, $expectedGeneration, $sequence);
    }

    /**
     * Resolves a placed actor reference id in this playthrough to its registered NPC row, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findTargetNpc(string $playthroughId, string $targetRid, ?object $db = null): ?array
    {
        return InteractRunDao::current($db)->findTargetNpc($playthroughId, $targetRid);
    }
}

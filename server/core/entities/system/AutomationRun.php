<?php

// Runs of automation scripts and the model jobs they wait on, for the managers and workers.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\AutomationRunDao;

final class AutomationRun
{
    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        return AutomationRunDao::current()->find($id);
    }

    /** Active runs and ended ones whose NPCs are still to be released, the least recently advanced first. @return list<array<string, mixed>> */
    public static function pending(string $playthrough, int $limit): array
    {
        return AutomationRunDao::current()->pending($playthrough, $limit);
    }

    /** The newest runs, ended ones included. @return list<array<string, mixed>> */
    public static function recent(string $playthrough, int $limit, ?string $origin = null): array
    {
        return AutomationRunDao::current()->recent($playthrough, $limit, $origin);
    }

    /** @return list<array<string, mixed>> */
    public static function active(string $playthrough): array
    {
        return AutomationRunDao::current()->active($playthrough);
    }

    /** How each named run ended. @param list<string> $ids @return array<string, array{status: string, reason: ?string}> */
    public static function outcomes(array $ids): array
    {
        return AutomationRunDao::current()->outcomes($ids);
    }

    /**
     * Stores a new run, or says why not: 'name_active' or 'too_many'. With $replace the active run of that name ends as replaced.
     *
     * @param array<string, mixed> $run id, name, origin, depth, program, threads, vars, checkpoints, actors
     */
    public static function create(string $playthrough, array $run, bool $replace, int $maxActive): ?string
    {
        return AutomationRunDao::current()->create($playthrough, $run, $replace, $maxActive);
    }

    /** Writes one advanced run when nobody changed it meanwhile; the new revision, or null when it changed. @param array<string, mixed> $run */
    public static function save(array $run): ?int
    {
        return AutomationRunDao::current()->save($run);
    }

    /** Ends an active run from outside the worker; its NPCs are released on the next pass when it ever started. */
    public static function finish(string $id, string $status, string $reason): bool
    {
        return AutomationRunDao::current()->finish($id, $status, $reason);
    }

    /** Ends the active runs of one saved script when it is deleted. @return int how many were stopped */
    public static function finishNamed(string $playthrough, string $name, string $reason): int
    {
        return AutomationRunDao::current()->finishNamed($playthrough, $name, $reason);
    }

    /** Ends runs of a game session that is gone and has not come back. @return list<array<string, mixed>> the active ones it ended */
    public static function endStale(string $playthrough, string $session, int $seconds): array
    {
        return AutomationRunDao::current()->endStale($playthrough, $session, $seconds);
    }

    /** NPCs the active runs direct, as "form id|plugin" in lower case. @return list<string> */
    public static function claimedActors(string $playthrough): array
    {
        return AutomationRunDao::current()->claimedActors($playthrough);
    }

    /** One run is advanced by one worker at a time. */
    public static function tryLock(string $id): bool
    {
        return AutomationRunDao::current()->tryLock($id);
    }

    public static function unlock(string $id): void
    {
        AutomationRunDao::current()->unlock($id);
    }

    /** @param array<string, mixed> $request */
    public static function addJob(string $id, string $playthrough, string $run, string $kind, array $request): void
    {
        AutomationRunDao::current()->addJob($id, $playthrough, $run, $kind, $request);
    }

    /** @return array<string, mixed>|null */
    public static function job(string $id): ?array
    {
        return AutomationRunDao::current()->job($id);
    }

    public static function countJobs(): int
    {
        return AutomationRunDao::current()->countJobs();
    }

    /** Takes the oldest waiting model job, once. Jobs of ended runs are dropped, never answered. @return array<string, mixed>|null */
    public static function claimJob(): ?array
    {
        return AutomationRunDao::current()->claimJob();
    }

    /** Stores the answer, or the error that stands in for one. */
    public static function settleJob(string $id, ?string $answer, ?string $error): void
    {
        AutomationRunDao::current()->settleJob($id, $answer, $error);
    }

    /** Takes a waiting narrator line for one narrator turn, once. @return array<string, mixed>|null */
    public static function claimNarration(string $id, string $playthrough, string $session, string $request): ?array
    {
        return AutomationRunDao::current()->claimNarration($id, $playthrough, $session, $request);
    }

    /** Settles the narrator line that this turn speaks, if a script asked for one. */
    public static function settleNarration(string $request, ?string $error): void
    {
        AutomationRunDao::current()->settleNarration($request, $error);
    }

    /** Puts a taken job back when the model provider was busy. */
    public static function requeueJob(string $id): void
    {
        AutomationRunDao::current()->requeueJob($id);
    }

    public static function deleteJob(string $id): void
    {
        AutomationRunDao::current()->deleteJob($id);
    }
}

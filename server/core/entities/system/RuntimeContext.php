<?php

// One row of core_runtime_context as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\HistoryEventDao;
use Synth\Core\DbManager\Dao\RuntimeContextDao;
use Synth\Core\Entities\Base\AbstractRuntimeContext;

/** One row of core_runtime_context. */
final class RuntimeContext extends AbstractRuntimeContext
{
    use CopiesMappedEntity;

    // Check for a prior capture on the same transaction that will insert this one.
    public static function firstCaptureInPlaythrough(object $db, string $playthrough): bool {
        return RuntimeContextDao::current($db)->firstCaptureInPlaythrough($playthrough);
    }

    // Read the stored observation projection only for the committed admission.
    public static function recordedObservations(object $db, string $session, array $event): array {
        return HistoryEventDao::current($db)->recordedObservations(
            $session, (int) $event['generation'], (int) $event['payload']['snapshot_sequence'],
            (string) $event['payload']['playthrough_id'], (string) $event['request_id']
        );
    }

    // Use the same active-load and idle-turn check as native settings, with the recipient pinned.
    public static function recordInteract(array $request, bool $terminal): void {
        RuntimeContextDao::current()->recordInteract($request, $terminal);
    }

    public static function allowsExchange(array $request): bool {
        return RuntimeContextDao::current()->canReadGlobals($request, exchange: true);
    }

    /** Only a completed publication of the current player can open global settings. */
    public static function canReadGlobals(array $request, bool $lock = false, bool $knownProfiles = false,
        bool $vrSuggestions = false, bool $knownCards = false): bool
    {
        return RuntimeContextDao::current()->canReadGlobals($request, $lock, $knownProfiles, vrSuggestions: $vrSuggestions,
            knownCards: $knownCards);
    }

    /** Hold the session guard through both ownership checks and the complete snapshot. */
    public static function withGlobalsRead(string $session, bool $negotiate, \Closure $work): array
    {
        return RuntimeContextDao::current()->withGlobalsRead($session, $negotiate, $work);
    }

    /** Bind a draft to one negotiation in the current session. */
    public static function globalsOwner(string $session, bool $rotate): string
    {
        return RuntimeContextDao::current()->globalsOwner($session, $rotate);
    }

    /** A failed capability probe must leave the committed switch reply usable. */
    public static function favoriteStorageReady(): bool {
        try {
            return RuntimeContextDao::current()->probeFavoriteStorage();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Supply a session-bound receipt operation only within the pinned favorite transaction. */
    public static function withFavoriteLock(string $session, string $scope, array $keys, \Closure $work): array {
        return RuntimeContextDao::current()->withGlobalsLock($session, $scope, $keys, $work, favorites: true);
    }

    /** Keep the active load and the compared settings stable through commit. */
    public static function withGlobalsLock(string $session, string $scope, array $keys, \Closure $work): array
    {
        return RuntimeContextDao::current()->withGlobalsLock($session, $scope, $keys, $work);
    }

    /** The Globals session guard inside the caller's open transaction. */
    public static function guardOpenTransaction(array $request): bool
    {
        return RuntimeContextDao::current()->guardOpenTransaction($request);
    }

    /** Latest flat init and stored row versions, or an empty string if unavailable. */
    public static function globalsRevision(array $request, bool $lock, string $scope, array $keys): string
    {
        return RuntimeContextDao::current()->globalsRevision($request, $lock, $scope, $keys);
    }

    /** How far the snapshot's target stood from the player, in game units; null when the snapshot does not say. */
    public static function targetDistance(string $sessionId, int $generation, int $sequence, ?object $db = null): ?float
    {
        return RuntimeContextDao::current($db)->targetDistance($sessionId, $generation, $sequence);
    }

    /** The canonical player matching the snapshot's saved identity, or zero. */
    public static function savedPlayerIdentityId(string $sessionId, int $generation, int $sequence): int
    {
        return RuntimeContextDao::current()->savedPlayerIdentityId($sessionId, $generation, $sequence);
    }

    /** Recent snapshots for the addressed NPC in the latest initialized load. */
    public static function addressedSnapshots(int $npcId): array
    {
        return RuntimeContextDao::current()->addressedSnapshots($npcId);
    }

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractRuntimeContext $mapped): self
    {
        return self::copyOf($mapped);
    }
}

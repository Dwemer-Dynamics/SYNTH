<?php

// One row of core_wait_diary_consent as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Closure;
use Synth\Core\DbManager\Connectors\DiaryDispatch;
use Synth\Core\DbManager\Dao\WaitDiaryConsentDao;
use Synth\Core\Entities\Base\AbstractWaitDiaryConsent;

/** One standing consent for automatic NPC diaries after a wait or a sleep. */
final class WaitDiaryConsent extends AbstractWaitDiaryConsent
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractWaitDiaryConsent $mapped): self
    {
        return self::copyOf($mapped);
    }

    // Keep the assigned profile stable while a diary job checks its settings.
    public static function lockProfile(int $profileId): void
    {
        WaitDiaryConsentDao::current()->lockProfile($profileId);
    }

    /** @return array<string, mixed>|null The NPC's name, profile and profile diary connector. */
    public static function author(int $npcId): ?array
    {
        return WaitDiaryConsentDao::current()->author($npcId);
    }

    /** @return array<string, mixed>|null What a grant for this NPC and connector would bind, with its digest. */
    public static function destination(int $npcId, int $connectorId, bool $global = false, ?string $grantDigest = null): ?array
    {
        return WaitDiaryConsentDao::current()->destination($npcId, $connectorId, $global, $grantDigest);
    }

    /** @return array<string, mixed>|null The stored grant of one NPC and scope. */
    public static function grantFor(int $npcId, string $scope): ?array
    {
        return WaitDiaryConsentDao::current()->grantFor($npcId, $scope);
    }

    /** Whether a grant for this connector still matches the live destination. */
    public static function holds(int $npcId, string $scope, int $connectorId, bool $global = false): bool
    {
        return WaitDiaryConsentDao::current()->holds($npcId, $scope, $connectorId, $global);
    }

    public static function approvedDispatch(int $npcId, string $scope, int $connectorId, bool $global, Closure $recheck): ?DiaryDispatch
    {
        return WaitDiaryConsentDao::current()->approvedDispatch($npcId, $scope, $connectorId, $global, $recheck);
    }

    /** Records a grant while the live destination still hashes to the reviewed digest. */
    public static function grant(int $npcId, string $scope, int $connectorId, string $expectedDigest, bool $global = false): bool
    {
        return WaitDiaryConsentDao::current()->grant($npcId, $scope, $connectorId, $expectedDigest, $global);
    }

    /** Removes one grant; returns whether one existed. */
    public static function revoke(int $npcId, string $scope): bool
    {
        return WaitDiaryConsentDao::current()->revoke($npcId, $scope);
    }
}

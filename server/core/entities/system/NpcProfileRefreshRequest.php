<?php

// One "Update now" of an NPC profile (core_npc_profile_refresh_request) as pages and managers see it.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcProfileRefreshRequestDao;
use Synth\Core\Entities\Base\AbstractNpcProfileRefreshRequest;

/** One row of core_npc_profile_refresh_request. */
final class NpcProfileRefreshRequest extends AbstractNpcProfileRefreshRequest
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractNpcProfileRefreshRequest $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The NPC's request as stored, or null. @return array<string, mixed>|null */
    public static function forNpc(int $npcId): ?array
    {
        return NpcProfileRefreshRequestDao::current()->find($npcId)?->toArray();
    }

    /** Whether the NPC's request was sent with this protocol request. */
    public static function sentWith(int $npcId, string $requestId): bool
    {
        return NpcProfileRefreshRequestDao::current()->sentWith($npcId, $requestId);
    }

    /** Stores a new request for the NPC. */
    public static function request(int $npcId): void
    {
        NpcProfileRefreshRequestDao::current()->request($npcId);
    }

    /** Marks the waiting requests of these NPCs as sent with one protocol request. @param list<int> $npcIds @return list<int> */
    public static function claim(array $npcIds, string $requestId): array
    {
        return NpcProfileRefreshRequestDao::current()->claim($npcIds, $requestId);
    }
}

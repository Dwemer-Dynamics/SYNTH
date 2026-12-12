<?php

declare(strict_types=1);

namespace Synth\Managers\CharacterManager;

use Synth\Core\Entities\System\Npc;
use Synth\Core\Entities\System\NpcProfileRefreshRequest;
use Synth\Managers\Notification\NotifyPublisher;

/**
 * The NPC editor's "Update now" for an NPC's dynamic profile. A request is stored per NPC and the running game is woken
 * with the notify topic profile.refresh_requested; the game answers with a profile_refresh marked `requested`, and
 * admit() keeps only the NPCs that asked. Any other refresh that includes a waiting NPC answers its request too.
 */
final class ProfileRefresh
{
    public const WAKE_TOPIC = 'profile.refresh_requested';

    /**
     * Stores an "Update now" for an NPC the game has registered and wakes the game. Returns whether the wake-up channel
     * took the hint; without it the NPC's next ordinary refresh answers the request.
     *
     * @throws \DomainException `not_found`, or `no_actor` when the game has not registered the NPC yet
     */
    public static function request(int $npcId): bool
    {
        $npc = Npc::row($npcId);
        if ($npc === null) {
            throw new \DomainException('not_found');
        }
        if (empty($npc['actor_identity_id'])) {
            throw new \DomainException('no_actor');
        }
        NpcProfileRefreshRequest::request($npcId);

        return NotifyPublisher::publish(self::WAKE_TOPIC);
    }

    /**
     * Admission of a v2 profile_refresh: marks the waiting requests of its bound NPCs as sent and, for a `requested`
     * refresh, keeps only those NPCs. Narrator bindings stay only on an ordinary refresh.
     *
     * @param array<string, array<string, mixed>> $bindings synth_profile_refresh_bindings() of the event
     * @param array<string, mixed> $event the canonical wire event
     * @return array<string, array<string, mixed>>
     */
    public static function admit(array $bindings, array $event): array
    {
        $npcIds = [];
        foreach ($bindings as $binding) {
            if (isset($binding['npc_id'])) {
                $npcIds[] = (int) $binding['npc_id'];
            }
        }
        $claimed = NpcProfileRefreshRequest::claim($npcIds, (string) ($event['request_id'] ?? ''));
        if (($event['payload']['requested'] ?? false) !== true) {
            return $bindings;
        }

        return array_filter($bindings, static fn (array $binding): bool => in_array((int) ($binding['npc_id'] ?? 0), $claimed, true));
    }
}

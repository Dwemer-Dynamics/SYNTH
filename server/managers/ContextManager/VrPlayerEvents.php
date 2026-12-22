<?php

declare(strict_types=1);

// Admission for VR player events and the reactions built on them. The headset samples the same level, combat and party
// scalars as flat; only the VR 1.2.72 lane that listed its own token is granted, so an older server never sees them.
namespace Synth\Managers\ContextManager;

final class VrPlayerEvents
{
    public const CAPABILITY = 'context.vr_player_events.v1';

    // A v2 VR 1.2.72 event of a session that listed context.player_events with the VR token.
    public static function admits(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
            && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array('context.player_events', $event['capabilities'] ?? [], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }

    // The init grant (status vr_player_events). Player reactions also need dialogue.player_reactions in the same list.
    public static function offered(array $event): bool
    {
        return ($event['type'] ?? '') === 'init' && self::admits($event);
    }

    // World reactions and offered speakers on VR ride on the VR world event grant (context.world_events.vr.v1).
    public static function eventCommentsAdmitted(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
            && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array('dialogue.event_comments', $event['capabilities'] ?? [], true)
            && in_array('context.world_events.vr.v1', $event['capabilities'] ?? [], true);
    }
}

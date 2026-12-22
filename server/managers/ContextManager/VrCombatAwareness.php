<?php

declare(strict_types=1);

// Admission for VR combat contacts, enemy awareness and the Attack action. The headset runs the flat scans through
// VR-mapped native calls ([VRContext] CombatAwareness, off by default); only the VR 1.2.72 lane that listed its own
// token is granted, so an older client or server never sees them.
namespace Synth\Managers\ContextManager;

final class VrCombatAwareness
{
    public const CAPABILITY = 'context.vr_combat_awareness.v1';

    // A v2 VR 1.2.72 event of a session that listed the VR token.
    public static function admits(array $event): bool
    {
        return ($event['protocol_version'] ?? null) === 2 && ($event['runtime_variant'] ?? '') === 'vr'
            && ($event['runtime_version'] ?? '') === '1.2.72'
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true);
    }
}

<?php

// Gate actor transitions and location ancestry on the runtime that supplied the scene.
declare(strict_types=1);

namespace Synth\Managers\ContextManager;

use DomainException;

final class ActorObservations {
    // Both grants require a known observation source.
    public static function supported(array $event): bool {
        return ($event['runtime_variant'] ?? '') === 'flat'
            || (($event['runtime_variant'] ?? '') === 'vr' && ($event['runtime_version'] ?? '') === '1.2.72');
    }

    // A later context cannot upgrade an older VR initialization.
    public static function checkSession(array $event, array $session): void {
        if ($event['runtime_variant'] === 'vr' && $event['type'] === 'context'
            && (isset($event['payload']['actor_events']) || isset($event['payload']['world']['location_ancestry']))
            && ($session['runtime_version'] ?? '') !== '1.2.72') {
            throw new DomainException('runtime_variant_mismatch');
        }
    }

    // Reject unsupported observations before admitting the context.
    public static function validateBatch(array $event): void {
        if ($event['protocol_version'] !== 2 || !in_array('context.actor_events', $event['capabilities'], true)) {
            throw new DomainException('invalid_actor_events');
        }
        if ($event['runtime_variant'] === 'vr') {
            self::validateTransitions($event);
            \synthBindActorEvents($event['payload']['actor_events'], $event['payload'], true);
        }
    }

    // A sampled death never identifies a killer or weapon.
    public static function validateTransitions(array $event): void {
        if (!self::supported($event)
            || !in_array('context.actor_events.resurrected.v1', $event['capabilities'] ?? [], true)) {
            throw new DomainException('actor_resurrections_capability_required');
        }
        // Each reference contributes at most one transition per scene.
        $seen = [];
        foreach ($event['payload']['actor_events']['events'] as $record) {
            $form = strtoupper($record['actor']['form_id']);
            $death = $record['kind'] === 'death'
                && in_array('context.actor_events.observed_death.v1', $event['capabilities'], true)
                && $record['other_form_id'] === null && $record['other_actor'] === null && $record['item'] === null;
            if ((!$death && $record['kind'] !== 'resurrected') || isset($seen[$form])
                || $form === '0X00000014' || str_starts_with($form, '0XFF')) {
                throw new DomainException($record['kind'] === 'death' ? 'invalid_actor_death' : 'invalid_actor_resurrection');
            }
            $seen[$form] = true;
        }
    }

    // Both engine observations must agree with the transition.
    public static function requireLifeState(array $state, string $kind): void {
        $alive = $kind === 'resurrected';
        if (($state['alive'] ?? null) !== $alive || ($state['life_state'] ?? '') !== ($alive ? 'alive' : 'dead')) {
            throw new DomainException($alive ? 'invalid_actor_resurrection' : 'invalid_actor_death');
        }
    }
}

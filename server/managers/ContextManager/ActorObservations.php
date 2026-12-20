<?php

// Gate actor returns and location ancestry on the runtime that supplied the scene.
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
            self::validateReturns($event);
            \synthBindActorEvents($event['payload']['actor_events'], $event['payload'], true);
        }
    }

    // VR can report only a stable non-player reference observed returning to life.
    public static function validateReturns(array $event): void {
        if (!self::supported($event)
            || !in_array('context.actor_events.resurrected.v1', $event['capabilities'] ?? [], true)) {
            throw new DomainException('actor_resurrections_capability_required');
        }
        foreach ($event['payload']['actor_events']['events'] as $record) {
            $form = strtoupper($record['actor']['form_id']);
            if ($record['kind'] !== 'resurrected' || $form === '0X00000014' || str_starts_with($form, '0XFF')) {
                throw new DomainException('invalid_actor_resurrection');
            }
        }
    }

    // The exact actor resolved in this scene must still be alive.
    public static function requireLivingActor(array $state): void {
        if (($state['alive'] ?? false) !== true || ($state['life_state'] ?? '') !== 'alive') {
            throw new DomainException('invalid_actor_resurrection');
        }
    }
}

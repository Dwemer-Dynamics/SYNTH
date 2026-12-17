<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Closure;
use DomainException;
use Synth\Core\DbManager\Dao\DirectorSceneDao;

final class DirectorSceneRecord
{
    // Only the trusted scene manager supplies the reducer. It must not deliver or retain mutable state.
    public static function transition(object $db, array $owner, string $scene, Closure $advance): ?array
    {
        foreach (['session_id', 'request_id', 'turn_id', 'playthrough_id', 'spectator_epoch'] as $field) {
            if (!is_string($owner[$field] ?? null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $owner[$field])) {
                throw new DomainException('director_identity');
            }
        }
        if (count($owner) !== 12 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $scene)
            || ($owner['mode'] ?? null) !== 'DIRECTOR' || ($owner['spectator_enabled'] ?? null) !== true
            || !in_array($owner['runtime_variant'] ?? null, ['flat', 'vr'], true)
            || !is_int($owner['generation'] ?? null) || $owner['generation'] < 1
            || !is_int($owner['context_sequence'] ?? null) || $owner['context_sequence'] < 1
            || !is_string($owner['request_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $owner['request_sha256'])
            || !is_string($owner['spectator_revision'] ?? null)
            || !preg_match('/^(?:[1-9][0-9]{0,17})?[13579]$/D', $owner['spectator_revision'])) {
            throw new DomainException('director_owner');
        }
        ksort($owner);

        return DirectorSceneDao::current($db)->transition($db, $owner, $scene, $advance);
    }
}

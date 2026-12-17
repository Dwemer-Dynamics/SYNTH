<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Closure;
use Doctrine\ORM\EntityManager;
use DomainException;
use Synth\Core\DbManager\Dao\DirectorSceneDao;

final class DirectorSceneRecord
{
    // Keep the admission lock on its own connection until recognition and recording finish.
    public static function withDedicatedSession(Closure $work): ?string
    {
        return DirectorSceneDao::withDedicatedSession($work);
    }

    public static function requireIdle(EntityManager $em): void
    {
        DirectorSceneDao::using($em)->requireIdle();
    }

    public static function withAudioOwner(EntityManager $em, string $session, string $request, Closure $work): ?array
    {
        return DirectorSceneDao::using($em)->withAudioOwner($session, $request, $work);
    }

    // Null refuses, false reserves new work and true permits only a journal replay.
    public static function claim(EntityManager $em, array $owner, string $type, string $canonical,
        string $verifier, string $policy, ?string $text,
        bool $trial, ?string $attempt): ?bool
    {
        return DirectorSceneDao::using($em)->claim($owner, $type, $canonical, $verifier, $policy, $text, $trial, $attempt);
    }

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

        if ($db instanceof EntityManager) {
            return DirectorSceneDao::using($db)->transition($db->getConnection(), $owner, $scene, $advance);
        }
        return DirectorSceneDao::current($db)->transition($db, $owner, $scene, $advance);
    }
}

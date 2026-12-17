<?php

// The global Spectator policy as managers see it: per-runtime negotiation (dialogue.spectator.v1) and line admission.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\SpectatorPolicyDao;

final class SpectatorPolicy
{
    /** @return array{policy:array{epoch:string,revision:string,enabled:bool},binding:string}|null */
    public static function grant(object $db, string $session, int $generation): ?array
    {
        return SpectatorPolicyDao::current($db)->grant($session, $generation);
    }

    /** @return array{policy:array{epoch:string,revision:string,enabled:bool},applied_revision:?string} */
    public static function sync(object $db, string $session, int $generation, #[\SensitiveParameter] string $binding,
        string $epoch, ?string $applied): array
    {
        return SpectatorPolicyDao::current($db)->syncOwner($session, $generation, $binding, $epoch, $applied);
    }

    // Read the bound session manifest without acknowledging a new Spectator policy revision.
    public static function directorManifest(\Doctrine\ORM\EntityManager $em, array $probe,
        #[\SensitiveParameter] string $binding): ?array
    {
        return SpectatorPolicyDao::using($em)->directorManifest($probe, $binding);
    }

    public static function boundAdmission(object $db, array $event): ?string
    {
        return SpectatorPolicyDao::current($db)
            ->boundAdmission($event['session_id'], $event['request_id'], intval($event['generation']));
    }
}

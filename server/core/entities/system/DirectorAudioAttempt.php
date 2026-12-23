<?php

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Doctrine\ORM\EntityManagerInterface;
use Synth\Core\DbManager\Dao\DirectorAudioAttemptDao;
use Synth\Core\Entities\Base\AbstractDirectorAudioAttempt;

final class DirectorAudioAttempt extends AbstractDirectorAudioAttempt
{
    use CopiesMappedEntity;

    public static function fromMapped(AbstractDirectorAudioAttempt $mapped): self
    {
        return self::copyOf($mapped);
    }

    public static function audioPending(EntityManagerInterface $em, array $event, string $digest,
        string $epoch, string $revision, string $verifier): bool
    {
        return DirectorAudioAttemptDao::using($em)->audioPending($event, $digest, $epoch, $revision, $verifier);
    }

    // The trusted admission owner holds the session lock and owns the transaction and trial savepoint.
    public static function reserve(EntityManagerInterface $em, string $session, string $request,
        string $digest, string $attempt): bool
    {
        return DirectorAudioAttemptDao::using($em)->reserve($session, $request, $digest, $attempt);
    }

    // Mark success in the same transaction as the real journal. The caller still owns COMMIT.
    public static function markCommitted(EntityManagerInterface $em, string $session, string $request,
        string $digest, string $attempt): bool
    {
        return DirectorAudioAttemptDao::using($em)->markCommitted($session, $request, $digest, $attempt);
    }
}

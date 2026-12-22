<?php

// One row of core_character_generate_job as pages and managers see it, copied out of the mapped row so changing it never touches
// the database, and the statements the Create Character draft queue runs.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\CharacterGenerateJobDao;
use Synth\Core\Entities\Base\AbstractCharacterGenerateJob;

/** One row of core_character_generate_job. */
final class CharacterGenerateJob extends AbstractCharacterGenerateJob
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractCharacterGenerateJob $mapped): self
    {
        return self::copyOf($mapped);
    }

    public static function enqueue(string $jobId, string $playthroughId, string $sessionId, string $requestJson): void
    {
        CharacterGenerateJobDao::current()->enqueue($jobId, $playthroughId, $sessionId, $requestJson);
    }

    public static function pendingCount(): int
    {
        return CharacterGenerateJobDao::current()->pendingCount();
    }

    /** @return array{job_id: string, request: string}|null */
    public static function claim(): ?array
    {
        return CharacterGenerateJobDao::current()->claim();
    }

    public static function requeue(string $jobId): void
    {
        CharacterGenerateJobDao::current()->requeue($jobId);
    }

    public static function finish(string $jobId, ?string $resultJson, ?string $error): void
    {
        CharacterGenerateJobDao::current()->finish($jobId, $resultJson, $error);
    }

    /** @return array{state: string, result: ?string, error: ?string, age: int}|null */
    public static function status(string $jobId, string $playthroughId, string $sessionId): ?array
    {
        return CharacterGenerateJobDao::current()->status($jobId, $playthroughId, $sessionId);
    }
}

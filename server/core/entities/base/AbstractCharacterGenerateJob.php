<?php

// The mapped row of public.core_character_generate_job. Read-only mapping: reads go through CharacterGenerateJobDao; writes stay in
// the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_character_generate_job', schema: 'public')]
class AbstractCharacterGenerateJob
{
    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'error', type: 'text', nullable: true)]
    protected ?string $error = null;

    #[ORM\Id]
    #[ORM\Column(name: 'job_id', type: 'guid')]
    protected string $jobId;

    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Column(name: 'request', type: 'json', options: ['jsonb' => true])]
    protected mixed $request = null;

    #[ORM\Column(name: 'result', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected mixed $result = null;

    #[ORM\Column(name: 'session_id', type: 'text')]
    protected string $sessionId;

    #[ORM\Column(name: 'state', type: 'text')]
    protected string $state;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'created_at' => $this->createdAt,
            'error' => $this->error,
            'job_id' => $this->jobId,
            'playthrough_id' => $this->playthroughId,
            'request' => $this->request,
            'result' => $this->result,
            'session_id' => $this->sessionId,
            'state' => $this->state,
            'updated_at' => $this->updatedAt,
        ];
    }
}

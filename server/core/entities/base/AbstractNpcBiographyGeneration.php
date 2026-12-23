<?php

// The mapped row of public.core_npc_biography_generation: the automatic first-biography attempts of one NPC. Read-only
// mapping: NpcBiographyGenerationDao writes it with parameterized statements, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_biography_generation', schema: 'public')]
class AbstractNpcBiographyGeneration
{
    #[ORM\Id]
    #[ORM\Column(name: 'npc_id', type: 'integer')]
    protected int $npcId;

    #[ORM\Column(type: 'integer')]
    protected int $failures = 0;

    #[ORM\Column(name: 'last_attempt_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(name: 'next_attempt_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $nextAttemptAt = null;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    protected ?string $lastError = null;

    #[ORM\Column(name: 'generated_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $generatedAt = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'npc_id' => $this->npcId,
            'failures' => $this->failures,
            'last_attempt_at' => $this->lastAttemptAt,
            'next_attempt_at' => $this->nextAttemptAt,
            'last_error' => $this->lastError,
            'generated_at' => $this->generatedAt,
        ];
    }
}

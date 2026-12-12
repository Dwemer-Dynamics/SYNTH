<?php

// The mapped row of public.core_npc_profile_revision. Read-only mapping: reads and writes go through NpcProfileRevisionDao,
// so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_npc_profile_revision', schema: 'public')]
class AbstractNpcProfileRevision
{
    #[ORM\Column(name: 'after_profile', type: 'json', options: ['jsonb' => true])]
    protected mixed $afterProfile = null;

    #[ORM\Column(name: 'before_profile', type: 'json', options: ['jsonb' => true])]
    protected mixed $beforeProfile = null;

    #[ORM\Column(name: 'changed_fields', type: 'json', options: ['jsonb' => true])]
    protected mixed $changedFields = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'npc_id', type: 'integer')]
    protected int $npcId;

    #[ORM\Id]
    #[ORM\Column(name: 'revision_id', type: 'bigint')]
    protected int|string $revisionId;

    #[ORM\Column(type: 'text')]
    protected string $source;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'after_profile' => $this->afterProfile,
            'before_profile' => $this->beforeProfile,
            'changed_fields' => $this->changedFields,
            'created_at' => $this->createdAt,
            'npc_id' => $this->npcId,
            'revision_id' => $this->revisionId,
            'source' => $this->source,
        ];
    }
}

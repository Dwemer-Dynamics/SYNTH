<?php

// The mapped row of public.core_worldknowledge_gameplay_state. Read-only mapping: reads go through
// WorldKnowledgeGameplayStateDao; writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_gameplay_state', schema: 'public')]
class AbstractWorldknowledgeGameplayState
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Column(name: 'last_event_id', type: 'bigint')]
    protected int|string $lastEventId = 0;

    #[ORM\Column(name: 'last_milestone_id', type: 'bigint')]
    protected int|string $lastMilestoneId = 0;

    #[ORM\Column(name: 'last_relationship_change_id', type: 'bigint')]
    protected int|string $lastRelationshipChangeId = 0;

    #[ORM\Column(name: 'last_bgl_encounter_id', type: 'bigint')]
    protected int|string $lastBglEncounterId = 0;

    #[ORM\Column(name: 'last_bgl_letter_id', type: 'bigint')]
    protected int|string $lastBglLetterId = 0;

    /** @var list<int> */
    #[ORM\Column(name: 'last_party', type: 'json', options: ['jsonb' => true, 'default' => '[]'])]
    protected array $lastParty = [];

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'playthrough_id' => $this->playthroughId,
            'last_event_id' => $this->lastEventId,
            'last_milestone_id' => $this->lastMilestoneId,
            'last_relationship_change_id' => $this->lastRelationshipChangeId,
            'last_bgl_encounter_id' => $this->lastBglEncounterId,
            'last_bgl_letter_id' => $this->lastBglLetterId,
            'last_party' => $this->lastParty,
            'updated_at' => $this->updatedAt,
        ];
    }
}

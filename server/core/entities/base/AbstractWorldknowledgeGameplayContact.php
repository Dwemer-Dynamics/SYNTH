<?php

// The mapped row of public.core_worldknowledge_gameplay_contact. Read-only mapping: reads go through
// WorldKnowledgeGameplayContactDao; writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_gameplay_contact', schema: 'public')]
class AbstractWorldknowledgeGameplayContact
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Id]
    #[ORM\Column(name: 'a_character_id', type: 'integer')]
    protected int $aCharacterId;

    #[ORM\Id]
    #[ORM\Column(name: 'b_character_id', type: 'integer')]
    protected int $bCharacterId;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Id]
    #[ORM\Column(name: 'game_day', type: 'bigint')]
    protected int|string $gameDay;

    #[ORM\Column(name: 'source_event_id', type: 'bigint')]
    protected int|string $sourceEventId;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'playthrough_id' => $this->playthroughId,
            'a_character_id' => $this->aCharacterId,
            'b_character_id' => $this->bCharacterId,
            'kind' => $this->kind,
            'game_day' => $this->gameDay,
            'source_event_id' => $this->sourceEventId,
        ];
    }
}

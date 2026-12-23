<?php

// The mapped row of public.core_character_creation. Read-only mapping: reads go through CharacterCreationDao; writes stay in the
// statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_character_creation', schema: 'public')]
class AbstractCharacterCreation
{
    #[ORM\Column(name: 'bound_rid', type: 'text', nullable: true)]
    protected ?string $boundRid = null;

    #[ORM\Column(name: 'bound_session', type: 'text', nullable: true)]
    protected ?string $boundSession = null;

    #[ORM\Id]
    #[ORM\Column(name: 'character_id', type: 'integer')]
    protected int $characterId;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'creation_key', type: 'guid', nullable: true)]
    protected ?string $creationKey = null;

    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Column(name: 'recipe', type: 'json', options: ['jsonb' => true])]
    protected mixed $recipe = null;

    #[ORM\Column(name: 'requested_session', type: 'text', nullable: true)]
    protected ?string $requestedSession = null;

    #[ORM\Column(name: 'revision', type: 'integer')]
    protected int $revision;

    #[ORM\Column(name: 'spawn_name', type: 'text', nullable: true)]
    protected ?string $spawnName = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'bound_rid' => $this->boundRid,
            'bound_session' => $this->boundSession,
            'character_id' => $this->characterId,
            'created_at' => $this->createdAt,
            'creation_key' => $this->creationKey,
            'playthrough_id' => $this->playthroughId,
            'recipe' => $this->recipe,
            'requested_session' => $this->requestedSession,
            'revision' => $this->revision,
            'spawn_name' => $this->spawnName,
        ];
    }
}

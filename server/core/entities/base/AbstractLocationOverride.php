<?php

// The mapped row of public.core_location_override: the shown name, description and Hidden flag the player set for one game
// location. Read-only mapping: LocationOverrideDao writes it with parameterized statements, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_location_override', schema: 'public')]
class AbstractLocationOverride
{
    #[ORM\Id]
    #[ORM\Column(name: 'location_id', type: 'bigint')]
    protected int $locationId;

    #[ORM\Column(name: 'shown_name', type: 'string', length: 80, nullable: true)]
    protected ?string $shownName = null;

    #[ORM\Column(type: 'string', length: 1000, nullable: true)]
    protected ?string $description = null;

    #[ORM\Column(type: 'boolean')]
    protected bool $hidden = false;

    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'location_id' => $this->locationId,
            'shown_name' => $this->shownName,
            'description' => $this->description,
            'hidden' => $this->hidden,
            'revision' => $this->revision,
            'updated_at' => $this->updatedAt,
        ];
    }
}

<?php

// The mapped row of public.core_vision_look: the PipVision look of one place (shared by every playthrough) or one NPC (in one
// playthrough). Read-only mapping: VisionLookDao writes it with parameterized statements, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_vision_look', schema: 'public')]
class AbstractVisionLook
{
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(name: 'subject_kind', type: 'text')]
    protected string $subjectKind;

    #[ORM\Column(name: 'subject_key', type: 'text')]
    protected string $subjectKey;

    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId = '';

    #[ORM\Column(name: 'subject_name', type: 'text')]
    protected string $subjectName;

    #[ORM\Column(type: 'text')]
    protected string $description = '';

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $authored = null;

    #[ORM\Column(type: 'boolean')]
    protected bool $locked = false;

    #[ORM\Column(type: 'text')]
    protected string $worn = '';

    #[ORM\Column(name: 'source_capture_id', type: 'bigint', nullable: true)]
    protected int|string|null $sourceCaptureId = null;

    #[ORM\Column(name: 'described_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $describedAt = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'subject_kind' => $this->subjectKind,
            'subject_key' => $this->subjectKey,
            'playthrough_id' => $this->playthroughId,
            'subject_name' => $this->subjectName,
            'description' => $this->description,
            'authored' => $this->authored,
            'locked' => $this->locked,
            'worn' => $this->worn,
            'source_capture_id' => $this->sourceCaptureId,
            'described_at' => $this->describedAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

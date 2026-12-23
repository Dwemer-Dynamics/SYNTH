<?php

// The mapped row of public.core_worldknowledge_reader_tags. Read-only mapping: reads go through
// WorldKnowledgeReaderTagsDao; writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_reader_tags', schema: 'public')]
class AbstractWorldknowledgeReaderTags
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text')]
    protected string $tags;

    #[ORM\Column(name: 'catalog_version', type: 'text')]
    protected string $catalogVersion;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    public function getTopic(): string
    {
        return $this->topic;
    }

    public function getTags(): string
    {
        return $this->tags;
    }

    public function getCatalogVersion(): string
    {
        return $this->catalogVersion;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'topic' => $this->topic,
            'tags' => $this->tags,
            'catalog_version' => $this->catalogVersion,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

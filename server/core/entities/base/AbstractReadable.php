<?php

// The mapped row of public.core_readable: one text the player read (a note, magazine, terminal entry or mod book), stored once
// and shared by every playthrough. Read-only mapping: ReadableDao writes it with parameterized statements, so Doctrine never
// flushes it. source "game" is a plugin's record (source_key "<plugin>:<local id>", plus "#<title>" for a terminal entry);
// "dynamic" is reserved for text written outside the game and nothing writes it yet.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_readable', schema: 'public')]
class AbstractReadable
{
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(name: 'source_key', type: 'text')]
    protected string $sourceKey;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $plugin = null;

    #[ORM\Column(name: 'base_id', type: 'text', nullable: true)]
    protected ?string $baseId = null;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'text')]
    protected string $title;

    #[ORM\Column(type: 'text')]
    protected string $content;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $metadata = [];

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => (int) $this->id,
            'source' => $this->source,
            'source_key' => $this->sourceKey,
            'plugin' => $this->plugin,
            'base_id' => $this->baseId,
            'kind' => $this->kind,
            'title' => $this->title,
            'content' => $this->content,
            'metadata' => $this->metadata,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

<?php

// The mapped row of public.core_worldknowledge_custom. Read-only mapping: reads go through WorldKnowledgeCustomDao;
// writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_custom', schema: 'public')]
class AbstractWorldknowledgeCustom
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(name: 'basic_text', type: 'text', nullable: true)]
    protected ?string $basicText = null;

    #[ORM\Column(name: 'basic_tags', type: 'text', nullable: true)]
    protected ?string $basicTags = null;

    #[ORM\Column(name: 'advanced_text', type: 'text', nullable: true)]
    protected ?string $advancedText = null;

    #[ORM\Column(name: 'advanced_tags', type: 'text', nullable: true)]
    protected ?string $advancedTags = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $aliases = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $tags = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $category = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $provenance = [];

    #[ORM\Column(name: 'plugin_id', type: 'text', nullable: true)]
    protected ?string $pluginId = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    public function getTopic(): string
    {
        return $this->topic;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getBasicText(): ?string
    {
        return $this->basicText;
    }

    public function getBasicTags(): ?string
    {
        return $this->basicTags;
    }

    public function getAdvancedText(): ?string
    {
        return $this->advancedText;
    }

    public function getAdvancedTags(): ?string
    {
        return $this->advancedTags;
    }

    public function getAliases(): ?string
    {
        return $this->aliases;
    }

    public function getTags(): ?string
    {
        return $this->tags;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    /** @return array<string, mixed> */
    public function getProvenance(): array
    {
        return $this->provenance;
    }

    public function getPluginId(): ?string
    {
        return $this->pluginId;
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
            'kind' => $this->kind,
            'source' => $this->source,
            'basic_text' => $this->basicText,
            'basic_tags' => $this->basicTags,
            'advanced_text' => $this->advancedText,
            'advanced_tags' => $this->advancedTags,
            'aliases' => $this->aliases,
            'tags' => $this->tags,
            'category' => $this->category,
            'provenance' => $this->provenance,
            'plugin_id' => $this->pluginId,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

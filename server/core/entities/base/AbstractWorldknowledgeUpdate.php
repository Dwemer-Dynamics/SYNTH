<?php

// The mapped row of public.core_worldknowledge_update. Read-only mapping: reads go through WorldKnowledgeUpdateDao;
// writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_update', schema: 'public')]
class AbstractWorldknowledgeUpdate
{
    #[ORM\Id]
    #[ORM\Column(name: 'update_id', type: 'bigint')]
    protected int|string $updateId;

    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Column(name: 'milestone_id', type: 'bigint', nullable: true)]
    protected int|string|null $milestoneId = null;

    #[ORM\Column(type: 'bigint')]
    protected int|string $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int|string $gametm = 0;

    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(name: 'basic_text', type: 'text', nullable: true)]
    protected ?string $basicText = null;

    #[ORM\Column(name: 'basic_tags', type: 'text', nullable: true)]
    protected ?string $basicTags = null;

    #[ORM\Column(name: 'advanced_text', type: 'text', nullable: true)]
    protected ?string $advancedText = null;

    #[ORM\Column(name: 'advanced_tags', type: 'text', nullable: true)]
    protected ?string $advancedTags = null;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(name: 'rule_id', type: 'text', nullable: true)]
    protected ?string $ruleId = null;

    #[ORM\Column(name: 'append_index', type: 'smallint')]
    protected int $appendIndex = 0;

    #[ORM\Column(type: 'text')]
    protected string $status = 'active';

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $provenance = [];

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'gameplay_kind', type: 'text', nullable: true)]
    protected ?string $gameplayKind = null;

    #[ORM\Column(name: 'audience_tags', type: 'text', nullable: true)]
    protected ?string $audienceTags = null;

    #[ORM\Column(name: 'parent_update_id', type: 'bigint', nullable: true)]
    protected int|string|null $parentUpdateId = null;

    #[ORM\Column(name: 'source_event_id', type: 'bigint', nullable: true)]
    protected int|string|null $sourceEventId = null;

    #[ORM\Column(name: 'expires_gamets', type: 'bigint', nullable: true)]
    protected int|string|null $expiresGamets = null;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'update_id' => $this->updateId,
            'playthrough_id' => $this->playthroughId,
            'milestone_id' => $this->milestoneId,
            'gamets' => $this->gamets,
            'gametm' => $this->gametm,
            'topic' => $this->topic,
            'basic_text' => $this->basicText,
            'basic_tags' => $this->basicTags,
            'advanced_text' => $this->advancedText,
            'advanced_tags' => $this->advancedTags,
            'source' => $this->source,
            'rule_id' => $this->ruleId,
            'append_index' => $this->appendIndex,
            'status' => $this->status,
            'provenance' => $this->provenance,
            'created_at' => $this->createdAt,
            'gameplay_kind' => $this->gameplayKind,
            'audience_tags' => $this->audienceTags,
            'parent_update_id' => $this->parentUpdateId,
            'source_event_id' => $this->sourceEventId,
            'expires_gamets' => $this->expiresGamets,
        ];
    }
}

<?php

// The mapped row of public.core_worldknowledge_update_rule. Read-only mapping: reads go through
// WorldKnowledgeUpdateRuleDao; writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_update_rule', schema: 'public')]
class AbstractWorldknowledgeUpdateRule
{
    #[ORM\Id]
    #[ORM\Column(name: 'rule_id', type: 'text')]
    protected string $ruleId;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $rule = [];

    #[ORM\Column(type: 'text')]
    protected string $status = 'active';

    #[ORM\Column(type: 'text')]
    protected string $origin = 'manual';

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'rule' => $this->rule,
            'status' => $this->status,
            'origin' => $this->origin,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

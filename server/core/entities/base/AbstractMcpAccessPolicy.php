<?php

// The mapped row of public.core_mcp_access_policy. Read-only mapping: reads and the one write go through McpAccessPolicyDao,
// so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_mcp_access_policy', schema: 'public')]
class AbstractMcpAccessPolicy
{
    #[ORM\Column(name: 'access_mode', type: 'text')]
    protected string $accessMode;

    #[ORM\Id]
    #[ORM\Column(name: 'policy_id', type: 'smallint')]
    protected int $policyId;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}

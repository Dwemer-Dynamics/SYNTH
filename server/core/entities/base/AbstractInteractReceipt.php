<?php

// Read-only Doctrine mapping for public.core_interact_receipt. Writes stay in InteractRunDao.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_receipt', schema: 'public')]
class AbstractInteractReceipt
{
    #[ORM\Id]
    #[ORM\Column(name: 'run_id', type: 'guid')]
    protected string $runId;

    /** @var list<array<string, mixed>> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $steps = [];

    #[ORM\Column(type: 'text')]
    protected string $narration;

    #[ORM\Column(name: 'recorded_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $recordedAt;
}

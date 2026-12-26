<?php

// Read-only Doctrine mapping for public.core_interact_run. Writes stay in InteractRunDao.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_run', schema: 'public')]
class AbstractInteractRun
{
    #[ORM\Id]
    #[ORM\Column(name: 'run_id', type: 'guid')]
    protected string $runId;

    #[ORM\Column(name: 'request_id', type: 'guid')]
    protected string $requestId;

    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    #[ORM\Column(name: 'session_id', type: 'text')]
    protected string $sessionId;

    #[ORM\Column(name: 'composition_id', type: 'text')]
    protected string $compositionId;

    #[ORM\Column(name: 'composition_rev', type: 'integer')]
    protected int $compositionRev;

    #[ORM\Column(name: 'target_rid', type: 'string', length: 8, options: ['fixed' => true])]
    protected string $targetRid;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $plan = [];

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expires_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $expiresAt;
}

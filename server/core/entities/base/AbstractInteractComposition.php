<?php

// Map the changes to the stock Interact recipes for read-only access. NULL overrides mean the stock recipe at a new revision.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_interact_composition', schema: 'public')]
class AbstractInteractComposition {
    #[ORM\Id]
    #[ORM\Column(name: 'composition_id', type: 'text')]
    protected string $compositionId;

    #[ORM\Column(type: 'bigint')]
    protected int $revision;

    #[ORM\Column(name: 'based_on_code_rev', type: 'integer')]
    protected int $basedOnCodeRev;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $overrides = null;

    #[ORM\Column(name: 'updated_at', type: 'datetimetz_immutable')]
    protected DateTimeImmutable $updatedAt;
}

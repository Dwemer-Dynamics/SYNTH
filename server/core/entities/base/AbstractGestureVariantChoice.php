<?php

// Map the owner's gesture switches for read-only access.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_gesture_variant_choice', schema: 'public')]
class AbstractGestureVariantChoice {
    #[ORM\Id]
    #[ORM\Column(name: 'donor_identity', type: 'text')]
    protected string $donorIdentity;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled;

    #[ORM\Column(name: 'updated_at', type: 'datetimetz_immutable')]
    protected \DateTimeImmutable $updatedAt;
}

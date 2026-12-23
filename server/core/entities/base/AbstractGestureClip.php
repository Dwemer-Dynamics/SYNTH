<?php

// Map the imported gestures for read-only access.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_gesture_clip', schema: 'public')]
class AbstractGestureClip {
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $id;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(type: 'text')]
    protected string $category;

    #[ORM\Column(type: 'text')]
    protected string $mod;

    #[ORM\Column(type: 'text')]
    protected string $animation;

    #[ORM\Column(type: 'text')]
    protected string $gender;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled;
}

<?php

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_chat_mode', schema: 'public')]
class AbstractChatMode
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    protected int $id;

    #[ORM\Column(name: 'mode_key', type: 'text')]
    protected string $modeKey;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId;

    #[ORM\Column(type: 'integer')]
    protected int $position;

    #[ORM\Column(type: 'text')]
    protected string $icon;

    #[ORM\Column(type: 'text')]
    protected string $color;

    #[ORM\Column(name: 'in_rotation', type: 'boolean')]
    protected bool $inRotation;
}

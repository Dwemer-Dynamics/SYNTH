<?php

// Map saved faction edits by plugin and local FormID for read-only access.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_faction_override', schema: 'public')]
class AbstractFactionOverride {
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(name: 'local_formid', type: 'text')]
    protected string $localFormid;

    #[ORM\Column(name: 'custom_name', type: 'string', nullable: true, length: 128)]
    protected ?string $customName = null;

    #[ORM\Column(name: 'custom_description', type: 'string', nullable: true, length: 480)]
    protected ?string $customDescription = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $visibility = null;

    #[ORM\Column(type: 'bigint')]
    protected int|string $revision;
}

<?php

/** Map the Studio library for read-only Doctrine queries. */

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

// Studio reads scalar rows. Only the DAO's conditional statements write revisions.
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_tts_filler', schema: 'public')]
class AbstractTtsFiller {
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    protected int $id;

    #[ORM\Column(type: 'text')]
    protected string $line;

    #[ORM\Column(type: 'boolean')]
    protected bool $shipped;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled;

    #[ORM\Column(type: 'integer')]
    protected int $revision;
}

<?php

// Map each distinct alias under its full migration 53 key.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_faction_export', schema: 'public')]
class AbstractFactionExport {
    #[ORM\Id]
    #[ORM\Column(name: 'init_sha256', type: 'text')]
    protected string $initSha256;

    #[ORM\Id]
    #[ORM\Column(name: 'plugin', type: 'text')]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(name: 'local_formid', type: 'text')]
    protected string $localFormid;

    #[ORM\Id]
    #[ORM\Column(name: 'game_name', type: 'text')]
    protected string $gameName;

    #[ORM\Id]
    #[ORM\Column(name: 'editor_id', type: 'text')]
    protected string $editorId;
}

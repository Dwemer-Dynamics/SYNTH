<?php

// Doctrine joins composite identifiers with spaces, which are valid in plugin and game names.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_faction_export', schema: 'public')]
class AbstractFactionExport {
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int $id;

    #[ORM\Column(name: 'init_sha256', type: 'text')]
    protected string $initSha256;

    #[ORM\Column(name: 'plugin', type: 'text')]
    protected string $plugin;

    #[ORM\Column(name: 'local_formid', type: 'text')]
    protected string $localFormid;

    #[ORM\Column(name: 'game_name', type: 'text')]
    protected string $gameName;

    #[ORM\Column(name: 'editor_id', type: 'text')]
    protected string $editorId;
}

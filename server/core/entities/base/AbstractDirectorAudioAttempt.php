<?php

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_director_audio_attempt', schema: 'public')]
class AbstractDirectorAudioAttempt
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $session_id;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $request_id;

    #[ORM\Column(type: 'text')]
    protected string $request_sha256;

    #[ORM\Column(type: 'text')]
    protected string $attempt_id;

    #[ORM\Column(type: 'text')]
    protected string $state;
}

<?php

// The mapped row of public.core_item_description_request: one item the game reported without a description, waiting for
// or past its automatic description. Read-only mapping: ItemDescriptionRequestDao writes it with parameterized statements,
// so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_item_description_request', schema: 'public')]
class AbstractItemDescriptionRequest
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 128)]
    protected string $baseid;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(name: 'form_type', type: 'text')]
    protected string $formType;

    #[ORM\Column(name: 'game_data', type: 'json', options: ['jsonb' => true])]
    protected array $gameData = [];

    #[ORM\Column(type: 'text')]
    protected string $state = 'queued';

    #[ORM\Column(type: 'integer')]
    protected int $attempts = 0;

    #[ORM\Column(name: 'requested_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $requestedAt;

    #[ORM\Column(name: 'attempted_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $attemptedAt = null;

    #[ORM\Column(name: 'retry_after', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $retryAfter = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plugin' => $this->plugin,
            'baseid' => $this->baseid,
            'name' => $this->name,
            'form_type' => $this->formType,
            'game_data' => $this->gameData,
            'state' => $this->state,
            'attempts' => $this->attempts,
            'requested_at' => $this->requestedAt,
            'attempted_at' => $this->attemptedAt,
            'retry_after' => $this->retryAfter,
        ];
    }
}

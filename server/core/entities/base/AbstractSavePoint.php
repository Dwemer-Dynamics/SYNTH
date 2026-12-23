<?php

// The mapped row of public.core_save_point: a moment at which the player saved. Read-only mapping: SavePointRecordDao writes
// it with a parameterized statement, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_save_point', schema: 'public')]
class AbstractSavePoint
{
    #[ORM\Id]
    #[ORM\Column(name: 'playthrough_id', type: 'text')]
    protected string $playthroughId;

    /** Game ticks, 10,000,000 to a day. */
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'session_id', type: 'text')]
    protected string $sessionId;

    #[ORM\Column(type: 'bigint')]
    protected int $generation;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'playthrough_id' => $this->playthroughId,
            'gamets' => $this->gamets,
            'created_at' => $this->createdAt,
            'session_id' => $this->sessionId,
            'generation' => $this->generation,
        ];
    }
}

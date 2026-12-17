<?php

// The mapped row of public.core_event_removal. Read-only mapping: reads and writes go through EventRemovalDao, so Doctrine
// never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_event_removal', schema: 'public')]
class AbstractEventRemoval
{
    #[ORM\Column(type: 'text')]
    protected string $channel;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'event_count', type: 'integer')]
    protected int $eventCount;

    #[ORM\Column(name: 'event_rows', type: 'json', options: ['jsonb' => true])]
    protected array $eventRows;

    // Private restore material. Never include the paired payload in toArray().
    #[ORM\Column(name: 'game_archive', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $gameArchive = null;

    #[ORM\Column(name: 'invalidated_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $invalidatedAt = null;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(name: 'remote_addr', type: 'text', nullable: true)]
    protected ?string $remoteAddr = null;

    #[ORM\Column(name: 'restored_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $restoredAt = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel,
            'created_at' => $this->createdAt,
            'event_count' => $this->eventCount,
            'event_rows' => $this->eventRows,
            'id' => $this->id,
            'remote_addr' => $this->remoteAddr,
            'restored_at' => $this->restoredAt,
        ];
    }
}

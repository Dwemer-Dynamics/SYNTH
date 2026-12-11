<?php

// The mapped row of public.core_reply_rating. Read-only mapping: reads and writes go through ReplyRatingDao, so Doctrine
// never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_reply_rating', schema: 'public')]
class AbstractReplyRating
{
    #[ORM\Id]
    #[ORM\Column(name: 'log_rowid', type: 'bigint')]
    protected int|string $logRowid;

    #[ORM\Column(type: 'text')]
    protected string $note = '';

    #[ORM\Column(type: 'smallint')]
    protected int $score;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'log_rowid' => $this->logRowid,
            'note' => $this->note,
            'score' => $this->score,
            'updated_at' => $this->updatedAt,
        ];
    }
}

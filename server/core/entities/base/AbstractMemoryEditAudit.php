<?php

// The mapped row of public.core_memory_edit_audit. Read-only mapping: reads go through MemoryEditAuditDao; writes stay in the
// statements that own them, so Doctrine never flushes it.
// Not mapped (DAO-only or unsupported types): target_ids.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_memory_edit_audit', schema: 'public')]
class AbstractMemoryEditAudit
{
    #[ORM\Column(type: 'text')]
    protected string $action;

    #[ORM\Column(name: 'after_state', type: 'json', options: ['jsonb' => true])]
    protected array $afterState;

    #[ORM\Column(name: 'before_state', type: 'json', options: ['jsonb' => true])]
    protected array $beforeState;

    #[ORM\Column(type: 'text')]
    protected string $channel;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(name: 'remote_addr', type: 'text', nullable: true)]
    protected ?string $remoteAddr = null;

    #[ORM\Column(type: 'text')]
    protected string $store;

    #[ORM\Column(name: 'undo_of', type: 'bigint', nullable: true)]
    protected int|string|null $undoOf = null;

    #[ORM\Column(name: 'undone_by', type: 'bigint', nullable: true)]
    protected int|string|null $undoneBy = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'action' => $this->action,
            'after_state' => $this->afterState,
            'before_state' => $this->beforeState,
            'channel' => $this->channel,
            'created_at' => $this->createdAt,
            'id' => $this->id,
            'remote_addr' => $this->remoteAddr,
            'store' => $this->store,
            'undo_of' => $this->undoOf,
            'undone_by' => $this->undoneBy,
        ];
    }
}

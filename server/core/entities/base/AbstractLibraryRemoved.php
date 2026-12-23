<?php

// The mapped row of public.core_library_removed: one biography or description the owner deleted, kept whole so Restore can
// put it back. Read-only mapping: LibraryRemovedDao writes it with parameterized statements, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_library_removed', schema: 'public')]
class AbstractLibraryRemoved
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $library;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $plugin = '';

    #[ORM\Id]
    #[ORM\Column(name: 'entry_key', type: 'text')]
    protected string $entryKey;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $record = [];

    #[ORM\Column(name: 'removed_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $removedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'library' => $this->library,
            'plugin' => $this->plugin,
            'entry_key' => $this->entryKey,
            'record' => $this->record,
            'removed_at' => $this->removedAt,
        ];
    }
}

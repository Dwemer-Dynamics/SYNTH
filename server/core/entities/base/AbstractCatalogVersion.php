<?php

// The mapped row of public.core_catalog_version. Read-only mapping: reads go through CatalogVersionDao; writes stay in the
// statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_catalog_version', schema: 'public')]
class AbstractCatalogVersion
{
    #[ORM\Id]
    #[ORM\Column(name: 'catalog_key', type: 'text')]
    protected string $catalogKey;

    #[ORM\Column(type: 'bigint')]
    protected int|string $version;

    // Set only for shipped catalog packs (managers/CatalogSync); older catalogue keys leave it null.
    #[ORM\Column(name: 'content_sha256', type: 'text', nullable: true)]
    protected ?string $contentSha256 = null;

    #[ORM\Column(name: 'synced_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $syncedAt = null;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'catalog_key' => $this->catalogKey,
            'version' => $this->version,
            'content_sha256' => $this->contentSha256,
            'synced_at' => $this->syncedAt?->format(DATE_ATOM),
        ];
    }
}

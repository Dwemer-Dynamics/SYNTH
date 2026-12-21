<?php

// The mapped row of public.core_worldknowledge_catalog_state. Read-only mapping: reads go through
// WorldKnowledgeCatalogStateDao; writes stay in the statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_worldknowledge_catalog_state', schema: 'public')]
class AbstractWorldknowledgeCatalogState
{
    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    protected int $id = 1;

    #[ORM\Column(name: 'catalog_id', type: 'text', nullable: true)]
    protected ?string $catalogId = null;

    #[ORM\Column(name: 'catalog_version', type: 'text', nullable: true)]
    protected ?string $catalogVersion = null;

    #[ORM\Column(name: 'articles_sha256', type: 'string', length: 64, nullable: true)]
    protected ?string $articlesSha256 = null;

    #[ORM\Column(name: 'manifest_sha256', type: 'string', length: 64, nullable: true)]
    protected ?string $manifestSha256 = null;

    #[ORM\Column(name: 'row_count', type: 'integer', nullable: true)]
    protected ?int $rowCount = null;

    #[ORM\Column(name: 'imported_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $importedAt = null;

    /** @var array<string, array<string, mixed>> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $supplements = [];

    public function getId(): int
    {
        return $this->id;
    }

    public function getCatalogId(): ?string
    {
        return $this->catalogId;
    }

    public function getCatalogVersion(): ?string
    {
        return $this->catalogVersion;
    }

    public function getArticlesSha256(): ?string
    {
        return $this->articlesSha256;
    }

    public function getManifestSha256(): ?string
    {
        return $this->manifestSha256;
    }

    public function getRowCount(): ?int
    {
        return $this->rowCount;
    }

    public function getImportedAt(): ?DateTimeImmutable
    {
        return $this->importedAt;
    }

    /** @return array<string, array<string, mixed>> */
    public function getSupplements(): array
    {
        return $this->supplements;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'catalog_id' => $this->catalogId,
            'catalog_version' => $this->catalogVersion,
            'articles_sha256' => $this->articlesSha256,
            'manifest_sha256' => $this->manifestSha256,
            'row_count' => $this->rowCount,
            'imported_at' => $this->importedAt,
            'supplements' => $this->supplements,
        ];
    }
}

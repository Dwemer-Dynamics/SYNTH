<?php

// The mapped row of public.core_location_catalog_state: the last complete location export from the game (one row, id 1, absent
// until an export reached its final batch). Read-only mapping: LocationCatalogStateDao writes it with parameterized statements,
// so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_location_catalog_state', schema: 'public')]
class AbstractLocationCatalogState
{
    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    protected int $id = 1;

    #[ORM\Column(name: 'export_id', type: 'text', nullable: true)]
    protected ?string $exportId = null;

    #[ORM\Column(name: 'load_order_fingerprint', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    protected ?string $loadOrderFingerprint = null;

    #[ORM\Column(name: 'game_locations', type: 'integer')]
    protected int $gameLocations = 0;

    #[ORM\Column(name: 'last_full_export_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastFullExportAt = null;

    #[ORM\Column(name: 'sync_requested_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $syncRequestedAt = null;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'export_id' => $this->exportId,
            'load_order_fingerprint' => $this->loadOrderFingerprint,
            'game_locations' => $this->gameLocations,
            'last_full_export_at' => $this->lastFullExportAt,
            'sync_requested_at' => $this->syncRequestedAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}

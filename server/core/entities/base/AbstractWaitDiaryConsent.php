<?php

// The mapped row of public.core_wait_diary_consent. Read-only mapping: reads go through WaitDiaryConsentDao; writes stay in the
// statements that own them, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_wait_diary_consent', schema: 'public')]
class AbstractWaitDiaryConsent
{
    #[ORM\Column(name: 'connector_id', type: 'integer')]
    protected int $connectorId;

    #[ORM\Column(name: 'destination_digest', type: 'text')]
    protected string $destinationDigest;

    #[ORM\Column(name: 'granted_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $grantedAt;

    #[ORM\Column(name: 'granted_via', type: 'text')]
    protected string $grantedVia;

    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(name: 'npc_id', type: 'integer')]
    protected int $npcId;

    #[ORM\Column(type: 'text')]
    protected string $scope;

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'connector_id' => $this->connectorId,
            'destination_digest' => $this->destinationDigest,
            'granted_at' => $this->grantedAt,
            'granted_via' => $this->grantedVia,
            'id' => $this->id,
            'npc_id' => $this->npcId,
            'scope' => $this->scope,
        ];
    }
}

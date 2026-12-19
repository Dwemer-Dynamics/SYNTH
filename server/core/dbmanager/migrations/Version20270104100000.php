<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Public NPC profiles (managers/ContextManager/NearbyPublicProfiles): what everyone knows about an NPC and how it looks,
// written by an author in the NPC editor and shown to another NPC that answers the player nearby. Existing rows stay NULL,
// so nothing is shown until an author fills a field.
final class Version20270104100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the public summary and appearance to core_npc';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_npc
                ADD COLUMN IF NOT EXISTS public_summary VARCHAR(240) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS public_appearance VARCHAR(480) DEFAULT NULL
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

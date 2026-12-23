<?php

// Mark the NPC routines the player set, so NPC_ROUTINES_CHANGE_YOURS can protect them.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270124100200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the NPC routines the player set or edited';
    }

    /** Nullable: saved timelines from before the column restore without it. Existing routines count as the NPC's own. */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_npc_schedule ADD COLUMN IF NOT EXISTS authored boolean');
    }

    /** Routines keep their mark across a ledger rollback. */
    public function down(Schema $schema): void
    {
    }
}

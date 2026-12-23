<?php

// Keep what the newest picture of an NPC's own view showed, beside its perception scan.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the described view picture of an NPC with its perception scan';
    }

    /** A null viewed_at is an NPC whose view was never pictured; an empty view_text one that could not be told. */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_npc_perception
            ADD COLUMN IF NOT EXISTS view_text text,
            ADD COLUMN IF NOT EXISTS view_session_id text,
            ADD COLUMN IF NOT EXISTS view_generation bigint,
            ADD COLUMN IF NOT EXISTS view_gamets bigint,
            ADD COLUMN IF NOT EXISTS viewed_at timestamptz');
    }

    /** Views keep their text across a ledger rollback. */
    public function down(Schema $schema): void
    {
    }
}

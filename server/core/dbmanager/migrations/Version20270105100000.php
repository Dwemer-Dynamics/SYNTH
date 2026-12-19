<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Authored NPC tasks (managers/NpcTaskManager/README.md, "Authored tasks"): who gave a core_npc_task row, the NPC itself in
// conversation (Create_Task) or an author on the NPC editor's Tasks tab. Existing rows are conversation tasks. The row
// version stays its PostgreSQL xmin, as Resolve_Task already uses it, so no revision column is added.
final class Version20270105100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the source (conversation or author) to core_npc_task';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE public.core_npc_task ADD COLUMN IF NOT EXISTS source text NOT NULL DEFAULT 'conversation'");
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'public.core_npc_task'::regclass
                        AND conname = 'core_npc_task_source_check') THEN
                    ALTER TABLE public.core_npc_task ADD CONSTRAINT core_npc_task_source_check
                        CHECK (source IN ('conversation', 'author'));
                END IF;
            END
            $$
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the column stays.
    public function down(Schema $schema): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// One-time meetings with the player on core_npc_schedule (NpcTaskManager, Set_Schedule activity meet). once_day is the
// game day of the meeting (whole game days passed, the day of gamets); meeting_outcome is set once after the window
// (met, no_show or npc_missed) with meeting_outcome_gamets the window's end, and meeting_arrived_gamets is the game time
// the game reported the NPC at the place. Loading a save from before either clears it (NpcSchedules::rewind).
final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add one-time player meetings to core_npc_schedule';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_npc_schedule
                ADD COLUMN IF NOT EXISTS once_day integer,
                ADD COLUMN IF NOT EXISTS meeting_outcome text,
                ADD COLUMN IF NOT EXISTS meeting_outcome_gamets bigint,
                ADD COLUMN IF NOT EXISTS meeting_arrived_gamets bigint,
                DROP CONSTRAINT IF EXISTS core_npc_schedule_activity_check,
                DROP CONSTRAINT IF EXISTS core_npc_schedule_meeting_check,
                DROP CONSTRAINT IF EXISTS core_npc_schedule_outcome_check
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_npc_schedule
                ADD CONSTRAINT core_npc_schedule_activity_check CHECK (activity IN ('sleep', 'work', 'meet')),
                ADD CONSTRAINT core_npc_schedule_meeting_check CHECK (
                    (activity = 'meet') = (once_day IS NOT NULL)
                    AND (activity <> 'meet' OR place_name IS NOT NULL)
                    AND (once_day IS NULL OR once_day >= 0)
                    AND (meeting_outcome IS NULL) = (meeting_outcome_gamets IS NULL)
                    AND (activity = 'meet' OR (meeting_outcome IS NULL AND meeting_arrived_gamets IS NULL))),
                ADD CONSTRAINT core_npc_schedule_outcome_check CHECK (meeting_outcome IN ('met', 'no_show', 'npc_missed'))
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

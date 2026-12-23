<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life NPC Defaults (CHIM 4 parity: bgl.schedule, managers/BglManager/README.md): the schedule a core_bgl_run
// counted its slot in. A `standard` slot is BGL_LIFE_PERIOD_HOURS game hours and a `daily` slot one game day, so their
// numbers overlap; CHIM 4 keeps the done slots of each schedule apart and so does this column. Existing runs were all
// standard runs, which the default records. Additive: one column with its check.
final class Version20270122100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_run.schedule (Background Life NPC Defaults schedule)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE public.core_bgl_run ADD COLUMN IF NOT EXISTS schedule text NOT NULL DEFAULT 'standard'");
        $this->addSql('ALTER TABLE public.core_bgl_run DROP CONSTRAINT IF EXISTS core_bgl_run_schedule_check');
        $this->addSql("ALTER TABLE public.core_bgl_run ADD CONSTRAINT core_bgl_run_schedule_check CHECK (schedule IN ('standard', 'daily'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_bgl_run DROP CONSTRAINT IF EXISTS core_bgl_run_schedule_check');
        $this->addSql('ALTER TABLE public.core_bgl_run DROP COLUMN IF EXISTS schedule');
    }
}

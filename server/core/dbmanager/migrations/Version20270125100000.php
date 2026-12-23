<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Manage Saves > Recovery (CHIM 4 parity: deleted copies can be put back). A deleted copy keeps its whole row and only
// gains a time, because an undo copy may still name its saved world. The check stops a copy that the next load will use
// from being deleted, and a deleted one from being chosen for a load. Existing copies are not deleted. Additive.
final class Version20270125100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_timeline_archive.deleted_at (Manage Saves recovery)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_timeline_archive ADD COLUMN IF NOT EXISTS deleted_at timestamptz');
        $this->addSql('ALTER TABLE public.core_timeline_archive DROP CONSTRAINT IF EXISTS timeline_deleted_unselected');
        $this->addSql('ALTER TABLE public.core_timeline_archive ADD CONSTRAINT timeline_deleted_unselected CHECK (deleted_at IS NULL OR selected_save IS NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_timeline_archive DROP CONSTRAINT IF EXISTS timeline_deleted_unselected');
        $this->addSql('ALTER TABLE public.core_timeline_archive DROP COLUMN IF EXISTS deleted_at');
    }
}

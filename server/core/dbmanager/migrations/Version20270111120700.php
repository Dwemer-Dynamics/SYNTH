<?php

// Keep the natural world parked only while another world owns the live rows.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270111120700 extends AbstractMigration {
    /** Identify the change in the installation ledger. */
    public function getDescription(): string {
        return 'Store independent mutable state for saved histories';
    }

    /** A descendant can carry its world without changing its native save anchor. */
    public function up(Schema $schema): void {
        $this->addSql('ALTER TABLE public.core_runtime_context ADD COLUMN history_world uuid');
        $this->addSql('ALTER TABLE public.core_timeline_archive ADD COLUMN world_state jsonb, ADD COLUMN natural_state jsonb');
        $this->addSql('CREATE UNIQUE INDEX timeline_active_world ON public.core_timeline_archive (source_scope) WHERE natural_state IS NOT NULL');
    }

    /** Dropping a parked world could destroy the only copy of the original state. */
    public function down(Schema $schema): void {
        throw new \RuntimeException('Restore the natural world before removing history storage.');
    }
}

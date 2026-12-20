<?php

// Park memory membership without copying jobs, receipts or private text.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270111121700 extends AbstractMigration {
    /** Identify the change in the installation ledger. */
    public function getDescription(): string {
        return 'Isolate saved world memory batches';
    }

    /** Existing batches are visible until their first world switch. */
    public function up(Schema $schema): void {
        $this->addSql('ALTER TABLE public.core_memory_batch ADD COLUMN history_hidden boolean NOT NULL DEFAULT false');
    }

    /** Dropping a parked world could destroy the only copy of the original state. */
    public function down(Schema $schema): void {
        throw new \RuntimeException('Restore the natural world before removing history storage.');
    }
}

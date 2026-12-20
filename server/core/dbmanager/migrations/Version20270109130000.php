<?php

// Hide a learned fact without changing its expiry or audience.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270109130000 extends AbstractMigration {
    /** Describe the change in the migration ledger. */
    public function getDescription(): string {
        return 'Allow individual gameplay facts and rumors to be suppressed';
    }

    /** Existing facts remain visible under the original eligibility rules. */
    public function up(Schema $schema): void {
        $this->addSql('ALTER TABLE public.core_worldknowledge_fact
            ADD COLUMN IF NOT EXISTS suppressed boolean NOT NULL DEFAULT false');
    }

    /** Preserve authored choices across a ledger rollback. */
    public function down(Schema $schema): void {
    }
}

<?php

// State copies share the archive catalogue, but never contain a transcript.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270109120000 extends AbstractMigration {
    /** Describe the additive change in migration output. */
    public function getDescription(): string {
        return 'Keep reviewed location flags and Background Life rules for the original player';
    }

    /** Existing archives remain transcript-only. */
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_timeline_archive
                ADD COLUMN state_copy jsonb,
                ADD COLUMN state_digest text,
                ADD CONSTRAINT timeline_state_shape CHECK (
                    (state_copy IS NULL AND state_digest IS NULL) OR
                    (state_copy IS NOT NULL AND state_digest IS NOT NULL AND entries = '[]'::jsonb
                        AND jsonb_typeof(state_copy) = 'object'))
            SQL);
    }

    /** Retain copies and undo records on rollback. */
    public function down(Schema $schema): void {
        throw new \RuntimeException('Downgrade would discard saved state and undo copies.');
    }
}

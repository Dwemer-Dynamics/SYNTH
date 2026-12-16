<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the spectator decision with each emitted dialogue route';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // Existing routes have unknown issuance policy. Never backfill from current settings.
        $this->addSql('ALTER TABLE public.core_dialogue_route ADD COLUMN IF NOT EXISTS spectator_at_issue boolean');
        // A ledger rollback retains the column. Refuse incompatible evidence before recording the version.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid
                    WHERE c.oid = 'public.core_dialogue_route'::regclass AND c.relkind = 'r' AND c.relpersistence = 'p'
                      AND a.attname = 'spectator_at_issue' AND a.atttypid = 'boolean'::regtype
                      AND NOT a.attisdropped AND NOT a.attnotnull AND NOT a.atthasdef AND NOT a.atthasmissing
                      AND a.attgenerated = '' AND a.attidentity = ''
                ) THEN
                    RAISE EXCEPTION 'Incompatible spectator issuance column on core_dialogue_route';
                END IF;
            END $$
            SQL);
    }

    // Keep issuance evidence on ledger rollback.
    public function down(Schema $schema): void
    {
    }
}

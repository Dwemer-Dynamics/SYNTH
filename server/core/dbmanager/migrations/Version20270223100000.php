<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// A save restores a narrator's own switches and prompts with the voice and personality it applied.
final class Version20270223100000 extends AbstractMigration
{
    // Describe the additive change in the migration ledger.
    public function getDescription(): string
    {
        return 'Give a private narrator revision its own behaviour settings';
    }

    // Publish the default and constraint together.
    public function isTransactional(): bool
    {
        return true;
    }

    // Existing revisions set nothing, so they keep following the shared narrator settings.
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE public.core_narrator_definition_revision
            ADD COLUMN IF NOT EXISTS behaviour jsonb NOT NULL DEFAULT '{}'::jsonb
            CONSTRAINT core_narrator_definition_revision_behaviour_check
            CHECK (jsonb_typeof(behaviour) = 'object' AND octet_length(behaviour::text) <= 65536)");
    }

    // The ledger may roll back without destroying authored settings.
    public function down(Schema $schema): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// A save restores the action choice with the voice and personality it applied.
final class Version20270108140800 extends AbstractMigration
{
    // Describe the additive change in the migration ledger.
    public function getDescription(): string
    {
        return 'Allow a private narrator revision to decline all game actions';
    }

    // Publish the default and constraint together.
    public function isTransactional(): bool
    {
        return true;
    }

    // Existing revisions continue to follow the Action Catalog.
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_narrator_definition_revision
            ADD COLUMN IF NOT EXISTS narrator_actions_enabled boolean NOT NULL DEFAULT true');
    }

    // The ledger may roll back without destroying authored choices.
    public function down(Schema $schema): void
    {
    }
}

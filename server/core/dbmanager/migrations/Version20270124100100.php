<?php

// Keep how sure the rumor judge was of each verdict, for the Dynamic Knowledge page.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270124100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the rumor judge\'s confidence (0 to 1) with its verdict';
    }

    /** Older verdicts and those made by score have no confidence. */
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_worldknowledge_fact ADD COLUMN IF NOT EXISTS judge_confidence real');
    }

    /** Verdicts keep their confidence across a ledger rollback. */
    public function down(Schema $schema): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Happenings on gameplay World Knowledge facts (managers/WorldKnowledgeManager/GameplayLearning): a location the player
// cleared and a legendary or far stronger foe the player killed are stored with rule 'happening' (CHIM 4's GameplayOghma
// happenings). Only the rule check widens; existing rows already satisfy it.
final class Version20270106100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow the happening rule on core_worldknowledge_fact';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_fact
                DROP CONSTRAINT IF EXISTS core_worldknowledge_fact_rule_check,
                ADD CONSTRAINT core_worldknowledge_fact_rule_check
                    CHECK (rule IN ('crime', 'death', 'downed', 'party', 'rumor', 'happening'))
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the constraint stays.
    public function down(Schema $schema): void
    {
    }
}

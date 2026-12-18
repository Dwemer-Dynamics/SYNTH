<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Rumor severity on gameplay World Knowledge facts (managers/WorldKnowledgeManager/RumorSeverity): the severity and score
// that set a fact's reach, the game time after which it is no longer told, and the optional rumor judge's verdict
// (workers/RumorJudge). Existing rows stay NULL in every column, which keeps their old reach and the 10-day prompt window.
final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add severity, score, expiry and judge verdict to core_worldknowledge_fact';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_fact
                ADD COLUMN IF NOT EXISTS severity text,
                ADD COLUMN IF NOT EXISTS score smallint,
                ADD COLUMN IF NOT EXISTS expires_gamets bigint,
                ADD COLUMN IF NOT EXISTS judge text,
                DROP CONSTRAINT IF EXISTS core_worldknowledge_fact_severity_check,
                DROP CONSTRAINT IF EXISTS core_worldknowledge_fact_judge_check,
                ADD CONSTRAINT core_worldknowledge_fact_severity_check
                    CHECK (severity IN ('minor', 'notable', 'major', 'legendary')),
                ADD CONSTRAINT core_worldknowledge_fact_judge_check CHECK (judge IN ('spread', 'none'))
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

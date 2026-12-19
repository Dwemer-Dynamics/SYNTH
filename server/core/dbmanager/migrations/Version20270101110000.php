<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Rumor renewals and hand-written rumors on gameplay World Knowledge facts (managers/WorldKnowledgeManager/GameplayLearning):
// the renew key a repeat of the same happening shares, where the fact came from (the game or a hand-written rumor) and the
// game time of its latest renewal. A renewal updates the fact in place (no second table). Existing rows come from the game
// and have no renew key, so they are never renewed.
final class Version20270101110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add renew key, source and renewal time to core_worldknowledge_fact';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_fact
                ADD COLUMN IF NOT EXISTS renew_key text,
                ADD COLUMN IF NOT EXISTS source text DEFAULT 'game' NOT NULL,
                ADD COLUMN IF NOT EXISTS renewed_gamets bigint,
                DROP CONSTRAINT IF EXISTS core_worldknowledge_fact_source_check,
                DROP CONSTRAINT IF EXISTS core_worldknowledge_fact_renew_key_check,
                ADD CONSTRAINT core_worldknowledge_fact_source_check CHECK (source IN ('game', 'manual')),
                ADD CONSTRAINT core_worldknowledge_fact_renew_key_check
                    CHECK (renew_key IS NULL OR (length(renew_key) >= 1 AND length(renew_key) <= 200))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IF NOT EXISTS core_worldknowledge_fact_renew_idx
                ON public.core_worldknowledge_fact (playthrough_id, renew_key) WHERE renew_key IS NOT NULL
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

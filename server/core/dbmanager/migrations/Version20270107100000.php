<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Group-death tally for gameplay World Knowledge (managers/WorldKnowledgeManager/GameplayLearning, CHIM 4's GameplayOghma
// groupDeaths): one row per death at a known place and game time, so deaths at one place within the group window can be
// counted. event_key (session:generation:batch:index) keeps a retried batch from counting twice. Rows after a loaded
// earlier save's game time are removed with the facts.
final class Version20270107100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_worldknowledge_death_tally, the deaths per place behind group-death rumors';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_death_tally (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                place text NOT NULL,
                gamets bigint NOT NULL,
                by_player boolean NOT NULL,
                event_key text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_worldknowledge_death_tally_pkey PRIMARY KEY (id),
                CONSTRAINT core_worldknowledge_death_tally_event_key_key UNIQUE (event_key),
                CONSTRAINT core_worldknowledge_death_tally_place_check CHECK (place ~ '^[a-z0-9_]{1,64}$'),
                CONSTRAINT core_worldknowledge_death_tally_text_check CHECK (length(playthrough_id) >= 1
                    AND length(playthrough_id) <= 128 AND length(event_key) >= 1 AND length(event_key) <= 200),
                CONSTRAINT core_worldknowledge_death_tally_gamets_check CHECK (gamets > 0)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_death_tally_place_idx '
            . 'ON public.core_worldknowledge_death_tally (playthrough_id, place, gamets)');
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

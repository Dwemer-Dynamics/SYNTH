<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Private narrator updates sent from the Narration page to a playthrough (managers/Narrator/PrivateNarratorLibrary):
// "apply this library revision of a narrator the save already has". The game shows the offer and the player accepts or
// declines it there; nothing changes a save without that answer. One row per offer; a new offer for the same
// playthrough expires the older pending one, and an offer left unanswered expires after ten minutes. Created only when
// missing, so a fresh install and an upgrade both get it empty. Uses addSql() only, like every migration here.
final class Version20261215024000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_narrator_offer (Narration page updates the player accepts in game)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_offer (
                offer_id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                definition_id text NOT NULL,
                revision_id bigint NOT NULL,
                state text NOT NULL DEFAULT 'pending',
                created_at timestamptz NOT NULL DEFAULT now(),
                decided_at timestamptz,
                CONSTRAINT core_narrator_offer_pkey PRIMARY KEY (offer_id),
                CONSTRAINT core_narrator_offer_definition_fkey FOREIGN KEY (definition_id) REFERENCES public.core_narrator_definition(definition_id),
                CONSTRAINT core_narrator_offer_revision_fkey FOREIGN KEY (revision_id) REFERENCES public.core_narrator_definition_revision(revision_id),
                CONSTRAINT core_narrator_offer_state_check CHECK (state IN ('pending', 'accepted', 'declined', 'expired')),
                CONSTRAINT core_narrator_offer_playthrough_check CHECK (playthrough_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$')
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_narrator_offer_pending_idx ON public.core_narrator_offer (playthrough_id, state)',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

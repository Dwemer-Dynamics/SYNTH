<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life letters (managers/BglManager, P30): chevo's courier receipts and letters from the player in SYNTH's shape.
//
// core_bgl_letter_delivery holds the receipts of a letter an NPC wrote to the player (a core_bgl_entry row of kind 'letter'):
// `delivered` when the game's courier handed it to the player, `read` when the player opened it. The letter row itself is
// never changed.
//
// core_bgl_player_letter holds a letter the player wrote to a roster NPC on the Background Life page. It reaches the NPC at
// `arrives_gamets`; the inner-life run that reads it is `read_run_id`.
//
// Both record the load they were written in (session, generation and that load's newest context sequence then), as
// core_bgl_run and core_bgl_entry do, so a loaded earlier save hides them. Created only when missing, so a fresh install and
// an upgrade both get them empty. Uses addSql() only, like every migration here.
final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_letter_delivery and core_bgl_player_letter (Background Life courier and letters from the player)';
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
            CREATE TABLE IF NOT EXISTS public.core_bgl_letter_delivery (
                id bigserial NOT NULL,
                entry_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                state text NOT NULL,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_letter_delivery_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_letter_delivery_state_check CHECK (state IN ('delivered', 'read')),
                CONSTRAINT core_bgl_letter_delivery_time_check CHECK (gamets >= 0),
                CONSTRAINT core_bgl_letter_delivery_entry_fkey FOREIGN KEY (entry_id) REFERENCES public.core_bgl_entry (id)
                    ON DELETE CASCADE,
                CONSTRAINT core_bgl_letter_delivery_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_letter_delivery_entry_idx ON public.core_bgl_letter_delivery (entry_id, state)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_player_letter (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_name text NOT NULL,
                body text NOT NULL,
                gamets bigint NOT NULL,
                arrives_gamets bigint NOT NULL,
                read_run_id bigint,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_player_letter_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_player_letter_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_name) >= 1
                    AND length(npc_name) <= 128),
                CONSTRAINT core_bgl_player_letter_body_check CHECK (length(body) >= 1 AND length(body) <= 2000),
                CONSTRAINT core_bgl_player_letter_time_check CHECK (gamets > 0 AND arrives_gamets >= gamets),
                CONSTRAINT core_bgl_player_letter_run_fkey FOREIGN KEY (read_run_id) REFERENCES public.core_bgl_run (id)
                    ON DELETE SET NULL,
                CONSTRAINT core_bgl_player_letter_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_player_letter_npc_idx ON public.core_bgl_player_letter (playthrough_id, npc_form_id, id)',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the tables stay.
    public function down(Schema $schema): void
    {
    }
}

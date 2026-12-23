<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life courier fee (managers/BglManager, BGL_COURIER_FEE).
//
// core_bgl_player_letter.fee is what the courier asks for the letter, fixed when the player writes it; 0 is a free letter,
// as every letter before this was.
//
// core_bgl_letter_fee holds what became of the fee: `asked` before the game is asked, then `paid` (with the caps taken),
// `free` or `declined`. Each row records the load it was written in, as core_bgl_letter_delivery does, so a loaded earlier
// save hides it together with the caps it took. Uses addSql() only, like every migration here.
final class Version20270301100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_player_letter.fee and core_bgl_letter_fee (Background Life courier fee)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            'ALTER TABLE public.core_bgl_player_letter ADD COLUMN IF NOT EXISTS fee integer NOT NULL DEFAULT 0',
            'ALTER TABLE public.core_bgl_player_letter DROP CONSTRAINT IF EXISTS core_bgl_player_letter_fee_check',
            'ALTER TABLE public.core_bgl_player_letter ADD CONSTRAINT core_bgl_player_letter_fee_check
                CHECK (fee >= 0 AND fee <= 10000)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_letter_fee (
                id bigserial NOT NULL,
                letter_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                state text NOT NULL,
                caps integer NOT NULL DEFAULT 0,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_letter_fee_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_letter_fee_state_check CHECK (state IN ('asked', 'paid', 'free', 'declined')),
                CONSTRAINT core_bgl_letter_fee_caps_check CHECK (caps >= 0 AND caps <= 10000),
                CONSTRAINT core_bgl_letter_fee_time_check CHECK (gamets >= 0),
                CONSTRAINT core_bgl_letter_fee_letter_fkey FOREIGN KEY (letter_id)
                    REFERENCES public.core_bgl_player_letter (id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_letter_fee_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_letter_fee_letter_idx ON public.core_bgl_letter_fee (letter_id, state)',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table and column stay.
    public function down(Schema $schema): void
    {
    }
}

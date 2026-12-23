<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life encounters and conversations between NPCs (managers/BglManager, P30): chevo's core_bgl_conversation in
// SYNTH's shape, with the meeting itself as the row.
//
// core_bgl_encounter is one meeting the position reads showed: two roster NPCs in the same place, or a roster NPC coming
// near the player (other_form_id null). A meeting of two NPCs may hold a short conversation written by one model call:
// `conversation` is `pending` until it is written, then `done` with its `lines` and `summary`, or `invalid`/`failed` with an
// error code; `talked_at` counts it in the hourly call budget.
//
// The row records the load it was written in (session, generation and that load's newest context sequence then), as
// core_bgl_run does, so a loaded earlier save hides it. Created only when missing, so a fresh install and an upgrade both get
// it empty. Uses addSql() only, like every migration here.
final class Version20261217100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_encounter (Background Life encounters and conversations between NPCs)';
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
            CREATE TABLE IF NOT EXISTS public.core_bgl_encounter (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_name text NOT NULL,
                other_form_id text,
                other_name text NOT NULL,
                place_name text NOT NULL DEFAULT '',
                gamets bigint NOT NULL,
                conversation text NOT NULL DEFAULT 'none',
                lines jsonb,
                summary text,
                error text,
                talked_at timestamptz,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_encounter_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_encounter_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_name) >= 1
                    AND length(npc_name) <= 128),
                CONSTRAINT core_bgl_encounter_other_check CHECK ((other_form_id IS NULL OR (other_form_id ~ '^0x[0-9A-F]{8}$'
                    AND other_form_id <> npc_form_id)) AND length(other_name) >= 1 AND length(other_name) <= 128),
                CONSTRAINT core_bgl_encounter_time_check CHECK (gamets > 0),
                CONSTRAINT core_bgl_encounter_conversation_check CHECK (conversation IN ('none', 'pending', 'done', 'invalid',
                    'failed')),
                CONSTRAINT core_bgl_encounter_talk_check CHECK ((conversation = 'done') = (summary IS NOT NULL)
                    AND (conversation = 'done') = (lines IS NOT NULL) AND (summary IS NULL OR length(summary) <= 600)
                    AND (error IS NULL OR error ~ '^[a-z_]{1,64}$')),
                CONSTRAINT core_bgl_encounter_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_encounter_npc_idx ON public.core_bgl_encounter (playthrough_id, npc_form_id, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_encounter_other_idx ON public.core_bgl_encounter (playthrough_id, other_form_id, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_encounter_talked_idx ON public.core_bgl_encounter (talked_at)',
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

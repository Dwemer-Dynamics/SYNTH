<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life, inner life (managers/BglManager, P29): chevo's core_bgl_run and its thoughts, diary entries and letters in
// SYNTH's shape. Every row belongs to one playthrough and one placed NPC of its roster (core_bgl_enrollment), by its runtime
// form id.
//
// core_bgl_run is one model call for one NPC: the game-time slot it ran for, its outcome, and an error code when it failed.
// Its rows are also the hourly call budget.
//
// core_bgl_entry is what a run wrote: a `thought`, a `diary` entry or a `letter` to the player (title and recipient are set
// only for a letter; delivery is a later package). Runs and entries record the load they were written in (session,
// generation and that load's newest context sequence then), so readers show only the entries of the loaded save's
// ancestry, as saved history is read. The context key is a foreign key, so they leave with that load's session.
//
// Created only when missing, so a fresh install and an upgrade both get them empty. Uses addSql() only, like every
// migration here.
final class Version20261215100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_run and core_bgl_entry (Background Life thoughts, diary entries and letters)';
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
            CREATE TABLE IF NOT EXISTS public.core_bgl_run (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                slot bigint NOT NULL,
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                status text NOT NULL,
                error text,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_run_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_run_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$'),
                CONSTRAINT core_bgl_run_time_check CHECK (slot >= 0 AND gamets > 0),
                CONSTRAINT core_bgl_run_status_check CHECK (status IN ('done', 'invalid', 'failed')),
                CONSTRAINT core_bgl_run_error_check CHECK (error IS NULL OR error ~ '^[a-z_]{1,64}$'),
                CONSTRAINT core_bgl_run_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_run_npc_idx ON public.core_bgl_run (playthrough_id, npc_form_id, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_run_created_idx ON public.core_bgl_run (created_at)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_entry (
                id bigserial NOT NULL,
                run_id bigint NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_name text NOT NULL,
                kind text NOT NULL,
                title text,
                recipient text,
                body text NOT NULL,
                location_name text NOT NULL DEFAULT '',
                gamets bigint NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                context_sequence bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_entry_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_entry_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_name) >= 1
                    AND length(npc_name) <= 128),
                CONSTRAINT core_bgl_entry_kind_check CHECK (kind IN ('thought', 'diary', 'letter')),
                CONSTRAINT core_bgl_entry_body_check CHECK (length(body) >= 1 AND length(body) <= 4000),
                CONSTRAINT core_bgl_entry_letter_check CHECK ((kind = 'letter') = (title IS NOT NULL)
                    AND (kind = 'letter') = (recipient IS NOT NULL) AND (title IS NULL OR length(title) <= 120)
                    AND (recipient IS NULL OR recipient = 'player')),
                CONSTRAINT core_bgl_entry_run_fkey FOREIGN KEY (run_id) REFERENCES public.core_bgl_run (id) ON DELETE CASCADE,
                CONSTRAINT core_bgl_entry_context_fkey FOREIGN KEY (session_id, generation, context_sequence)
                    REFERENCES public.core_runtime_context (session_id, generation, snapshot_sequence) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_entry_npc_idx ON public.core_bgl_entry (playthrough_id, npc_form_id, kind, id)',
            'CREATE INDEX IF NOT EXISTS core_bgl_entry_run_idx ON public.core_bgl_entry (run_id)',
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

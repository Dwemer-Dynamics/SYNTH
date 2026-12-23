<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Background Life, first slice (managers/BglManager): chevo's roster and core_bgl_position in SYNTH's shape. Every row
// belongs to one playthrough and one placed NPC (its runtime form id and plugin, as the game names it on the wire), like
// the NPC task tables of managers/NpcTaskManager.
//
// core_bgl_enrollment is the roster: one row per NPC that was ever put on it in the playthrough. `enrolled` NPCs live a
// background life; `removed` stays so automatic enrolment never puts back an NPC the player took off. `reason` says how it
// got there (a companion, an NPC the player talked with enough, or the player's own choice). `track_misses` and
// `next_track_at` hold back the position read of an NPC the game said it does not have.
//
// core_bgl_position keeps the raw position samples the game answered (game RPC actors.positions), newest last, a bounded
// number per NPC. A cell, worldspace or location is its runtime form id with the plugin that defines it; an interior has no
// worldspace.
//
// Created only when missing, so a fresh install and an upgrade both get them empty. Uses addSql() only, like every
// migration here.
final class Version20261214100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_bgl_enrollment and core_bgl_position (Background Life roster and position tracking)';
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
            CREATE TABLE IF NOT EXISTS public.core_bgl_enrollment (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL,
                npc_name text NOT NULL,
                state text NOT NULL DEFAULT 'enrolled',
                reason text NOT NULL,
                gamets bigint NOT NULL DEFAULT 0,
                track_misses integer NOT NULL DEFAULT 0,
                next_track_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_enrollment_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_enrollment_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_plugin) >= 5
                    AND length(npc_plugin) <= 255 AND length(npc_name) >= 1 AND length(npc_name) <= 128),
                CONSTRAINT core_bgl_enrollment_state_check CHECK (state IN ('enrolled', 'removed')),
                CONSTRAINT core_bgl_enrollment_reason_check CHECK (reason IN ('companion', 'met', 'manual')),
                CONSTRAINT core_bgl_enrollment_misses_check CHECK (track_misses >= 0)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_bgl_enrollment_npc_idx ON public.core_bgl_enrollment '
                . '(playthrough_id, npc_form_id)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_bgl_position (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                gamets bigint NOT NULL DEFAULT 0,
                loaded boolean NOT NULL,
                interior boolean NOT NULL,
                dead boolean NOT NULL,
                x double precision NOT NULL,
                y double precision NOT NULL,
                z double precision NOT NULL,
                cell_form_id text,
                cell_plugin text,
                cell_name text,
                worldspace_form_id text,
                worldspace_plugin text,
                worldspace_name text,
                location_form_id text,
                location_plugin text,
                location_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_bgl_position_pkey PRIMARY KEY (id),
                CONSTRAINT core_bgl_position_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$'),
                CONSTRAINT core_bgl_position_forms_check CHECK ((cell_form_id IS NULL) = (cell_plugin IS NULL)
                    AND (worldspace_form_id IS NULL) = (worldspace_plugin IS NULL)
                    AND (location_form_id IS NULL) = (location_plugin IS NULL) AND (NOT interior OR worldspace_form_id IS NULL))
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_bgl_position_npc_idx ON public.core_bgl_position (playthrough_id, npc_form_id, id)',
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

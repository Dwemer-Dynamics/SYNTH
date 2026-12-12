<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// NPC tasks, remembered places and daily routines (managers/NpcTaskManager), chevo's core_npc_task and core_npc_schedule
// in SYNTH's shape. Every row belongs to one playthrough and one placed NPC (its runtime form id and plugin, as the game
// names it on the wire), with the NPC's display name for the prompt.
//
// core_npc_task is a commitment the NPC took on in conversation (Create_Task): open until the NPC resolves it (done,
// failed, dropped) or its game-time deadline passes (expired). Closed rows stay, so the NPC remembers how it ended.
//
// core_npc_place is a place the NPC remembers by its own name for it (Remember_Place): one game location (BGSLocation)
// whose world marker the flat game can walk to (Go_To_Place, Set_Schedule).
//
// core_npc_schedule is one daily routine entry (Set_Schedule): sleep or work between two minutes of the game day, at a
// remembered place (copied onto the row) or, for sleep only, wherever the NPC is. One entry per activity and NPC; the
// revision rises on every change so the game applies the new one.
//
// Created only when missing, so a fresh install and an upgrade both get them empty. Uses addSql() only, like every
// migration here.
final class Version20261213170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_npc_task, core_npc_place and core_npc_schedule (NPC tasks, places and daily routines)';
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
            CREATE TABLE IF NOT EXISTS public.core_npc_task (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL,
                npc_name text NOT NULL,
                kind text NOT NULL,
                task_text text NOT NULL,
                state text NOT NULL DEFAULT 'open',
                created_gamets bigint NOT NULL DEFAULT 0,
                due_gamets bigint,
                resolved_gamets bigint,
                created_at timestamptz NOT NULL DEFAULT now(),
                resolved_at timestamptz,
                CONSTRAINT core_npc_task_pkey PRIMARY KEY (id),
                CONSTRAINT core_npc_task_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_plugin) >= 5
                    AND length(npc_plugin) <= 255 AND length(npc_name) >= 1 AND length(npc_name) <= 128),
                CONSTRAINT core_npc_task_kind_check CHECK (kind IN ('go', 'meet', 'fetch', 'deliver', 'wait', 'other')),
                CONSTRAINT core_npc_task_text_check CHECK (length(task_text) >= 3 AND length(task_text) <= 200),
                CONSTRAINT core_npc_task_state_check CHECK (state IN ('open', 'done', 'failed', 'dropped', 'expired')),
                CONSTRAINT core_npc_task_resolved_check CHECK ((state = 'open') = (resolved_at IS NULL)),
                CONSTRAINT core_npc_task_due_check CHECK (due_gamets IS NULL OR due_gamets > created_gamets)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_npc_task_owner_idx ON public.core_npc_task (playthrough_id, npc_form_id, state)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_npc_place (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL,
                npc_name text NOT NULL,
                place_name text NOT NULL,
                location_form_id text NOT NULL,
                location_plugin text NOT NULL,
                location_name text NOT NULL DEFAULT '',
                gamets bigint NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_npc_place_pkey PRIMARY KEY (id),
                CONSTRAINT core_npc_place_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_plugin) >= 5
                    AND length(npc_plugin) <= 255 AND length(npc_name) >= 1 AND length(npc_name) <= 128),
                CONSTRAINT core_npc_place_name_check CHECK (length(place_name) >= 1 AND length(place_name) <= 60
                    AND length(location_name) <= 128),
                CONSTRAINT core_npc_place_location_check CHECK (location_form_id ~ '^0x[0-9A-F]{8}$'
                    AND length(location_plugin) >= 5 AND length(location_plugin) <= 255)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_npc_place_name_idx ON public.core_npc_place '
                . '(playthrough_id, npc_form_id, lower(place_name))',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_npc_schedule (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                npc_form_id text NOT NULL,
                npc_plugin text NOT NULL,
                npc_name text NOT NULL,
                activity text NOT NULL,
                start_minute integer NOT NULL,
                end_minute integer NOT NULL,
                place_name text,
                location_form_id text,
                location_plugin text,
                revision bigint NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_npc_schedule_pkey PRIMARY KEY (id),
                CONSTRAINT core_npc_schedule_npc_check CHECK (npc_form_id ~ '^0x[0-9A-F]{8}$' AND length(npc_plugin) >= 5
                    AND length(npc_plugin) <= 255 AND length(npc_name) >= 1 AND length(npc_name) <= 128),
                CONSTRAINT core_npc_schedule_activity_check CHECK (activity IN ('sleep', 'work')),
                CONSTRAINT core_npc_schedule_window_check CHECK (start_minute >= 0 AND start_minute <= 1439
                    AND end_minute >= 0 AND end_minute <= 1439 AND start_minute <> end_minute),
                CONSTRAINT core_npc_schedule_place_check CHECK ((place_name IS NULL) = (location_form_id IS NULL)
                    AND (location_form_id IS NULL) = (location_plugin IS NULL) AND (activity = 'sleep' OR place_name IS NOT NULL)),
                CONSTRAINT core_npc_schedule_revision_check CHECK (revision >= 1)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_npc_schedule_activity_idx ON public.core_npc_schedule '
                . '(playthrough_id, npc_form_id, activity)',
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

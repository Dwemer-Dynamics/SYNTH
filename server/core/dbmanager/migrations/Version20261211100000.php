<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The quest engine's memory and shadow log (managers/QuestManager), chevo's core_game_milestone and
// core_vanilla_quest_decision in SYNTH's shape.
//
// core_quest_milestone keeps each quest step a playthrough reached once: a quest started, stopped (failed or not) or
// a stage set, from the admitted native quest events (source 'event'), and the stage the journal showed for a
// displayed quest (source 'journal'). Only quests the player's journal showed are kept, because ingress already
// refuses an event without a journal witness. gamets is the game time it was first seen at; a prompt reads only rows
// at or before the loaded game time, so loading an earlier save hides later steps without deleting them.
//
// core_quest_shadow_decision logs one shadow decision per dialogue request: which displayed quest, if any, the model
// thinks the exchange moved on. mode is always 'shadow': nothing here is ever sent to the game. The row holds no
// prompt or reply text, only quest keys, the probability and the outcome.
//
// Both are created only when missing, so a fresh install and an upgrade both get them empty. Uses addSql() only, like
// every migration here.
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_quest_milestone (quest memory) and core_quest_shadow_decision (shadow quest decisions)';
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
            CREATE TABLE IF NOT EXISTS public.core_quest_milestone (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                quest_plugin text NOT NULL,
                quest_form_id text NOT NULL,
                quest_name text NOT NULL DEFAULT '',
                kind text NOT NULL,
                stage integer NOT NULL DEFAULT 0,
                failed boolean NOT NULL DEFAULT false,
                source text NOT NULL,
                gamets bigint NOT NULL DEFAULT 0,
                reached_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_quest_milestone_pkey PRIMARY KEY (id),
                CONSTRAINT core_quest_milestone_kind_check CHECK (kind IN ('started', 'stage', 'stopped')),
                CONSTRAINT core_quest_milestone_source_check CHECK (source IN ('event', 'journal')),
                CONSTRAINT core_quest_milestone_stage_check CHECK (stage BETWEEN 0 AND 65535),
                CONSTRAINT core_quest_milestone_text_check CHECK (length(quest_name) <= 256 AND length(quest_plugin) <= 255
                    AND length(quest_form_id) <= 10)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_quest_milestone_step_idx ON public.core_quest_milestone '
                . '(playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage)',
            'CREATE INDEX IF NOT EXISTS core_quest_milestone_time_idx ON public.core_quest_milestone (playthrough_id, gamets DESC)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_quest_shadow_decision (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                request_id text NOT NULL,
                npc_name text NOT NULL DEFAULT '',
                mode text NOT NULL DEFAULT 'shadow',
                outcome text NOT NULL,
                reason text,
                options_count integer NOT NULL,
                chosen_quest text,
                chosen_name text,
                probability double precision,
                result jsonb NOT NULL,
                decided_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_quest_shadow_decision_pkey PRIMARY KEY (id),
                CONSTRAINT core_quest_shadow_decision_mode_check CHECK (mode = 'shadow'),
                CONSTRAINT core_quest_shadow_decision_outcome_check CHECK (outcome IN ('chosen', 'none', 'fallback')),
                CONSTRAINT core_quest_shadow_decision_options_check CHECK (options_count BETWEEN 1 AND 16),
                CONSTRAINT core_quest_shadow_decision_probability_check CHECK (probability IS NULL OR probability BETWEEN 0 AND 1),
                CONSTRAINT core_quest_shadow_decision_result_check CHECK (jsonb_typeof(result) = 'object')
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_quest_shadow_decision_request_idx ON public.core_quest_shadow_decision '
                . '(playthrough_id, request_id)',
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

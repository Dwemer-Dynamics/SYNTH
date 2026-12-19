<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Companion quest memory (managers/QuestManager/QuestMilestones), CHIM 4's quest.objective_displayed party witnesses in
// SYNTH's shape.
//
// core_quest_witness keeps, once per playthrough, each admitted quest step (started, a stage set, stopped) for each
// teammate who was alive and captured beside the player when the step was admitted. quest_name is the journal's own
// display name; objective_text is the one displayed objective when the journal showed exactly one, else null. The
// actor is the captured identity (form id and origin plugin, the actor key synth_wait_actor_key uses). gamets is the
// game time it was first seen at; a prompt reads only rows at or before the loaded game time, and the first context of
// a load removes rows after it (GameplayLearning::rewind).
//
// Created only when missing, so a fresh install and an upgrade both get it empty. Uses addSql() only, like every
// migration here.
final class Version20270101100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_quest_witness (quest steps each companion witnessed)';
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
            CREATE TABLE IF NOT EXISTS public.core_quest_witness (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                quest_plugin text NOT NULL,
                quest_form_id text NOT NULL,
                kind text NOT NULL,
                stage integer NOT NULL DEFAULT 0,
                failed boolean NOT NULL DEFAULT false,
                quest_name text NOT NULL DEFAULT '',
                objective_text text,
                actor_form_id text NOT NULL,
                actor_origin_plugin text NOT NULL,
                gamets bigint NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_quest_witness_pkey PRIMARY KEY (id),
                CONSTRAINT core_quest_witness_kind_check CHECK (kind IN ('started', 'stage', 'stopped')),
                CONSTRAINT core_quest_witness_stage_check CHECK (stage BETWEEN 0 AND 65535),
                CONSTRAINT core_quest_witness_text_check CHECK (octet_length(quest_name) <= 256 AND length(quest_plugin) <= 255
                    AND length(quest_form_id) <= 10 AND length(actor_form_id) <= 10 AND length(actor_origin_plugin) <= 255),
                CONSTRAINT core_quest_witness_objective_check CHECK (objective_text IS NULL OR (octet_length(objective_text) <= 512
                    AND objective_text !~ '[[:cntrl:]]'))
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_quest_witness_step_idx ON public.core_quest_witness '
                . '(playthrough_id, lower(quest_plugin), upper(quest_form_id), kind, stage, upper(actor_form_id), lower(actor_origin_plugin))',
            'CREATE INDEX IF NOT EXISTS core_quest_witness_actor_idx ON public.core_quest_witness '
                . '(playthrough_id, upper(actor_form_id), lower(actor_origin_plugin), gamets DESC)',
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

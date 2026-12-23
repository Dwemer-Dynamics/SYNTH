<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Authored AI quests (managers/QuestManager/AuthoredQuests), chevo's core_ai_quest, core_ai_quest_definition and
// core_ai_quest_activation in SYNTH's shape, plus the progress chevo keeps in the game co-save.
//
// core_ai_quest is one authored quest of one playthrough; latest_revision is its newest saved revision.
// core_ai_quest_definition keeps every saved revision; the DAO only ever inserts, so a revision never changes.
// character_ids lists the playthrough's core_actor_identity ids the revision names (cast, step NPCs and topic givers)
// without a foreign key, so removing an identity is never blocked; readers match the speaking actor by id.
// core_ai_quest_activation holds the one active revision of a quest; stopping a quest deletes its row.
// core_ai_quest_progress keeps each step a quest reached, with the game time it was reached at: a prompt reads only rows
// at or before the loaded game time, so loading an earlier save rewinds the quest without deleting anything. source is
// 'model' (the conversation completed it) or 'author' (marked done on the AI Quest Manager page).
//
// Deleting a quest removes its revisions, activation and progress. Created only when missing, so a fresh install and an
// upgrade both get them empty. Uses addSql() only, like every migration here.
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_ai_quest, core_ai_quest_definition, core_ai_quest_activation and core_ai_quest_progress (authored AI quests)';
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
            CREATE TABLE IF NOT EXISTS public.core_ai_quest (
                quest_id uuid NOT NULL,
                playthrough_id text NOT NULL,
                latest_revision integer NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_ai_quest_pkey PRIMARY KEY (quest_id),
                CONSTRAINT core_ai_quest_revision_check CHECK (latest_revision >= 1)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_ai_quest_playthrough_idx ON public.core_ai_quest (playthrough_id, updated_at DESC)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_ai_quest_definition (
                quest_id uuid NOT NULL,
                revision integer NOT NULL,
                definition jsonb NOT NULL,
                character_ids integer[] NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_ai_quest_definition_pkey PRIMARY KEY (quest_id, revision),
                CONSTRAINT core_ai_quest_definition_quest_fk FOREIGN KEY (quest_id)
                    REFERENCES public.core_ai_quest (quest_id) ON DELETE CASCADE,
                CONSTRAINT core_ai_quest_definition_revision_check CHECK (revision >= 1),
                CONSTRAINT core_ai_quest_definition_object_check CHECK (jsonb_typeof(definition) = 'object'),
                CONSTRAINT core_ai_quest_definition_characters_check CHECK (cardinality(character_ids) BETWEEN 1 AND 16)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_ai_quest_activation (
                quest_id uuid NOT NULL,
                playthrough_id text NOT NULL,
                revision integer NOT NULL,
                activated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_ai_quest_activation_pkey PRIMARY KEY (quest_id),
                CONSTRAINT core_ai_quest_activation_definition_fk FOREIGN KEY (quest_id, revision)
                    REFERENCES public.core_ai_quest_definition (quest_id, revision) ON DELETE CASCADE
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_ai_quest_activation_playthrough_idx ON public.core_ai_quest_activation (playthrough_id)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_ai_quest_progress (
                id bigserial NOT NULL,
                quest_id uuid NOT NULL,
                revision integer NOT NULL,
                step_index integer NOT NULL,
                step_id text NOT NULL,
                character_id integer NOT NULL,
                source text NOT NULL,
                request_id text NOT NULL DEFAULT '',
                gamets bigint NOT NULL DEFAULT 0,
                completed_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_ai_quest_progress_pkey PRIMARY KEY (id),
                CONSTRAINT core_ai_quest_progress_definition_fk FOREIGN KEY (quest_id, revision)
                    REFERENCES public.core_ai_quest_definition (quest_id, revision) ON DELETE CASCADE,
                CONSTRAINT core_ai_quest_progress_step_check CHECK (step_index BETWEEN 0 AND 7),
                CONSTRAINT core_ai_quest_progress_source_check CHECK (source IN ('model', 'author'))
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_ai_quest_progress_step_idx ON public.core_ai_quest_progress '
                . '(quest_id, revision, step_index, gamets)',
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

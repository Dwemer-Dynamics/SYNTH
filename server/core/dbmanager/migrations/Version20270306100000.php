<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270306100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add private narrator dynamic profiles and narrator diary tables';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_dynamic_setting (
                playthrough_id text NOT NULL,
                definition_id text NOT NULL,
                enabled boolean NOT NULL DEFAULT false,
                fields jsonb NOT NULL DEFAULT '[]'::jsonb,
                revision integer NOT NULL DEFAULT 1,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_narrator_dynamic_setting_pkey PRIMARY KEY (playthrough_id, definition_id),
                CONSTRAINT core_narrator_dynamic_setting_definition_fkey FOREIGN KEY (definition_id) REFERENCES public.core_narrator_definition (definition_id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_dynamic_setting_fields_check CHECK (jsonb_typeof(fields) = 'array'),
                CONSTRAINT core_narrator_dynamic_setting_revision_check CHECK (revision >= 1)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_dynamic_setting_definition_idx ON public.core_narrator_dynamic_setting (definition_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_dynamic_profile (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                state_id bigint NOT NULL,
                definition_id text NOT NULL,
                source_revision_id bigint NOT NULL,
                personality text,
                style text,
                goals text,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_narrator_dynamic_profile_pkey PRIMARY KEY (id),
                CONSTRAINT core_narrator_dynamic_profile_state_fkey FOREIGN KEY (state_id) REFERENCES public.core_narrator_state (state_id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_dynamic_profile_definition_fkey FOREIGN KEY (definition_id) REFERENCES public.core_narrator_definition (definition_id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_dynamic_profile_revision_fkey FOREIGN KEY (source_revision_id) REFERENCES public.core_narrator_definition_revision (revision_id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_dynamic_profile_text_check CHECK (
                    (personality IS NULL OR char_length(personality) BETWEEN 1 AND 4000)
                    AND (style IS NULL OR char_length(style) BETWEEN 1 AND 2000)
                    AND (goals IS NULL OR char_length(goals) BETWEEN 1 AND 1000)
                )
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_dynamic_profile_lookup_idx ON public.core_narrator_dynamic_profile (playthrough_id, definition_id, state_id DESC)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_dynamic_profile_state_idx ON public.core_narrator_dynamic_profile (state_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_diary_target (
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                state_id bigint NOT NULL,
                confirmed boolean NOT NULL DEFAULT false,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_narrator_diary_target_pkey PRIMARY KEY (playthrough_id),
                CONSTRAINT core_narrator_diary_target_state_fkey FOREIGN KEY (state_id) REFERENCES public.core_narrator_state (state_id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_diary_target_state_idx ON public.core_narrator_diary_target (state_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_diary_setting (
                playthrough_id text NOT NULL,
                definition_id text NOT NULL,
                enabled boolean NOT NULL DEFAULT false,
                revision integer NOT NULL DEFAULT 1,
                CONSTRAINT core_narrator_diary_setting_pkey PRIMARY KEY (playthrough_id, definition_id),
                CONSTRAINT core_narrator_diary_setting_definition_fkey FOREIGN KEY (definition_id) REFERENCES public.core_narrator_definition (definition_id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_diary_setting_revision_check CHECK (revision >= 1)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_diary_setting_definition_idx ON public.core_narrator_diary_setting (definition_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_diary (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                definition_id text NOT NULL,
                revision_id bigint NOT NULL,
                author_name text NOT NULL,
                last_event_id bigint NOT NULL,
                gamets bigint NOT NULL,
                written_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                body text NOT NULL,
                CONSTRAINT core_narrator_diary_pkey PRIMARY KEY (id),
                CONSTRAINT core_narrator_diary_event_fkey FOREIGN KEY (last_event_id) REFERENCES public.core_context_event (rowid) ON DELETE CASCADE,
                CONSTRAINT core_narrator_diary_body_check CHECK (char_length(body) BETWEEN 1 AND 4000),
                CONSTRAINT core_narrator_diary_author_event_unique UNIQUE (playthrough_id, definition_id, last_event_id)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS narrator_diary_book ON public.core_narrator_diary (playthrough_id, definition_id, id DESC)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_narrator_diary_event_idx ON public.core_narrator_diary (last_event_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_narrator_diary');
        $this->addSql('DROP TABLE IF EXISTS public.core_narrator_diary_setting');
        $this->addSql('DROP TABLE IF EXISTS public.core_narrator_diary_target');
        $this->addSql('DROP TABLE IF EXISTS public.core_narrator_dynamic_profile');
        $this->addSql('DROP TABLE IF EXISTS public.core_narrator_dynamic_setting');
    }
}

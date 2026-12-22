<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270116100000 extends AbstractMigration
{
    /**
     * Create Character (CharacterCreator): the physical recipe of a created NPC profile and its one placement per
     * playthrough. creation_key is set by the first spawn request and never changes, so a retry can only find that actor.
     */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_character_creation (
                character_id integer NOT NULL PRIMARY KEY REFERENCES public.core_npc(id) ON DELETE CASCADE,
                playthrough_id text NOT NULL,
                recipe jsonb NOT NULL CHECK (jsonb_typeof(recipe) = 'object'),
                revision integer NOT NULL DEFAULT 1,
                creation_key uuid,
                spawn_name text,
                requested_session text,
                bound_rid text,
                bound_session text,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IF NOT EXISTS core_character_creation_playthrough_idx
                ON public.core_character_creation (playthrough_id, character_id DESC)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_character_creation');
    }
}

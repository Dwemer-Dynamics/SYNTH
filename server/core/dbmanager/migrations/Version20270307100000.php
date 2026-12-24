<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270307100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace NPC biography relationships text columns with sentiments jsonb columns';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP VIEW IF EXISTS synth.combined_bio_templates');
        $this->addSql('ALTER TABLE public.core_npc DROP COLUMN relationships, ADD COLUMN sentiments jsonb');
        $this->addSql('ALTER TABLE public.core_npc_history DROP COLUMN relationships, ADD COLUMN sentiments jsonb');
        $this->addSql('ALTER TABLE public.core_npc_biography_template DROP COLUMN relationships, ADD COLUMN sentiments jsonb');
        $this->addSql('ALTER TABLE public.core_npc_biography_template_custom DROP COLUMN relationships, ADD COLUMN sentiments jsonb');
        $this->addSql(<<<'SQL'
            CREATE VIEW synth.combined_bio_templates AS
             SELECT c.npc_name,
                c.worldknowledge_tags,
                c.core,
                c.npc_static_bio,
                c.appearance,
                c.personality,
                c.sentiments,
                c.occupation,
                c.skills,
                c.speechstyle,
                c.goals,
                c.voiceid,
                c.gender,
                c.race,
                c.refid
               FROM public.core_npc_biography_template_custom c
            UNION ALL
             SELECT b.npc_name,
                b.worldknowledge_tags,
                b.core,
                b.npc_static_bio,
                b.appearance,
                b.personality,
                b.sentiments,
                b.occupation,
                b.skills,
                b.speechstyle,
                b.goals,
                b.voiceid,
                b.gender,
                b.race,
                b.refid
               FROM (public.core_npc_biography_template b
                 LEFT JOIN public.core_npc_biography_template_custom c ON (((b.npc_name)::text = (c.npc_name)::text)))
              WHERE (c.npc_name IS NULL)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW IF EXISTS synth.combined_bio_templates');
        $this->addSql('ALTER TABLE public.core_npc DROP COLUMN sentiments, ADD COLUMN relationships text');
        $this->addSql('ALTER TABLE public.core_npc_history DROP COLUMN sentiments, ADD COLUMN relationships text');
        $this->addSql('ALTER TABLE public.core_npc_biography_template DROP COLUMN sentiments, ADD COLUMN relationships text');
        $this->addSql('ALTER TABLE public.core_npc_biography_template_custom DROP COLUMN sentiments, ADD COLUMN relationships text');
        $this->addSql(<<<'SQL'
            CREATE VIEW synth.combined_bio_templates AS
             SELECT c.npc_name,
                c.worldknowledge_tags,
                c.core,
                c.npc_static_bio,
                c.appearance,
                c.personality,
                c.relationships,
                c.occupation,
                c.skills,
                c.speechstyle,
                c.goals,
                c.voiceid,
                c.gender,
                c.race,
                c.refid
               FROM public.core_npc_biography_template_custom c
            UNION ALL
             SELECT b.npc_name,
                b.worldknowledge_tags,
                b.core,
                b.npc_static_bio,
                b.appearance,
                b.personality,
                b.relationships,
                b.occupation,
                b.skills,
                b.speechstyle,
                b.goals,
                b.voiceid,
                b.gender,
                b.race,
                b.refid
               FROM (public.core_npc_biography_template b
                 LEFT JOIN public.core_npc_biography_template_custom c ON (((b.npc_name)::text = (c.npc_name)::text)))
              WHERE (c.npc_name IS NULL)
            SQL);
    }
}

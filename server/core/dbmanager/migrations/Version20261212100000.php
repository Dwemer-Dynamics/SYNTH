<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The gameplay layer of World Knowledge (managers/WorldKnowledgeManager/GameplayKnowledge), chevo's Gameplay Dynamic
// Oghma rows (core_oghma_update source 'gameplay') in SYNTH's shape. Both tables are written from play and never change
// an authored article.
//
// core_worldknowledge_acquaintance is "who knows whom": one row per playthrough, subject, reader and level. The subject
// and reader are World Knowledge access tags (an NPC's name tag, as synthWorldKnowledgeNormalizeAccessTag makes it).
// A row adds the reader's name tag to that level of any article about the subject, so it opens only what the article
// already says. contact_days and last_contact_day (null until a meeting) count the game days two NPCs met, on the basic row only.
//
// core_worldknowledge_fact is a learned fact or rumor: one short sentence about a subject, readable by an NPC whose
// knowledge tags meet audience_tags, and later by those meeting a spread step's tags once its game time has passed
// (spread is a list of {after, tags}; spread_tags is their union, for the read's filter). source_key makes each
// happening one fact per playthrough.
//
// Rows carry the game time they were learned at; a prompt reads only rows at or before the loaded game time, so loading
// an earlier save hides later knowledge without deleting it. Created only when missing, so a fresh install and an
// upgrade both get them empty. Uses addSql() only, like every migration here.
final class Version20261212100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_worldknowledge_acquaintance and core_worldknowledge_fact (gameplay World Knowledge)';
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
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_acquaintance (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                subject_tag text NOT NULL,
                subject_name text NOT NULL,
                reader_tag text NOT NULL,
                level text NOT NULL,
                rule text NOT NULL,
                contact_days integer NOT NULL DEFAULT 0,
                last_contact_day bigint,
                gamets bigint NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_worldknowledge_acquaintance_pkey PRIMARY KEY (id),
                CONSTRAINT core_worldknowledge_acquaintance_level_check CHECK (level IN ('basic', 'advanced')),
                CONSTRAINT core_worldknowledge_acquaintance_rule_check CHECK (rule IN ('talk', 'party', 'heard_of', 'quest')),
                CONSTRAINT core_worldknowledge_acquaintance_tag_check CHECK (subject_tag ~ '^[a-z0-9_]{1,64}$'
                    AND reader_tag ~ '^[a-z0-9_]{1,64}$' AND subject_tag <> reader_tag),
                CONSTRAINT core_worldknowledge_acquaintance_name_check CHECK (length(subject_name) >= 1 AND length(subject_name) <= 120),
                CONSTRAINT core_worldknowledge_acquaintance_days_check CHECK (contact_days >= 0)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_acquaintance_edge_idx ON public.core_worldknowledge_acquaintance '
                . '(playthrough_id, subject_tag, reader_tag, level)',
            'CREATE INDEX IF NOT EXISTS core_worldknowledge_acquaintance_reader_idx ON public.core_worldknowledge_acquaintance '
                . '(playthrough_id, reader_tag)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_fact (
                id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                subject_tag text NOT NULL,
                subject_name text NOT NULL,
                rule text NOT NULL,
                fact_text text NOT NULL,
                audience_tags text[] NOT NULL,
                spread jsonb NOT NULL DEFAULT '[]'::jsonb,
                spread_tags text[] NOT NULL DEFAULT '{}'::text[],
                source_key text NOT NULL,
                gamets bigint NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_worldknowledge_fact_pkey PRIMARY KEY (id),
                CONSTRAINT core_worldknowledge_fact_rule_check CHECK (rule IN ('crime', 'death', 'downed', 'party', 'rumor')),
                CONSTRAINT core_worldknowledge_fact_tag_check CHECK (subject_tag ~ '^[a-z0-9_]{1,64}$'),
                CONSTRAINT core_worldknowledge_fact_text_check CHECK (length(subject_name) >= 1 AND length(subject_name) <= 120
                    AND length(fact_text) >= 1 AND length(fact_text) <= 300 AND length(source_key) >= 1 AND length(source_key) <= 200),
                CONSTRAINT core_worldknowledge_fact_audience_check CHECK (cardinality(audience_tags) >= 1
                    AND cardinality(audience_tags) <= 16 AND cardinality(spread_tags) <= 16),
                CONSTRAINT core_worldknowledge_fact_spread_check CHECK (jsonb_typeof(spread) = 'array')
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_fact_source_idx ON public.core_worldknowledge_fact '
                . '(playthrough_id, source_key)',
            'CREATE INDEX IF NOT EXISTS core_worldknowledge_fact_time_idx ON public.core_worldknowledge_fact (playthrough_id, gamets DESC)',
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

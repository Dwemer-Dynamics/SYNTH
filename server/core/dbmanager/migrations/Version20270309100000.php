<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270309100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove authored relationship pairs table, config setting, and relationship automation triggers';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_relationship_config');
        $this->addSql("DELETE FROM public.core_config_setting WHERE scope = 'general' AND config_key = 'AUTHORED_RELATIONSHIPS_ENABLED'");
        $this->addSql("DELETE FROM public.core_automation_trigger WHERE event = 'relationship'");
        $this->addSql("DELETE FROM public.core_automation_happening WHERE event = 'relationship'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_relationship_config (
                playthrough_id text NOT NULL,
                source_character_id integer NOT NULL,
                target_character_id integer NOT NULL,
                relation_detail text,
                custom_info text,
                private_notes text,
                automatic_updates_locked boolean DEFAULT false NOT NULL,
                baseline_affinity smallint,
                baseline_type character varying(50),
                revision bigint DEFAULT 1 NOT NULL,
                affinity_baseline_revision bigint DEFAULT 0 NOT NULL,
                type_baseline_revision bigint DEFAULT 0 NOT NULL,
                created_at timestamp with time zone DEFAULT now() NOT NULL,
                updated_at timestamp with time zone DEFAULT now() NOT NULL,
                signals jsonb DEFAULT '{"last": "", "best": "", "worst": "", "best_delta": null, "worst_delta": null}'::jsonb NOT NULL,
                CONSTRAINT core_relationship_config_pkey PRIMARY KEY (playthrough_id, source_character_id, target_character_id),
                CONSTRAINT core_relationship_config_pair_check CHECK ((source_character_id <> target_character_id)),
                CONSTRAINT core_relationship_config_detail_check CHECK (((relation_detail IS NULL) OR (char_length(relation_detail) <= 512))),
                CONSTRAINT core_relationship_config_info_check CHECK (((custom_info IS NULL) OR (char_length(custom_info) <= 4096))),
                CONSTRAINT core_relationship_config_notes_check CHECK (((private_notes IS NULL) OR (char_length(private_notes) <= 4096))),
                CONSTRAINT core_relationship_config_affinity_check CHECK (((baseline_affinity IS NULL) OR ((baseline_affinity >= '-100'::integer) AND (baseline_affinity <= 100)))),
                CONSTRAINT core_relationship_config_type_check CHECK (((baseline_type IS NULL) OR ((baseline_type)::text ~ '^[a-z][a-z0-9_-]{0,49}$'::text))),
                CONSTRAINT core_relationship_config_revision_check CHECK ((revision >= 1)),
                CONSTRAINT core_relationship_config_baseline_revisions_check CHECK (((affinity_baseline_revision >= 0) AND (affinity_baseline_revision <= revision) AND (type_baseline_revision >= 0) AND (type_baseline_revision <= revision))),
                CONSTRAINT core_relationship_config_signals_check CHECK (
                    jsonb_typeof(signals) = 'object'
                    AND signals ?& ARRAY['last', 'best', 'worst', 'best_delta', 'worst_delta']
                    AND (signals - ARRAY['last', 'best', 'worst', 'best_delta', 'worst_delta']) = '{}'::jsonb
                    AND jsonb_typeof(signals->'last') = 'string' AND char_length(signals->>'last') <= 240
                    AND jsonb_typeof(signals->'best') = 'string' AND char_length(signals->>'best') <= 240
                    AND jsonb_typeof(signals->'worst') = 'string' AND char_length(signals->>'worst') <= 240
                    AND jsonb_typeof(signals->'best_delta') IN ('null', 'number')
                    AND jsonb_typeof(signals->'worst_delta') IN ('null', 'number')
                    AND (jsonb_typeof(signals->'best_delta') = 'null' OR ((signals->>'best_delta')::numeric BETWEEN -100 AND 100
                        AND (signals->>'best_delta')::numeric = trunc((signals->>'best_delta')::numeric)))
                    AND (jsonb_typeof(signals->'worst_delta') = 'null' OR ((signals->>'worst_delta')::numeric BETWEEN -100 AND 100
                        AND (signals->>'worst_delta')::numeric = trunc((signals->>'worst_delta')::numeric)))
                )
            )
            SQL);
    }
}

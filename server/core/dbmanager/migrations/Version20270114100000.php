<?php

// World Knowledge Phase 2A storage parity: additive core_worldknowledge_custom overlay, per-row retrieval phrases
// and SHA-256 hashes on core_worldknowledge_article, singleton catalog state with supplements, DB-backed subject
// bindings and reader tags, unified dynamic update/rule and gameplay cursor/contact tables, and a bounded 1,000-slot
// request_id-correlated ring buffer on core_worldknowledge_audit.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270114100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add World Knowledge additive custom overlay, catalog state, subject bindings, dynamic update/gameplay tables, and bounded 1000-slot audit ring';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // 1. Add retrieval_phrases and row_sha256 to core_worldknowledge_article and backfill factory rows.
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_article
                ADD COLUMN IF NOT EXISTS retrieval_phrases text NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS row_sha256 text NOT NULL DEFAULT ''
            SQL);
        $this->addSql('ALTER TABLE public.core_worldknowledge_article DROP CONSTRAINT IF EXISTS core_worldknowledge_article_row_sha256_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_article
                ADD CONSTRAINT core_worldknowledge_article_row_sha256_check
                CHECK (row_sha256 = '' OR row_sha256 ~ '^[a-f0-9]{64}$')
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE public.core_worldknowledge_article
               SET row_sha256 = encode(
                   sha256(convert_to(
                       '{"topic":' || to_json(coalesce(canonical_topic, ''))::text
                       || ',"aliases":' || to_json(coalesce(aliases, ''))::text
                       || ',"retrieval_phrases":' || to_json(coalesce(retrieval_phrases, ''))::text
                       || ',"topic_desc":' || to_json(coalesce(topic_desc, ''))::text
                       || ',"knowledge_class":' || to_json(coalesce(knowledge_class, ''))::text
                       || ',"topic_desc_basic":' || to_json(coalesce(topic_desc_basic, ''))::text
                       || ',"knowledge_class_basic":' || to_json(coalesce(knowledge_class_basic, ''))::text
                       || ',"tags":' || to_json(coalesce(tags, ''))::text
                       || ',"category":' || to_json(coalesce(category, ''))::text
                       || '}',
                       'UTF8'
                   )),
                   'hex'
               )
             WHERE source_kind = 'factory' AND row_sha256 = ''
            SQL);

        // 2. Create additive core_worldknowledge_custom overlay table and migrate active legacy custom rows losslessly.
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_custom (
                topic text NOT NULL,
                kind text NOT NULL,
                source text NOT NULL,
                basic_text text,
                basic_tags text,
                advanced_text text,
                advanced_tags text,
                aliases text,
                tags text,
                category text,
                provenance jsonb NOT NULL DEFAULT '{}'::jsonb,
                plugin_id text,
                created_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT core_worldknowledge_custom_pkey PRIMARY KEY (topic),
                CONSTRAINT core_worldknowledge_custom_kind_check CHECK (kind IN ('addition', 'custom_only')),
                CONSTRAINT core_worldknowledge_custom_source_check CHECK (source IN ('manual', 'import', 'legacy')),
                CONSTRAINT core_worldknowledge_custom_provenance_check CHECK (jsonb_typeof(provenance) = 'object')
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_custom_kind_idx ON public.core_worldknowledge_custom USING btree (kind)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_custom_plugin_idx ON public.core_worldknowledge_custom USING btree (plugin_id)');

        $this->addSql(<<<'SQL'
            INSERT INTO public.core_worldknowledge_custom (
                topic, kind, source, basic_text, basic_tags, advanced_text, advanced_tags,
                aliases, tags, category, provenance, plugin_id, created_at, updated_at
            )
            SELECT
                lower(btrim(c.canonical_topic)) AS topic,
                CASE
                    WHEN EXISTS (
                        SELECT 1
                          FROM public.core_worldknowledge_article f
                         WHERE f.source_kind = 'factory' AND f.is_active
                           AND lower(btrim(f.canonical_topic)) = lower(btrim(c.canonical_topic))
                    ) THEN 'addition'
                    ELSE 'custom_only'
                END AS kind,
                'legacy' AS source,
                NULLIF(btrim(coalesce(c.topic_desc_basic, '')), '') AS basic_text,
                NULLIF(btrim(coalesce(c.knowledge_class_basic, '')), '') AS basic_tags,
                NULLIF(btrim(coalesce(c.topic_desc, '')), '') AS advanced_text,
                NULLIF(btrim(coalesce(c.knowledge_class, '')), '') AS advanced_tags,
                NULLIF(btrim(coalesce(c.aliases, '')), '') AS aliases,
                NULLIF(btrim(coalesce(c.tags, '')), '') AS tags,
                NULLIF(btrim(coalesce(c.category, '')), '') AS category,
                jsonb_build_object(
                    'migrated_from', 'core_worldknowledge_article',
                    'legacy_entry_id', c.entry_id,
                    'legacy_topic', c.topic,
                    'legacy_aliases', coalesce(c.aliases, ''),
                    'legacy_tags', coalesce(c.tags, ''),
                    'legacy_category', coalesce(c.category, '')
                ) AS provenance,
                NULL AS plugin_id,
                c.created_at AT TIME ZONE 'UTC' AS created_at,
                c.updated_at AT TIME ZONE 'UTC' AS updated_at
              FROM public.core_worldknowledge_article c
             WHERE c.source_kind = 'custom' AND c.is_active
               AND btrim(coalesce(c.canonical_topic, '')) <> ''
            ON CONFLICT (topic) DO NOTHING
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE public.core_worldknowledge_article a
               SET is_active = FALSE, updated_at = CURRENT_TIMESTAMP
              FROM public.core_worldknowledge_custom c
             WHERE a.source_kind = 'custom' AND a.is_active
               AND c.source = 'legacy'
               AND (c.provenance ->> 'legacy_entry_id') = a.entry_id::text
            SQL);

        // Keep synth.worldknowledge_effective up to date with exact original column types, composing factory + custom
        // additively and surfacing standalone custom_only entries.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW synth.worldknowledge_effective AS
            WITH factory_rows AS (
                SELECT
                    wk.entry_id,
                    wk.topic,
                    CASE
                        WHEN coalesce(btrim(c.aliases), '') <> '' AND coalesce(btrim(wk.aliases), '') <> '' THEN wk.aliases || ', ' || c.aliases
                        WHEN coalesce(btrim(c.aliases), '') <> '' THEN c.aliases
                        ELSE wk.aliases
                    END AS aliases,
                    wk.canonical_topic,
                    (CASE
                        WHEN coalesce(btrim(wk.topic_desc), '') <> '' AND coalesce(btrim(c.advanced_text), '') <> '' THEN wk.topic_desc || E'\n\n' || c.advanced_text
                        WHEN coalesce(btrim(c.advanced_text), '') <> '' THEN c.advanced_text
                        ELSE wk.topic_desc
                    END)::character varying AS topic_desc,
                    wk.native_vector,
                    CASE
                        WHEN coalesce(btrim(wk.knowledge_class), '') <> '' AND coalesce(btrim(c.advanced_tags), '') <> '' THEN wk.knowledge_class || ', ' || c.advanced_tags
                        WHEN coalesce(btrim(c.advanced_tags), '') <> '' THEN c.advanced_tags
                        ELSE wk.knowledge_class
                    END AS knowledge_class,
                    CASE
                        WHEN coalesce(btrim(wk.topic_desc_basic), '') <> '' AND coalesce(btrim(c.basic_text), '') <> '' THEN wk.topic_desc_basic || E'\n\n' || c.basic_text
                        WHEN coalesce(btrim(c.basic_text), '') <> '' THEN c.basic_text
                        ELSE wk.topic_desc_basic
                    END AS topic_desc_basic,
                    CASE
                        WHEN coalesce(btrim(wk.knowledge_class_basic), '') <> '' AND coalesce(btrim(c.basic_tags), '') <> '' THEN wk.knowledge_class_basic || ', ' || c.basic_tags
                        WHEN coalesce(btrim(c.basic_tags), '') <> '' THEN c.basic_tags
                        ELSE wk.knowledge_class_basic
                    END AS knowledge_class_basic,
                    coalesce(NULLIF(btrim(c.tags), ''), wk.tags) AS tags,
                    coalesce(NULLIF(btrim(c.category), ''), wk.category) AS category,
                    wk.source_kind,
                    wk.catalog_id,
                    wk.catalog_version,
                    wk.content_hash,
                    wk.is_active,
                    wk.created_at,
                    GREATEST(wk.updated_at, coalesce(c.updated_at AT TIME ZONE 'UTC', wk.updated_at)) AS updated_at,
                    1 AS priority
                  FROM public.core_worldknowledge_article wk
                  JOIN public.core_worldknowledge_catalog catalog
                    ON catalog.catalog_id = wk.catalog_id
                   AND catalog.catalog_version = wk.catalog_version
                   AND catalog.is_active
                  LEFT JOIN public.core_worldknowledge_custom c
                    ON c.topic = wk.canonical_topic AND c.kind = 'addition'
                 WHERE wk.source_kind = 'factory' AND wk.is_active
            ),
            custom_only_rows AS (
                SELECT
                    (-abs(hashtext(c.topic))::bigint) AS entry_id,
                    c.topic::character varying AS topic,
                    coalesce(c.aliases, '')::text AS aliases,
                    c.topic::text AS canonical_topic,
                    c.advanced_text::character varying AS topic_desc,
                    NULL::tsvector AS native_vector,
                    c.advanced_tags::text AS knowledge_class,
                    c.basic_text::text AS topic_desc_basic,
                    c.basic_tags::text AS knowledge_class_basic,
                    c.tags::text AS tags,
                    c.category::text AS category,
                    'custom'::text AS source_kind,
                    NULL::text AS catalog_id,
                    NULL::text AS catalog_version,
                    NULL::character varying(64) AS content_hash,
                    TRUE AS is_active,
                    (c.created_at AT TIME ZONE 'UTC')::timestamp without time zone AS created_at,
                    (c.updated_at AT TIME ZONE 'UTC')::timestamp without time zone AS updated_at,
                    0 AS priority
                  FROM public.core_worldknowledge_custom c
                 WHERE c.kind = 'custom_only'
            ),
            legacy_custom_rows AS (
                SELECT
                    wk.entry_id,
                    wk.topic,
                    wk.aliases,
                    wk.canonical_topic,
                    wk.topic_desc,
                    wk.native_vector,
                    wk.knowledge_class,
                    wk.topic_desc_basic,
                    wk.knowledge_class_basic,
                    wk.tags,
                    wk.category,
                    wk.source_kind,
                    wk.catalog_id,
                    wk.catalog_version,
                    wk.content_hash,
                    wk.is_active,
                    wk.created_at,
                    wk.updated_at,
                    0 AS priority
                  FROM public.core_worldknowledge_article wk
                 WHERE wk.source_kind = 'custom' AND wk.is_active
            ),
            candidates AS (
                SELECT *,
                       row_number() OVER (PARTITION BY canonical_topic ORDER BY priority ASC, updated_at DESC, entry_id DESC) AS effective_rank
                  FROM (
                      SELECT * FROM factory_rows
                      UNION ALL
                      SELECT * FROM custom_only_rows
                      UNION ALL
                      SELECT * FROM legacy_custom_rows
                  ) combined
            )
            SELECT entry_id,
                   topic,
                   aliases,
                   canonical_topic,
                   topic_desc,
                   native_vector,
                   knowledge_class,
                   topic_desc_basic,
                   knowledge_class_basic,
                   tags,
                   category,
                   source_kind,
                   catalog_id,
                   catalog_version,
                   content_hash,
                   is_active,
                   created_at,
                   updated_at
              FROM candidates
             WHERE effective_rank = 1
            SQL);

        // 2b. Allow one active catalog version per catalog_id so primary and supplement packages can be active concurrently.
        $this->addSql('DROP INDEX IF EXISTS public.worldknowledge_one_active_catalog_idx');
        $this->addSql('CREATE UNIQUE INDEX worldknowledge_one_active_catalog_idx ON public.core_worldknowledge_catalog USING btree (catalog_id) WHERE is_active');

        // 3. Create singleton core_worldknowledge_catalog_state (with supplements jsonb) and backfill active catalog.
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_catalog_state (
                id smallint NOT NULL,
                catalog_id text,
                catalog_version text,
                articles_sha256 character varying(64),
                manifest_sha256 character varying(64),
                row_count integer,
                imported_at timestamp(6) with time zone,
                supplements jsonb NOT NULL DEFAULT '{}'::jsonb,
                CONSTRAINT core_worldknowledge_catalog_state_pkey PRIMARY KEY (id),
                CONSTRAINT core_worldknowledge_catalog_state_single_check CHECK (id = 1),
                CONSTRAINT core_worldknowledge_catalog_state_supplements_check CHECK (jsonb_typeof(supplements) = 'object')
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO public.core_worldknowledge_catalog_state (
                id, catalog_id, catalog_version, articles_sha256, manifest_sha256, row_count, imported_at, supplements
            )
            VALUES (1, NULL, NULL, NULL, NULL, NULL, NULL, '{}'::jsonb)
            ON CONFLICT (id) DO NOTHING
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE public.core_worldknowledge_catalog_state s
               SET catalog_id = c.catalog_id,
                   catalog_version = c.catalog_version,
                   articles_sha256 = c.checksum_sha256,
                   manifest_sha256 = encode(sha256(convert_to(c.manifest::text, 'UTF8')), 'hex'),
                   row_count = c.row_count,
                   imported_at = coalesce(c.activated_at, c.installed_at) AT TIME ZONE 'UTC'
              FROM (
                  SELECT catalog_id, catalog_version, checksum_sha256, manifest, row_count, activated_at, installed_at
                    FROM public.core_worldknowledge_catalog
                   WHERE is_active
                   ORDER BY activated_at DESC NULLS LAST, installed_at DESC
                   LIMIT 1
              ) c
             WHERE s.id = 1 AND s.catalog_version IS NULL
            SQL);

        // 4. Create core_worldknowledge_subject and core_worldknowledge_reader_tags.
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_subject (
                plugin text NOT NULL,
                formid character varying(8) NOT NULL,
                topic text NOT NULL,
                origin text NOT NULL DEFAULT 'package',
                catalog_version text NOT NULL,
                created_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT core_worldknowledge_subject_pkey PRIMARY KEY (plugin, formid),
                CONSTRAINT core_worldknowledge_subject_formid_check CHECK ((formid)::text ~ '^[0-9A-F]{8}$'::text),
                CONSTRAINT core_worldknowledge_subject_origin_check CHECK (origin = 'package'::text),
                CONSTRAINT core_worldknowledge_subject_plugin_check CHECK ((plugin <> ''::text) AND (plugin = lower(plugin)))
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_subject_topic_idx ON public.core_worldknowledge_subject USING btree (topic)');

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_reader_tags (
                topic text NOT NULL,
                tags text NOT NULL,
                catalog_version text NOT NULL,
                created_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT core_worldknowledge_reader_tags_pkey PRIMARY KEY (topic)
            )
            SQL);

        // 5. Create dynamic update, update_rule, gameplay_state, and gameplay_contact tables.
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_update (
                update_id bigserial NOT NULL,
                playthrough_id text NOT NULL,
                milestone_id bigint,
                gamets bigint NOT NULL,
                gametm bigint NOT NULL DEFAULT 0,
                topic text NOT NULL,
                basic_text text,
                basic_tags text,
                advanced_text text,
                advanced_tags text,
                source text NOT NULL,
                rule_id text,
                append_index smallint NOT NULL DEFAULT 0,
                status text NOT NULL DEFAULT 'active',
                provenance jsonb NOT NULL DEFAULT '{}'::jsonb,
                created_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                gameplay_kind text,
                audience_tags text,
                parent_update_id bigint,
                source_event_id bigint,
                expires_gamets bigint,
                CONSTRAINT core_worldknowledge_update_pkey PRIMARY KEY (update_id),
                CONSTRAINT core_worldknowledge_update_milestone_fk FOREIGN KEY (milestone_id) REFERENCES public.core_quest_milestone (id) ON DELETE CASCADE,
                CONSTRAINT core_worldknowledge_update_parent_fk FOREIGN KEY (parent_update_id) REFERENCES public.core_worldknowledge_update (update_id) ON DELETE CASCADE,
                CONSTRAINT core_worldknowledge_update_event_fk FOREIGN KEY (source_event_id) REFERENCES public.core_context_event (rowid) ON DELETE CASCADE,
                CONSTRAINT core_worldknowledge_update_content CHECK (
                    (COALESCE(basic_text, basic_tags, advanced_text, advanced_tags, audience_tags) IS NOT NULL)
                    OR ((gameplay_kind = 'renew'::text) AND (expires_gamets IS NOT NULL))
                ),
                CONSTRAINT core_worldknowledge_update_gameplay CHECK (
                    (
                        (source = 'gameplay'::text AND gameplay_kind = ANY (ARRAY['knows'::text, 'fact'::text, 'spread'::text, 'renew'::text]))
                        OR (source = 'manual'::text AND (gameplay_kind IS NULL OR gameplay_kind = 'fact'::text))
                        OR (source <> ALL (ARRAY['gameplay'::text, 'manual'::text]) AND gameplay_kind IS NULL)
                    )
                    AND (COALESCE((gameplay_kind = ANY (ARRAY['spread'::text, 'renew'::text])), false) = (parent_update_id IS NOT NULL))
                    AND ((gameplay_kind IS NOT NULL) OR ((audience_tags IS NULL) AND (source_event_id IS NULL)))
                ),
                CONSTRAINT core_worldknowledge_update_provenance CHECK (jsonb_typeof(provenance) = 'object'::text),
                CONSTRAINT core_worldknowledge_update_rule CHECK ((source = 'rule'::text) = ((rule_id IS NOT NULL) AND (milestone_id IS NOT NULL))),
                CONSTRAINT core_worldknowledge_update_source CHECK (source = ANY (ARRAY['rule'::text, 'manual'::text, 'model'::text, 'gameplay'::text])),
                CONSTRAINT core_worldknowledge_update_status CHECK (status = ANY (ARRAY['active'::text, 'suppressed'::text, 'pending'::text])),
                CONSTRAINT core_worldknowledge_update_time CHECK ((gamets >= 0) AND (gametm >= 0))
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_update_event_idx ON public.core_worldknowledge_update USING btree (source_event_id) WHERE (source_event_id IS NOT NULL)');
        $this->addSql("CREATE INDEX IF NOT EXISTS core_worldknowledge_update_fact_idx ON public.core_worldknowledge_update USING btree (playthrough_id, gamets) WHERE ((gameplay_kind = 'fact'::text) AND (status = 'active'::text))");
        $this->addSql("CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_update_knows_key ON public.core_worldknowledge_update USING btree (playthrough_id, topic, COALESCE(basic_tags, ''::text), COALESCE(advanced_tags, ''::text)) WHERE (gameplay_kind = 'knows'::text)");
        $this->addSql("CREATE INDEX IF NOT EXISTS core_worldknowledge_update_lifetime_idx ON public.core_worldknowledge_update USING btree (playthrough_id, expires_gamets) WHERE ((expires_gamets IS NOT NULL) AND (status = 'active'::text))");
        $this->addSql("CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_update_renew_key ON public.core_worldknowledge_update USING btree (parent_update_id, ((gamets / 10000000))) WHERE (gameplay_kind = 'renew'::text)");
        $this->addSql("CREATE INDEX IF NOT EXISTS core_worldknowledge_update_renew_lookup_idx ON public.core_worldknowledge_update USING btree (playthrough_id, ((provenance ->> 'renew_key'::text))) WHERE ((gameplay_kind = 'fact'::text) AND jsonb_exists(provenance, 'renew_key'::text))");
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_update_rule_key ON public.core_worldknowledge_update USING btree (milestone_id, rule_id, append_index) WHERE (milestone_id IS NOT NULL)');
        $this->addSql("CREATE UNIQUE INDEX IF NOT EXISTS core_worldknowledge_update_spread_key ON public.core_worldknowledge_update USING btree (parent_update_id, ((provenance ->> 'step'::text))) WHERE (gameplay_kind = 'spread'::text)");
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_update_time_idx ON public.core_worldknowledge_update USING btree (playthrough_id, gamets)');
        $this->addSql("CREATE INDEX IF NOT EXISTS core_worldknowledge_update_topic_idx ON public.core_worldknowledge_update USING btree (playthrough_id, topic) WHERE (status = 'active'::text)");
        $this->addSql("CREATE INDEX IF NOT EXISTS core_worldknowledge_update_unjudged_idx ON public.core_worldknowledge_update USING btree (playthrough_id, update_id) WHERE ((gameplay_kind = 'fact'::text) AND (status = ANY (ARRAY['pending'::text, 'active'::text])) AND jsonb_exists(provenance, 'severity'::text) AND (NOT jsonb_exists(provenance, 'judge'::text)))");

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_update_rule (
                rule_id text NOT NULL,
                rule jsonb NOT NULL,
                status text NOT NULL DEFAULT 'active',
                origin text NOT NULL DEFAULT 'manual',
                created_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT core_worldknowledge_update_rule_pkey PRIMARY KEY (rule_id),
                CONSTRAINT core_worldknowledge_update_rule_object CHECK ((jsonb_typeof(rule) = 'object'::text) AND ((rule ->> 'id'::text) = rule_id)),
                CONSTRAINT core_worldknowledge_update_rule_origin CHECK (origin = ANY (ARRAY['manual'::text, 'import'::text])),
                CONSTRAINT core_worldknowledge_update_rule_status CHECK (status = ANY (ARRAY['active'::text, 'disabled'::text]))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_gameplay_state (
                playthrough_id text NOT NULL,
                last_event_id bigint NOT NULL DEFAULT 0,
                last_milestone_id bigint NOT NULL DEFAULT 0,
                last_relationship_change_id bigint NOT NULL DEFAULT 0,
                last_bgl_encounter_id bigint NOT NULL DEFAULT 0,
                last_bgl_letter_id bigint NOT NULL DEFAULT 0,
                last_party jsonb NOT NULL DEFAULT '[]'::jsonb,
                updated_at timestamp(6) with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT core_worldknowledge_gameplay_state_pkey PRIMARY KEY (playthrough_id),
                CONSTRAINT core_worldknowledge_gameplay_state_bgl_cursor CHECK ((last_bgl_encounter_id >= 0) AND (last_bgl_letter_id >= 0) AND (jsonb_typeof(last_party) = 'array'::text)),
                CONSTRAINT core_worldknowledge_gameplay_state_cursor CHECK ((last_event_id >= 0) AND (last_milestone_id >= 0) AND (last_relationship_change_id >= 0))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_gameplay_contact (
                playthrough_id text NOT NULL,
                a_character_id integer NOT NULL,
                b_character_id integer NOT NULL,
                kind text NOT NULL,
                game_day bigint NOT NULL,
                source_event_id bigint NOT NULL,
                CONSTRAINT core_worldknowledge_gameplay_contact_pkey PRIMARY KEY (playthrough_id, a_character_id, b_character_id, kind, game_day),
                CONSTRAINT core_worldknowledge_gameplay_contact_event_fk FOREIGN KEY (source_event_id) REFERENCES public.core_context_event (rowid) ON DELETE CASCADE,
                CONSTRAINT core_worldknowledge_gameplay_contact_day CHECK (game_day >= 0),
                CONSTRAINT core_worldknowledge_gameplay_contact_kind CHECK (kind = ANY (ARRAY['talk'::text, 'party'::text])),
                CONSTRAINT core_worldknowledge_gameplay_contact_pair CHECK ((a_character_id > 0) AND (a_character_id < b_character_id))
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_gameplay_contact_event_idx ON public.core_worldknowledge_gameplay_contact USING btree (source_event_id)');

        // 6. Upgrade core_worldknowledge_audit to bounded 1,000-slot request_id-correlated ring buffer.
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_audit
                ADD COLUMN IF NOT EXISTS slot smallint,
                ADD COLUMN IF NOT EXISTS request_id uuid,
                ADD COLUMN IF NOT EXISTS routing_outcome character varying(20) NOT NULL DEFAULT 'not_attempted',
                ADD COLUMN IF NOT EXISTS topics jsonb NOT NULL DEFAULT '[]'::jsonb
            SQL);
        // Remove pre-upgrade legacy audit rows (unslotted PII rows outside the request_id ring) before enforcing slot NOT NULL.
        $this->addSql('DELETE FROM public.core_worldknowledge_audit WHERE slot IS NULL');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit ALTER COLUMN slot SET NOT NULL');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_slot_check');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_slot_key');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_routing_check');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_topics_check');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS worldknowledge_audit_status_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_audit
                ADD CONSTRAINT core_worldknowledge_audit_slot_check CHECK (slot >= 0 AND slot <= 999),
                ADD CONSTRAINT core_worldknowledge_audit_slot_key UNIQUE (slot),
                ADD CONSTRAINT core_worldknowledge_audit_routing_check CHECK (routing_outcome IN (
                    'not_attempted', 'native', 'no_connector', 'no_shortlist', 'no_match',
                    'none', 'routed', 'failed', 'error', 'timeout'
                )),
                ADD CONSTRAINT core_worldknowledge_audit_topics_check CHECK (jsonb_typeof(topics) = 'array' AND jsonb_array_length(topics) <= 200),
                ADD CONSTRAINT worldknowledge_audit_status_check CHECK (status = ANY (ARRAY[
                    'ok'::text, 'catalog_missing'::text,
                    'grounded'::text, 'no_match'::text, 'fallback_succeeded'::text, 'fallback_unresolved'::text,
                    'fallback_failed'::text, 'fallback_disabled'::text, 'fallback_unconfigured'::text,
                    'disabled'::text, 'ineligible'::text, 'unavailable'::text, 'not_run'::text, 'legacy'::text
                ]))
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS core_worldknowledge_audit_request_idx ON public.core_worldknowledge_audit USING btree (request_id, audit_id DESC) WHERE (request_id IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        // Preserve every authored row in core_worldknowledge_custom before dropping the table:
        // reactivate & sync any modified legacy rows and upsert all post-upgrade manual/import rows into core_worldknowledge_article.
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF to_regclass('public.core_worldknowledge_custom') IS NOT NULL THEN
                    UPDATE public.core_worldknowledge_article a
                       SET is_active = TRUE,
                           aliases = COALESCE(c.aliases, a.aliases, ''),
                           topic_desc = c.advanced_text,
                           knowledge_class = c.advanced_tags,
                           topic_desc_basic = c.basic_text,
                           knowledge_class_basic = c.basic_tags,
                           tags = COALESCE(c.tags, a.tags),
                           category = COALESCE(c.category, a.category),
                           native_vector = setweight(to_tsvector('simple', coalesce(a.topic, '')), 'A')
                               || setweight(to_tsvector('simple', coalesce(COALESCE(c.aliases, a.aliases, ''), '')), 'A')
                               || setweight(to_tsvector('simple', coalesce(c.advanced_text, '')), 'B')
                               || setweight(to_tsvector('simple', coalesce(c.basic_text, '')), 'C'),
                           updated_at = GREATEST(a.updated_at, (c.updated_at AT TIME ZONE 'UTC')::timestamp without time zone)
                      FROM public.core_worldknowledge_custom c
                     WHERE a.source_kind = 'custom' AND NOT a.is_active
                       AND c.source = 'legacy'
                       AND (c.provenance ->> 'legacy_entry_id') = a.entry_id::text
                       AND NOT EXISTS (
                           SELECT 1
                             FROM public.core_worldknowledge_article other
                            WHERE other.source_kind = 'custom' AND other.is_active
                              AND other.canonical_topic = a.canonical_topic
                       );

                    INSERT INTO public.core_worldknowledge_article (
                        topic, aliases, canonical_topic, topic_desc, knowledge_class,
                        topic_desc_basic, knowledge_class_basic, tags, category,
                        source_kind, catalog_id, catalog_version, is_active,
                        created_at, updated_at, native_vector
                    )
                    SELECT
                        c.topic,
                        coalesce(c.aliases, ''),
                        c.topic,
                        c.advanced_text,
                        c.advanced_tags,
                        c.basic_text,
                        c.basic_tags,
                        c.tags,
                        c.category,
                        'custom',
                        NULL,
                        NULL,
                        TRUE,
                        (c.created_at AT TIME ZONE 'UTC')::timestamp without time zone,
                        (c.updated_at AT TIME ZONE 'UTC')::timestamp without time zone,
                        setweight(to_tsvector('simple', coalesce(c.topic, '')), 'A')
                            || setweight(to_tsvector('simple', coalesce(c.aliases, '')), 'A')
                            || setweight(to_tsvector('simple', coalesce(c.advanced_text, '')), 'B')
                            || setweight(to_tsvector('simple', coalesce(c.basic_text, '')), 'C')
                      FROM public.core_worldknowledge_custom c
                     WHERE NOT EXISTS (
                         SELECT 1
                           FROM public.core_worldknowledge_article a
                          WHERE a.source_kind = 'custom' AND a.is_active
                            AND a.canonical_topic = c.topic
                     )
                    ON CONFLICT (canonical_topic) WHERE source_kind = 'custom' AND is_active
                    DO UPDATE SET
                        aliases = EXCLUDED.aliases,
                        topic_desc = EXCLUDED.topic_desc,
                        knowledge_class = EXCLUDED.knowledge_class,
                        topic_desc_basic = EXCLUDED.topic_desc_basic,
                        knowledge_class_basic = EXCLUDED.knowledge_class_basic,
                        tags = EXCLUDED.tags,
                        category = EXCLUDED.category,
                        native_vector = EXCLUDED.native_vector,
                        updated_at = EXCLUDED.updated_at;
                END IF;
            END $$
            SQL);

        // Restore original single-active-catalog unique index safely (keep only primary active if supplements were active).
        $this->addSql(<<<'SQL'
            UPDATE public.core_worldknowledge_catalog
               SET is_active = FALSE
             WHERE is_active
               AND (catalog_id, catalog_version) NOT IN (
                   SELECT catalog_id, catalog_version
                     FROM public.core_worldknowledge_catalog
                    WHERE is_active
                    ORDER BY (COALESCE(manifest ->> 'supplement', '') <> '') ASC, activated_at DESC NULLS LAST, installed_at DESC
                    LIMIT 1
               )
            SQL);
        $this->addSql('DROP INDEX IF EXISTS public.worldknowledge_one_active_catalog_idx');
        $this->addSql('CREATE UNIQUE INDEX worldknowledge_one_active_catalog_idx ON public.core_worldknowledge_catalog USING btree (is_active) WHERE is_active');

        // Restore original synth.worldknowledge_effective definition.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW synth.worldknowledge_effective AS
            WITH candidates AS (
                SELECT wk.topic,
                       wk.aliases,
                       wk.topic_desc,
                       wk.native_vector,
                       wk.knowledge_class,
                       wk.topic_desc_basic,
                       wk.knowledge_class_basic,
                       wk.tags,
                       wk.category,
                       wk.vector384,
                       wk.entry_id,
                       wk.canonical_topic,
                       wk.source_kind,
                       wk.catalog_id,
                       wk.catalog_version,
                       wk.content_hash,
                       wk.is_active,
                       wk.created_at,
                       wk.updated_at,
                       row_number() OVER (PARTITION BY wk.canonical_topic ORDER BY
                           CASE WHEN (wk.source_kind = 'custom'::text) THEN 0 ELSE 1 END,
                           wk.updated_at DESC, wk.entry_id DESC) AS effective_rank
                  FROM (public.core_worldknowledge_article wk
                    LEFT JOIN public.core_worldknowledge_catalog catalog
                      ON (((catalog.catalog_id = wk.catalog_id) AND (catalog.catalog_version = wk.catalog_version))))
                 WHERE (wk.is_active AND ((wk.source_kind = 'custom'::text) OR ((wk.source_kind = 'factory'::text) AND catalog.is_active)))
            )
            SELECT entry_id,
                   topic,
                   aliases,
                   canonical_topic,
                   topic_desc,
                   native_vector,
                   knowledge_class,
                   topic_desc_basic,
                   knowledge_class_basic,
                   tags,
                   category,
                   source_kind,
                   catalog_id,
                   catalog_version,
                   content_hash,
                   is_active,
                   created_at,
                   updated_at
              FROM candidates
             WHERE (effective_rank = 1)
            SQL);

        // Remove audit ring additions safely.
        $this->addSql('DROP INDEX IF EXISTS public.core_worldknowledge_audit_request_idx');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_slot_check');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_slot_key');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_routing_check');
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS core_worldknowledge_audit_topics_check');
        $this->addSql("UPDATE public.core_worldknowledge_audit SET status = 'no_match' WHERE status NOT IN ('grounded', 'no_match', 'fallback_succeeded', 'fallback_unresolved', 'fallback_failed', 'fallback_disabled', 'fallback_unconfigured', 'disabled', 'ineligible', 'unavailable', 'not_run', 'legacy')");
        $this->addSql('ALTER TABLE public.core_worldknowledge_audit DROP CONSTRAINT IF EXISTS worldknowledge_audit_status_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_audit
                ADD CONSTRAINT worldknowledge_audit_status_check CHECK (status = ANY (ARRAY[
                    'grounded'::text, 'no_match'::text, 'fallback_succeeded'::text, 'fallback_unresolved'::text,
                    'fallback_failed'::text, 'fallback_disabled'::text, 'fallback_unconfigured'::text,
                    'disabled'::text, 'ineligible'::text, 'unavailable'::text, 'not_run'::text, 'legacy'::text
                ]))
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_audit
                DROP COLUMN IF EXISTS slot,
                DROP COLUMN IF EXISTS request_id,
                DROP COLUMN IF EXISTS routing_outcome,
                DROP COLUMN IF EXISTS topics
            SQL);

        // Drop new Phase 2A tables in dependency order.
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_gameplay_contact');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_gameplay_state');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_update');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_update_rule');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_reader_tags');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_subject');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_catalog_state');
        $this->addSql('DROP TABLE IF EXISTS public.core_worldknowledge_custom');

        // Remove added columns on core_worldknowledge_article.
        $this->addSql('ALTER TABLE public.core_worldknowledge_article DROP CONSTRAINT IF EXISTS core_worldknowledge_article_row_sha256_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_worldknowledge_article
                DROP COLUMN IF EXISTS retrieval_phrases,
                DROP COLUMN IF EXISTS row_sha256
            SQL);
    }
}

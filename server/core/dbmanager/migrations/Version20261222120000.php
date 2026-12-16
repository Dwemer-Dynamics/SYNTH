<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind narrator offers to checkpoints and store optional playthrough conversation settings';
    }

    public static function statements(): array
    {
        return [
            <<<'SQL'
            DO $upgrade$
            BEGIN
                LOCK TABLE public.core_narrator_offer, public.core_narrator_lane_head IN ACCESS EXCLUSIVE MODE;
                IF NOT EXISTS (
                    SELECT 1 FROM pg_attribute WHERE NOT attisdropped AND (
                        (attrelid = 'public.core_narrator_offer'::regclass AND attname IN ('target_state_id', 'switch_selection'))
                        OR (attrelid = 'public.core_narrator_lane_head'::regclass AND attname IN ('invitation', 'superseded')))
                ) AND to_regclass('public.core_narrator_conversation') IS NULL THEN
                    ALTER TABLE public.core_narrator_offer ADD COLUMN target_state_id bigint,
                        ADD COLUMN switch_selection boolean NOT NULL DEFAULT false;
                    ALTER TABLE public.core_narrator_lane_head ADD COLUMN invitation jsonb,
                        ADD COLUMN superseded boolean NOT NULL DEFAULT false;
                    CREATE TABLE public.core_narrator_conversation (
                        playthrough_id text PRIMARY KEY, revision bigint NOT NULL, preferences jsonb NOT NULL
                    );

                    -- Unbound offers predate checkpoint selection. Never replay this cleanup on retained data.
                    UPDATE public.core_narrator_offer SET state = 'expired', decided_at = now()
                    WHERE state = 'pending' AND target_state_id IS NULL;

                    -- A missing opening or tied newest capture cannot identify a safe owner.
                    WITH newest AS (
                        SELECT h.playthrough_id, h.session_id, h.generation, opened.received_at,
                               rank() OVER (PARTITION BY h.playthrough_id ORDER BY opened.received_at DESC NULLS FIRST) AS position,
                               count(*) OVER (PARTITION BY h.playthrough_id, opened.received_at) AS peers
                        FROM public.core_narrator_lane_head h
                        LEFT JOIN LATERAL (
                            SELECT c.received_at FROM public.core_narrator_context_state n
                            JOIN public.core_runtime_context c USING (session_id, generation, snapshot_sequence, playthrough_id)
                            WHERE n.session_id = h.session_id AND n.generation = h.generation AND n.playthrough_id = h.playthrough_id
                            ORDER BY n.snapshot_sequence LIMIT 1
                        ) opened ON true
                    )
                    UPDATE public.core_narrator_lane_head h SET superseded = true, invitation = NULL
                    WHERE NOT h.superseded AND NOT EXISTS (
                        SELECT 1 FROM newest n JOIN public.core_runtime_session r USING (session_id, playthrough_id)
                        WHERE n.position = 1 AND n.peers = 1 AND n.session_id = h.session_id AND n.generation = h.generation
                          AND n.received_at IS NOT NULL AND r.active_generation = n.generation AND r.state = 'active'
                    );
                    UPDATE public.core_request_execution e
                     SET state = 'cancelled', response_body = NULL, error_code = 'request_cancelled', completed_at = NOW()
                     FROM public.core_narrator_lane_head h
                     WHERE e.session_id = h.session_id AND e.generation = h.generation
                       AND e.event_type = 'narrator_turn'
                       AND ((h.superseded AND e.state IN ('claimed', 'streaming')) OR (e.state IN ('complete', 'failed') AND EXISTS (
                           SELECT 1 FROM public.core_narrator_pending_output p
                           WHERE p.session_id = e.session_id AND p.generation = e.generation
                             AND p.request_id = e.request_id AND p.turn_id = e.turn_id
                             AND p.playthrough_id = h.playthrough_id
                             AND (p.state = 'cancelled' OR (h.superseded AND p.state IN ('pending', 'generated')))
                       )));
                    UPDATE public.core_narrator_pending_output p SET state = 'cancelled', updated_at = NOW()
                     FROM public.core_narrator_lane_head h
                     WHERE h.superseded AND p.session_id = h.session_id AND p.generation = h.generation
                       AND p.playthrough_id = h.playthrough_id AND p.state IN ('pending', 'generated');
                END IF;

                -- Refuse partial or incompatible retained storage before advancing the ledger.
                IF EXISTS (
                    SELECT 1 FROM (VALUES
                        ('core_narrator_offer', 'target_state_id', 'bigint', false),
                        ('core_narrator_offer', 'switch_selection', 'boolean', true),
                        ('core_narrator_lane_head', 'invitation', 'jsonb', false),
                        ('core_narrator_lane_head', 'superseded', 'boolean', true),
                        ('core_narrator_conversation', 'playthrough_id', 'text', true),
                        ('core_narrator_conversation', 'revision', 'bigint', true),
                        ('core_narrator_conversation', 'preferences', 'jsonb', true)
                    ) AS expected(tbl, col, typ, required)
                    LEFT JOIN pg_class t ON t.oid = to_regclass('public.' || tbl)
                    LEFT JOIN pg_attribute a ON a.attrelid = t.oid AND a.attname = col AND NOT a.attisdropped
                    LEFT JOIN pg_attrdef d ON d.adrelid = t.oid AND d.adnum = a.attnum
                    WHERE a.attnum IS NULL OR t.relkind <> 'r' OR t.relpersistence <> 'p'
                       OR a.atttypid <> typ::regtype OR a.attnotnull <> required
                       OR a.attgenerated <> '' OR a.attidentity <> ''
                       OR pg_get_expr(d.adbin, d.adrelid) IS DISTINCT FROM CASE WHEN typ = 'boolean' THEN 'false' END
                       OR (a.atthasmissing AND (typ <> 'boolean' OR a.attmissingval::text <> '{f}'))
                ) OR NOT EXISTS (
                    SELECT 1 FROM pg_constraint WHERE conrelid = to_regclass('public.core_narrator_conversation')
                      AND conname = 'core_narrator_conversation_pkey' AND contype = 'p'
                      AND pg_get_constraintdef(oid) = 'PRIMARY KEY (playthrough_id)'
                ) THEN
                    RAISE EXCEPTION 'Incompatible narrator storage';
                END IF;

                -- A non-spoken receipt retires replay even on a retained lane. A failed generation has no receipt.
                UPDATE public.core_request_execution e
                   SET state = 'cancelled', response_body = NULL, error_code = 'request_cancelled', completed_at = NOW()
                  FROM public.core_narrator_pending_output p
                 WHERE p.session_id = e.session_id AND p.generation = e.generation
                   AND p.request_id = e.request_id AND p.turn_id = e.turn_id
                   AND p.state IN ('interrupted', 'failed') AND p.receipt_request_id IS NOT NULL
                   AND e.event_type = 'narrator_turn' AND e.state IN ('complete', 'failed');
            END $upgrade$
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // Keep settings when reverting the migration ledger.
    public function down(Schema $schema): void
    {
    }
}

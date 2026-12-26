<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Adds durable storage for Interact runs (core_interact_run) and their per-step receipts (core_interact_receipt).
final class Version00000000000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_interact_run and core_interact_receipt tables for Interact runs and free-text plans';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_interact_run (
                run_id uuid NOT NULL,
                request_id uuid NOT NULL,
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                composition_id text NOT NULL,
                composition_rev integer NOT NULL,
                target_rid character(8) NOT NULL,
                plan jsonb NOT NULL,
                created_at timestamp(6) with time zone NOT NULL,
                expires_at timestamp(6) with time zone NOT NULL,
                CONSTRAINT core_interact_run_pkey PRIMARY KEY (run_id),
                CONSTRAINT core_interact_run_request UNIQUE (session_id, request_id),
                CONSTRAINT core_interact_run_composition CHECK ((composition_id ~ '^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$'::text)),
                CONSTRAINT core_interact_run_rev CHECK (((composition_rev >= 1) AND (composition_rev <= 2147483647))),
                CONSTRAINT core_interact_run_target_rid CHECK (((target_rid ~ '^[0-9A-F]{8}$'::text) AND (target_rid <> '00000000'::bpchar)))
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX core_interact_run_playthrough_composition_created_idx
                ON public.core_interact_run USING btree (playthrough_id, composition_id, created_at)
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_interact_receipt (
                run_id uuid NOT NULL,
                steps jsonb NOT NULL,
                narration text NOT NULL,
                recorded_at timestamp(6) with time zone NOT NULL,
                CONSTRAINT core_interact_receipt_pkey PRIMARY KEY (run_id),
                CONSTRAINT core_interact_receipt_run_fk FOREIGN KEY (run_id)
                    REFERENCES public.core_interact_run(run_id) ON DELETE CASCADE
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_interact_receipt');
        $this->addSql('DROP TABLE IF EXISTS public.core_interact_run');
    }
}

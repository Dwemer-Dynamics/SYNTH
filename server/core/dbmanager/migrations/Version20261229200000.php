<?php

// Retain the exact ordered Auto Chat job through settlement and numeric replay.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229200000 extends AbstractMigration {
    public function getDescription(): string {
        return 'Bind an ordered Auto Chat message to one speech job';
    }

    // Keep job admission and queue writes out until the ledger transaction commits.
    private function requireUnmarkedJobs(): void {
        $this->addSql('LOCK TABLE public.core_worker_job IN SHARE ROW EXCLUSIVE MODE');
        $this->addSql('LOCK TABLE public.core_message_queue IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.core_worker_job
                           WHERE jsonb_exists(payload, 'autochat_message_id') OR jsonb_exists(payload, 'autochat_media_id')) THEN
                    RAISE EXCEPTION 'Reconcile retained Auto Chat jobs before changing the queue schema';
                END IF;
            END $$
            SQL);
    }

    // A lost ledger can leave the binding intact. Check it under both locks before adoption or removal.
    private function verifyBinding(): void {
        $this->addSql(<<<'SQL'
            DO $$
            DECLARE
                binding regclass := to_regclass('public.core_message_queue_autochat_job');
                slot smallint;
            BEGIN
                SELECT attnum INTO slot FROM pg_attribute
                 WHERE attrelid = 'public.core_message_queue'::regclass AND attname = 'autochat_job_id'
                   AND atttypid = 'pg_catalog.int8'::regtype AND NOT attisdropped AND NOT attnotnull
                   AND NOT atthasdef AND NOT atthasmissing AND attidentity = '' AND attgenerated = ''
                   AND attislocal AND attinhcount = 0;
                IF slot IS NULL THEN
                    RAISE EXCEPTION 'Auto Chat column already exists with incompatible definition or is missing';
                END IF;
                IF NOT EXISTS (
                    SELECT FROM pg_index WHERE indexrelid = binding AND indrelid = 'public.core_message_queue'::regclass
                      AND indisvalid AND indisready AND indislive AND indimmediate AND NOT indisreplident
                      AND pg_get_indexdef(indexrelid) =
                          'CREATE UNIQUE INDEX core_message_queue_autochat_job ON public.core_message_queue USING btree (autochat_job_id) WHERE (autochat_job_id IS NOT NULL)'
                ) THEN
                    RAISE EXCEPTION 'Unexpected Auto Chat index definition';
                END IF;
                IF EXISTS (
                    SELECT FROM pg_depend WHERE refclassid = 'pg_class'::regclass
                      AND refobjid = 'public.core_message_queue'::regclass AND refobjsubid = slot
                      AND NOT (classid = 'pg_class'::regclass AND objid = binding)
                ) THEN
                    RAISE EXCEPTION 'Unexpected Auto Chat column dependency';
                END IF;
            END $$
            SQL);
    }

    // Create only the complete pair on a clean predecessor. Never infer ownership from legacy rows.
    public function up(Schema $schema): void {
        $this->requireUnmarkedJobs();
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF to_regclass('public.core_message_queue_autochat_job') IS NULL AND NOT EXISTS (
                    SELECT FROM pg_attribute WHERE attrelid = 'public.core_message_queue'::regclass
                      AND attname = 'autochat_job_id' AND NOT attisdropped
                ) THEN
                    ALTER TABLE public.core_message_queue ADD COLUMN autochat_job_id bigint;
                    CREATE UNIQUE INDEX core_message_queue_autochat_job ON public.core_message_queue(autochat_job_id)
                     WHERE autochat_job_id IS NOT NULL;
                END IF;
            END $$
            SQL);
        $this->verifyBinding();
    }

    // Even acknowledged messages can outlive a purged job. Leave their identity intact.
    public function down(Schema $schema): void {
        $this->requireUnmarkedJobs();
        $this->verifyBinding();
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.core_message_queue WHERE autochat_job_id IS NOT NULL) THEN
                    RAISE EXCEPTION 'Reconcile retained Auto Chat bindings before downgrade';
                END IF;
            END $$
            SQL);
        $this->addSql('DROP INDEX public.core_message_queue_autochat_job');
        $this->addSql('ALTER TABLE public.core_message_queue DROP COLUMN autochat_job_id');
    }
}

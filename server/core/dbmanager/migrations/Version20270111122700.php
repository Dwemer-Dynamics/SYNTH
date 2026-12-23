<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270111122700 extends AbstractMigration {
    public function getDescription(): string {
        return 'Deduplicate identical frozen memory within the active world';
    }

    public function up(Schema $schema): void {
        // Private four-set snapshots never captured progress. Never infer it from another world.
        // Published history-only bookmarks have neither envelope.
        $this->addSql(<<<'SQL'
            DO $guard$
            BEGIN
                IF EXISTS (SELECT 1 FROM public.core_timeline_archive a,
                    LATERAL (VALUES (a.world_state), (a.natural_state)) AS v(envelope)
                    WHERE envelope IS NOT NULL AND jsonb_typeof((envelope->>'state')::jsonb->'progress')
                        IS DISTINCT FROM 'object') THEN
                    RAISE EXCEPTION 'Incompatible private world snapshot. Restore the pre-world backup before upgrading.';
                END IF;
            END
            $guard$
            SQL);
        // Visible rows share a NULL discriminator. Each parked row keeps its own immutable batch ID.
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_memory_batch
                DROP CONSTRAINT memory_batches_actor_identity_id_source_hash_key,
                ADD COLUMN parked_batch_id bigint GENERATED ALWAYS AS (CASE WHEN history_hidden THEN id END) STORED,
                ADD CONSTRAINT memory_batches_actor_identity_id_source_hash_key
                    UNIQUE NULLS NOT DISTINCT (actor_identity_id, source_hash, parked_batch_id)
            SQL);
    }

    public function down(Schema $schema): void {
        throw new \RuntimeException('Restoring global uniqueness could discard independent world memories.');
    }
}

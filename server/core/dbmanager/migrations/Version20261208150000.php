<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The location catalog's sync state (chevo's core_location_catalog_state): one row, absent until the first export from the
// game reached its final batch. It keeps that export's id, how many game locations the catalog held then, and a SHA-256 of the
// sorted lower-cased plugin names the session had loaded, so an init with another plugin set is told to export again
// (docs/LOCATION-CATALOG.md, "Keeping the catalog in sync"). sync_requested_at throttles the in-session wake hint.
// Uses addSql() only, like every migration here, and every statement is idempotent.
final class Version20261208150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_location_catalog_state for the location catalog sync verdict';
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
            CREATE TABLE IF NOT EXISTS public.core_location_catalog_state (
                id smallint NOT NULL DEFAULT 1,
                export_id text,
                load_order_fingerprint char(64),
                game_locations integer NOT NULL DEFAULT 0,
                last_full_export_at timestamptz,
                sync_requested_at timestamptz,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_location_catalog_state_pkey PRIMARY KEY (id),
                CONSTRAINT core_location_catalog_state_singleton_check CHECK (id = 1),
                CONSTRAINT core_location_catalog_state_export_check CHECK (export_id IS NULL OR length(export_id) BETWEEN 1 AND 128),
                CONSTRAINT core_location_catalog_state_fingerprint_check CHECK (load_order_fingerprint IS NULL OR load_order_fingerprint ~ '^[0-9a-f]{64}$'),
                CONSTRAINT core_location_catalog_state_count_check CHECK (game_locations >= 0)
            )
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

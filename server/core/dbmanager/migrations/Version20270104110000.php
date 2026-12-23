<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Game location overrides (managers/LocationManager/README.md, "Game location overrides"): the shown name, description and
// Hidden flag the player set for a game location on the Locations page. One global row per catalog location (the catalog is
// global), apart from core_location so a catalog re-sync never touches it. The row is never deleted by the page ("Use game
// values" writes it empty), so its revision only grows.
final class Version20270104110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_location_override, the shown name, description and Hidden flag of a game location';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_location_override (
                location_id bigint NOT NULL,
                shown_name varchar(80),
                description varchar(1000),
                hidden boolean NOT NULL DEFAULT false,
                revision bigint NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_location_override_pkey PRIMARY KEY (location_id),
                CONSTRAINT core_location_override_location_fkey FOREIGN KEY (location_id)
                    REFERENCES public.core_location (location_id) ON DELETE CASCADE,
                CONSTRAINT core_location_override_shown_name_check
                    CHECK (shown_name IS NULL OR (length(btrim(shown_name)) >= 1 AND shown_name !~ '[[:cntrl:]]')),
                CONSTRAINT core_location_override_description_check CHECK (description IS NULL OR length(btrim(description)) >= 1),
                CONSTRAINT core_location_override_revision_check CHECK (revision >= 1)
            )
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

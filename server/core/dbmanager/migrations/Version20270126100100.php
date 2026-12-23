<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Shared places (managers/LocationManager/LocationPlaces), CHIM 4's "Custom (Shared)" locations: places the player named for
// every save. A table of their own, because a timeline bookmark saves and restores core_location_place for its playthrough and
// must not touch them. place_id comes from core_location_place's sequence, so an id names one place across both tables.
// Additive: one empty table.
final class Version20270126100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_location_place_shared (places the player named for every save)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_location_place_shared (
                place_id bigint NOT NULL,
                name text NOT NULL,
                description text,
                tags jsonb NOT NULL DEFAULT '[]'::jsonb,
                map_worldspace_id integer NOT NULL,
                map_x double precision NOT NULL,
                map_y double precision NOT NULL,
                radius double precision NOT NULL DEFAULT 2048,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_location_place_shared_pkey PRIMARY KEY (place_id),
                CONSTRAINT core_location_place_shared_map_fkey FOREIGN KEY (map_worldspace_id)
                    REFERENCES public.core_worldspace (worldspace_id) ON DELETE CASCADE,
                CONSTRAINT core_location_place_shared_name_check CHECK (length(name) BETWEEN 1 AND 80 AND name !~ '[[:cntrl:]]'),
                CONSTRAINT core_location_place_shared_description_check CHECK (description IS NULL OR length(description) <= 1000),
                CONSTRAINT core_location_place_shared_tags_check CHECK (jsonb_typeof(tags) = 'array' AND jsonb_array_length(tags) <= 12),
                CONSTRAINT core_location_place_shared_position_check CHECK (NOT (map_x = 0 AND map_y = 0)
                    AND abs(map_x) <= 1000000 AND abs(map_y) <= 1000000),
                CONSTRAINT core_location_place_shared_radius_check CHECK (radius BETWEEN 256 AND 20000)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS core_location_place_shared_name_key ON public.core_location_place_shared (lower(name))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_location_place_shared');
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Named places (managers/LocationManager/LocationPlaces), CHIM 4's player-kind custom locations in SYNTH's shape.
//
// core_location_place keeps the outdoor spots the player named from the Locations page ("Red Rocket Camp", "Home"). Each
// place belongs to one playthrough (not to a save) and has a centre on a map worldspace (map_x, map_y, in that map's game
// units) and a radius in game units (256 to 20000, default 2048). A name is unique per playthrough, case-insensitively.
// The DAO caps a playthrough at 64 places. core_location is not reused: it holds the game's own locations only (kind
// 'game', plugin and base id required and unique).
//
// Created only when missing, so a fresh install and an upgrade both get it empty. Uses addSql() only, like every migration
// here.
final class Version20270103100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_location_place (places the player named)';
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
            CREATE TABLE IF NOT EXISTS public.core_location_place (
                place_id bigint GENERATED ALWAYS AS IDENTITY,
                playthrough_id text NOT NULL,
                name text NOT NULL,
                description text,
                tags jsonb NOT NULL DEFAULT '[]'::jsonb,
                map_worldspace_id integer NOT NULL,
                map_x double precision NOT NULL,
                map_y double precision NOT NULL,
                radius double precision NOT NULL DEFAULT 2048,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_location_place_pkey PRIMARY KEY (place_id),
                CONSTRAINT core_location_place_map_fkey FOREIGN KEY (map_worldspace_id)
                    REFERENCES public.core_worldspace (worldspace_id) ON DELETE CASCADE,
                CONSTRAINT core_location_place_playthrough_check CHECK (length(playthrough_id) BETWEEN 1 AND 128),
                CONSTRAINT core_location_place_name_check CHECK (length(name) BETWEEN 1 AND 80 AND name !~ '[[:cntrl:]]'),
                CONSTRAINT core_location_place_description_check CHECK (description IS NULL OR length(description) <= 1000),
                CONSTRAINT core_location_place_tags_check CHECK (jsonb_typeof(tags) = 'array' AND jsonb_array_length(tags) <= 12),
                CONSTRAINT core_location_place_position_check CHECK (NOT (map_x = 0 AND map_y = 0)
                    AND abs(map_x) <= 1000000 AND abs(map_y) <= 1000000),
                CONSTRAINT core_location_place_radius_check CHECK (radius BETWEEN 256 AND 20000)
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_location_place_name_key ON public.core_location_place (playthrough_id, lower(name))',
            'CREATE INDEX IF NOT EXISTS core_location_place_map_idx ON public.core_location_place (playthrough_id, map_worldspace_id)',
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

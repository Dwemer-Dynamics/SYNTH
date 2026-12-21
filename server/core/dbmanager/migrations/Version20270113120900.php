<?php

// Automatic item descriptions (managers/LibraryManager/AutoItemDescriptions, workers/ItemDescriptions). The game reports
// an item that has no description with its own text and stats; the request waits in core_item_description_request until
// the worker asks the Small Background connector for a short description, which is stored in the custom layer with
// origin 'auto'. One request row per item key, so each item is described at most once; a failed one waits a day.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270113120900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow automatic item descriptions and queue the items that need one';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_item_description_custom DROP CONSTRAINT IF EXISTS core_item_description_custom_origin_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_item_description_custom ADD CONSTRAINT core_item_description_custom_origin_check
                CHECK (origin IN ('manual', 'import', 'game', 'picture', 'auto'))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_item_description_request (
                plugin text NOT NULL,
                baseid character varying(128) NOT NULL,
                name text NOT NULL,
                form_type text NOT NULL,
                game_data jsonb NOT NULL,
                state text NOT NULL DEFAULT 'queued',
                attempts integer NOT NULL DEFAULT 0,
                requested_at timestamptz NOT NULL DEFAULT now(),
                attempted_at timestamptz,
                retry_after timestamptz,
                CONSTRAINT core_item_description_request_pkey PRIMARY KEY (plugin, baseid),
                CONSTRAINT core_item_description_request_state_check CHECK (state IN ('queued', 'described', 'failed')),
                CONSTRAINT core_item_description_request_attempts_check CHECK (attempts >= 0),
                CONSTRAINT core_item_description_request_data_check CHECK (jsonb_typeof(game_data) = 'object')
            )
            SQL);
    }

    // Older servers read an unknown origin as authored text. Refuse while automatic rows exist; the queue table stays.
    public function down(Schema $schema): void
    {
        $this->addSql('LOCK TABLE public.core_item_description_custom IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.core_item_description_custom WHERE origin = 'auto') THEN
                    RAISE EXCEPTION 'Delete automatic item descriptions before downgrading';
                END IF;
            END $$
            SQL);
        $this->addSql('ALTER TABLE public.core_item_description_custom DROP CONSTRAINT IF EXISTS core_item_description_custom_origin_check');
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_item_description_custom ADD CONSTRAINT core_item_description_custom_origin_check
                CHECK (origin IN ('manual', 'import', 'game', 'picture'))
            SQL);
    }
}

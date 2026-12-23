<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270127100200 extends AbstractMigration
{
    /** Changes to the stock Interact recipes. NULL overrides are a reset; the revision only rises. */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_interact_composition (
                composition_id text PRIMARY KEY,
                revision bigint NOT NULL CHECK (revision BETWEEN 1 AND 65535),
                based_on_code_rev integer NOT NULL CHECK (based_on_code_rev BETWEEN 1 AND 32767),
                overrides jsonb CHECK (overrides IS NULL OR (jsonb_typeof(overrides) = 'object' AND octet_length(overrides::text) <= 12000)),
                updated_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_interact_composition');
    }
}

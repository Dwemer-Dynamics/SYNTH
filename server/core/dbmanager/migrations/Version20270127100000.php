<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270127100000 extends AbstractMigration
{
    /** Which gesture idles the owner switched away from their stock setting; donor_identity is the GestureCatalog cue. */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_gesture_variant_choice (
                donor_identity text PRIMARY KEY,
                enabled boolean NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_gesture_variant_choice');
    }
}

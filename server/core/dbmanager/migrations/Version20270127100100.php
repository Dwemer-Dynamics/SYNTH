<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270127100100 extends AbstractMigration
{
    /** Imported gestures: category is a GestureCatalog cue, mod a plugin file and animation the IDLE's FormID inside it. */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_gesture_clip (
                id text PRIMARY KEY,
                name text NOT NULL,
                category text NOT NULL,
                mod text NOT NULL,
                animation text NOT NULL,
                gender text NOT NULL CHECK (gender IN ('any', 'male', 'female')),
                enabled boolean NOT NULL
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_gesture_clip');
    }
}

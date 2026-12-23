<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Save points (CHIM 4 parity: Browse Save Points): the game time of every save the client reports, per playthrough. Saving
// again at the same game time refreshes the row. Saves made before this table are not known, so it starts empty. Additive.
final class Version20270125100100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_save_point (Browse Save Points)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_save_point (
                playthrough_id text NOT NULL,
                gamets bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                session_id text NOT NULL,
                generation bigint NOT NULL,
                PRIMARY KEY (playthrough_id, gamets)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_save_point');
    }
}

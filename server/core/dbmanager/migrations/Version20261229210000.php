<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The day markers of the daily rumor scan (workers/RumorScan): one row per playthrough and game day the scan read, with
// or without rumors. gamets is the game time of the day's last line, the time of its rumor facts too, so loading a save
// from before it removes both (GameplayLearning::rewind) and the day is read again. Created only when missing.
final class Version20261229210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_worldknowledge_rumor_scan (daily rumor scan markers)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_worldknowledge_rumor_scan (
                playthrough_id text NOT NULL,
                game_day bigint NOT NULL,
                gamets bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_worldknowledge_rumor_scan_pkey PRIMARY KEY (playthrough_id, game_day),
                CONSTRAINT core_worldknowledge_rumor_scan_time_check CHECK (game_day >= 0 AND gamets >= 0)
            )
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

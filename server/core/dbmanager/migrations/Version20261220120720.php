<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Legacy player_scenenote rows have no provable owner. Leave them untouched and start each playthrough empty.
final class Version20261220120720 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep one expiring player scene note per playthrough';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_player_scene_note (
                playthrough_id text PRIMARY KEY,
                data text NOT NULL,
                localts bigint NOT NULL,
                expires_at bigint NOT NULL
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

    // Reverting the ledger must not discard player notes.
    public function down(Schema $schema): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270109150000 extends AbstractMigration {
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_interact_transfer (
                session_id text NOT NULL,
                generation bigint NOT NULL,
                sequence bigint NOT NULL,
                binding jsonb NOT NULL,
                outcome jsonb,
                PRIMARY KEY (session_id, generation, sequence)
            )
            SQL);
    }

    // Preserve spent claims even if the client rolls back.
    public function down(Schema $schema): void {
    }
}

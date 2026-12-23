<?php

// Store the Player page's choice independently from NPC portraits and settings.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270108150001 extends AbstractMigration {
    /** Identify the change in the migration plan. */
    public function getDescription(): string {
        return 'Pin one gallery picture per player playthrough';
    }

    /** Removing a capture also clears its pin without removing the revision. */
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE public.core_player_portrait (
                playthrough_id text PRIMARY KEY,
                capture_row bigint REFERENCES public.core_visual_context(id) ON DELETE SET NULL,
                revision bigint NOT NULL
            )
            SQL);
    }

    /** The gallery and all original pictures survive rollback. */
    public function down(Schema $schema): void {
        $this->addSql('DROP TABLE public.core_player_portrait');
    }
}

<?php

/** Keep scripts separate so advancing one never changes a commitment's edit revision. */

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270109140000 extends AbstractMigration {
    /** Older installations have no saved definitions. */
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_npc_errand (
                task_id bigint NOT NULL REFERENCES public.core_npc_task(id) ON DELETE CASCADE,
                player_id bigint NOT NULL,
                script jsonb NOT NULL,
                PRIMARY KEY (task_id, player_id)
            )
            SQL);
    }

    /** Preserve user-authored plans across a rollback. */
    public function down(Schema $schema): void {
    }
}

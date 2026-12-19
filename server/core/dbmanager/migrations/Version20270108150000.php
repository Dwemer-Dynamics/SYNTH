<?php

// A detached archive has no runtime binding or foreign keys into mutable game history.
declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270108150000 extends AbstractMigration {
    /** Identify the archive in migration output. */
    public function getDescription(): string {
        return 'Store named timeline snapshots and independent inactive copies';
    }

    /** One committed review creates exactly one archive, even after a retry. */
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_timeline_archive (
                archive_id uuid PRIMARY KEY,
                source_scope text NOT NULL,
                snapshot_id uuid,
                label text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                entries jsonb NOT NULL
            )
            SQL);
    }

    /** Keep player archives on ledger rollback. */
    public function down(Schema $schema): void {
    }
}

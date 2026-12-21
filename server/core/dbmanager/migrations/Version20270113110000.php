<?php

// Record the content checksum of each shipped catalog pack, so install, update and restore re-import only changed packs.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270113110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the content checksum and sync time of each shipped catalog pack';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_catalog_version ADD COLUMN content_sha256 text, ADD COLUMN synced_at timestamptz');
    }

    /** The next sync re-imports every pack once, which is safe. */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.core_catalog_version DROP COLUMN content_sha256, DROP COLUMN synced_at');
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270115100000 extends AbstractMigration
{
    /** At most one active pending manual portrait per runtime, rejecting delayed retries of superseded captures. */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_portrait_upload (
                session_id text NOT NULL REFERENCES public.core_runtime_session(session_id) ON DELETE CASCADE,
                generation bigint NOT NULL,
                capture_id text NOT NULL,
                media_id text NOT NULL REFERENCES public.core_media_object(media_id) ON DELETE CASCADE,
                active boolean NOT NULL DEFAULT true,
                expires_at timestamptz NOT NULL,
                PRIMARY KEY (session_id, capture_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS core_portrait_upload_active_idx
                ON public.core_portrait_upload (session_id) WHERE active
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_portrait_upload');
    }
}

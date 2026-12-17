<?php

// Keep native profile edit ownership separate from runtime history and profile data.

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229170000 extends AbstractMigration {
    // No existing draft acquires ownership during upgrade.
    public function getDescription(): string {
        return 'Bind native profile edits to a single session negotiation';
    }

    // A lost ledger may leave the table behind. The migration owner checks its shape before commit.
    public function up(Schema $schema): void {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_native_profiles_edit (
                session_id text PRIMARY KEY REFERENCES public.core_runtime_session(session_id) ON DELETE CASCADE,
                nonce uuid NOT NULL
            )
            SQL);
    }

    // Downgrade revokes outstanding drafts. No profiles or session data live here.
    public function down(Schema $schema): void {
        $this->addSql('LOCK TABLE public.core_native_profiles_edit IN EXCLUSIVE MODE');
        $this->addSql('SET LOCAL row_security = off');
        $this->addSql('DELETE FROM public.core_native_profiles_edit');
    }
}

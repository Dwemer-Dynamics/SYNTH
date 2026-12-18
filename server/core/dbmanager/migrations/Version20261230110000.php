<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The private narrator's `/narrator read` position (managers/Narrator/PrivateNarratorManager): one row per playthrough and
// runtime session, naming the load (generation), the narrator, the readable, a SHA-256 of its text, the next line to read
// and whether the reading goes on, finished or was stopped. A changed text hash restarts the reading. Created only when
// missing.
final class Version20261230110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_narrator_reading (private narrator read-aloud position)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_narrator_reading (
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                definition_id text NOT NULL,
                readable_id bigint NOT NULL,
                text_sha256 text NOT NULL,
                cursor integer NOT NULL,
                status text NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_narrator_reading_pkey PRIMARY KEY (playthrough_id, session_id),
                CONSTRAINT core_narrator_reading_readable_fkey FOREIGN KEY (readable_id) REFERENCES public.core_readable(id) ON DELETE CASCADE,
                CONSTRAINT core_narrator_reading_position_check CHECK (generation > 0 AND cursor >= 0),
                CONSTRAINT core_narrator_reading_sha_check CHECK (text_sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT core_narrator_reading_status_check CHECK (status IN ('reading', 'finished', 'stopped'))
            )
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

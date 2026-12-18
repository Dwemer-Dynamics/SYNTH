<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Readables (managers/ReadingManager), chevo's core_book in SYNTH's shape: each Fallout 4 text the player read (a paper
// note, magazine, terminal entry, holotape title or, from mods, a book), stored once and shared by every playthrough.
// source and source_key identify it: a game text uses the plugin and plugin-local form id (and, for a terminal entry, its
// title), so a load order change finds the same row. Each read stays a reading_event history row that names the
// readable_id, so loading an earlier save removes later reads. core_companion_reading is the one readable an NPC is
// reading aloud in a playthrough, tied to the load (session and generation) that started it, with the passages read since
// the reader's last remark and the passages read in a row by automatic continuation. ON DELETE CASCADE drops a
// reading with its readable. SYNTH has no released install, so this migration is rebuilt in place rather than renamed by
// a later one. Uses addSql() only, like every migration here, and every statement is idempotent.
final class Version20261209190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_readable and core_companion_reading for notes, terminals, magazines and companion reading aloud';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    /** The statements of up(). */
    public static function statements(): array
    {
        return [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_readable (
                id bigserial NOT NULL,
                source text NOT NULL,
                source_key text NOT NULL,
                plugin text,
                base_id text,
                kind text NOT NULL,
                title text NOT NULL,
                content text NOT NULL,
                metadata jsonb NOT NULL DEFAULT '{}'::jsonb,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_readable_pkey PRIMARY KEY (id),
                CONSTRAINT core_readable_source_check CHECK (source IN ('game', 'dynamic')),
                CONSTRAINT core_readable_kind_check CHECK (kind IN ('note', 'magazine', 'terminal', 'holotape', 'book'))
            )
            SQL,
            'CREATE UNIQUE INDEX IF NOT EXISTS core_readable_source_idx ON public.core_readable (source, source_key)',
            'CREATE INDEX IF NOT EXISTS core_readable_title_idx ON public.core_readable (title)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_companion_reading (
                playthrough_id text NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                reader text NOT NULL,
                readable_id bigint NOT NULL,
                content_sha256 text NOT NULL,
                next_offset integer NOT NULL DEFAULT 0,
                passages_since_comment integer NOT NULL DEFAULT 0,
                auto_passages integer NOT NULL DEFAULT 0,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_companion_reading_pkey PRIMARY KEY (playthrough_id),
                CONSTRAINT core_companion_reading_readable_fkey FOREIGN KEY (readable_id) REFERENCES public.core_readable(id) ON DELETE CASCADE,
                CONSTRAINT core_companion_reading_offset_check CHECK (next_offset >= 0),
                CONSTRAINT core_companion_reading_counts_check CHECK (passages_since_comment >= 0 AND auto_passages >= 0)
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

    // As for the other migrations here, revertTo() removes only the ledger record; the tables stay.
    public function down(Schema $schema): void
    {
    }
}

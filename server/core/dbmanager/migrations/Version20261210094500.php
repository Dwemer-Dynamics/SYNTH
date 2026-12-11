<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// core_reply_rating holds the player's rating (1 to 5 stars and a note) of one recorded AI reply (a core_log row), set on
// the Roleplay page's AI Responses (managers/DialogueManager/ReplyReview). A rating goes with its reply: clearing the
// response log removes them too. Created only when missing, so a fresh install and an upgrade both get it empty.
// Uses addSql() only, like every migration here.
final class Version20261210094500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_reply_rating, the ratings of recorded AI replies';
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
            CREATE TABLE IF NOT EXISTS public.core_reply_rating (
                log_rowid bigint NOT NULL,
                score smallint NOT NULL,
                note text NOT NULL DEFAULT '',
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT core_reply_rating_pkey PRIMARY KEY (log_rowid),
                CONSTRAINT core_reply_rating_log_rowid_fkey FOREIGN KEY (log_rowid) REFERENCES public.core_log(rowid) ON DELETE CASCADE,
                CONSTRAINT core_reply_rating_score_check CHECK (score BETWEEN 1 AND 5),
                CONSTRAINT core_reply_rating_note_check CHECK (length(note) <= 2000)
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

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

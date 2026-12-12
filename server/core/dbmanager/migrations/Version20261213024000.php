<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Automatic private narrator lines (managers/Narrator/PrivateNarratorTriggers): the last line each trigger kind admitted
// for a playthrough. One row per playthrough and kind holds the runtime session generation and wall-clock time it fired,
// so a welcome is admitted once per loaded game and the other kinds keep their cooldowns across loads. Created only when
// missing, so a fresh install and an upgrade both get it empty. Uses addSql() only, like every migration here.
final class Version20261213024000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_narrator_trigger (automatic private narrator line cooldowns)';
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
            CREATE TABLE IF NOT EXISTS public.core_narrator_trigger (
                playthrough_id text NOT NULL,
                kind text NOT NULL,
                session_id text NOT NULL,
                generation bigint NOT NULL,
                fired_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_narrator_trigger_pkey PRIMARY KEY (playthrough_id, kind),
                CONSTRAINT core_narrator_trigger_kind_check CHECK (kind IN ('welcome', 'random', 'bored', 'quest', 'readable')),
                CONSTRAINT core_narrator_trigger_playthrough_check CHECK (playthrough_id ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$'),
                CONSTRAINT core_narrator_trigger_generation_check CHECK (generation > 0)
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

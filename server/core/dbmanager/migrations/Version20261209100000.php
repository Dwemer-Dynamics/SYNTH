<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Automatic first biographies (managers/CharacterManager/BiographyGenerator, workers/BiographyAutofill), chevo's
// core_npc_biography_generation in SYNTH's shape: one row per NPC the worker tried, with how many attempts failed in a
// row and when the next one may start, so one NPC whose answer keeps failing never holds back the others. A written
// biography is the NPC's own text in core_npc; this table keeps no copy of it. ON DELETE CASCADE drops the row with
// its NPC. Uses addSql() only, like every migration here, and every statement is idempotent.
final class Version20261209100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_npc_biography_generation for automatic first biographies';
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
            CREATE TABLE IF NOT EXISTS public.core_npc_biography_generation (
                npc_id integer NOT NULL,
                failures integer NOT NULL DEFAULT 0,
                last_attempt_at timestamptz,
                next_attempt_at timestamptz,
                last_error text,
                generated_at timestamptz,
                CONSTRAINT core_npc_biography_generation_pkey PRIMARY KEY (npc_id),
                CONSTRAINT core_npc_biography_generation_npc_fkey FOREIGN KEY (npc_id) REFERENCES public.core_npc(id) ON DELETE CASCADE,
                CONSTRAINT core_npc_biography_generation_failures_check CHECK (failures >= 0),
                CONSTRAINT core_npc_biography_generation_error_check CHECK (last_error IS NULL OR last_error ~ '^[a-z_]{1,64}$')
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

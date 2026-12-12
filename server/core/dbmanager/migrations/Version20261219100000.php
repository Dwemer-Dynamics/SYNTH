<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// NPC profile history and "Update now" (P13b, managers/CharacterManager/NpcProfileHistory and ProfileRefresh).
// core_npc_profile_revision keeps each change of an NPC's authored profile text: who made it (source), when, which
// fields changed and the profile before and after, so the NPC editor can revert to an earlier version. At most 30
// rows per NPC are kept. core_npc_profile_refresh_request holds one "Update now" per NPC until a game profile_refresh
// answers it. Both go with their NPC. Created only when missing, so a fresh install and an upgrade both get them empty.
// Uses addSql() only, like every migration here.
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_npc_profile_revision and core_npc_profile_refresh_request (NPC profile history and Update now)';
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
            CREATE TABLE IF NOT EXISTS public.core_npc_profile_revision (
                revision_id bigserial NOT NULL,
                npc_id integer NOT NULL,
                source text NOT NULL,
                changed_fields jsonb NOT NULL,
                before_profile jsonb NOT NULL,
                after_profile jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_npc_profile_revision_pkey PRIMARY KEY (revision_id),
                CONSTRAINT core_npc_profile_revision_npc_fkey FOREIGN KEY (npc_id) REFERENCES public.core_npc(id) ON DELETE CASCADE,
                CONSTRAINT core_npc_profile_revision_source_check CHECK (source IN ('web', 'revert', 'game', 'server')),
                CONSTRAINT core_npc_profile_revision_fields_check CHECK (jsonb_typeof(changed_fields) = 'array'),
                CONSTRAINT core_npc_profile_revision_before_check CHECK (jsonb_typeof(before_profile) = 'object'),
                CONSTRAINT core_npc_profile_revision_after_check CHECK (jsonb_typeof(after_profile) = 'object')
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS core_npc_profile_revision_npc_idx ON public.core_npc_profile_revision (npc_id, revision_id)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS public.core_npc_profile_refresh_request (
                npc_id integer NOT NULL,
                requested_at timestamptz NOT NULL DEFAULT now(),
                sent_at timestamptz,
                sent_request_id text,
                CONSTRAINT core_npc_profile_refresh_request_pkey PRIMARY KEY (npc_id),
                CONSTRAINT core_npc_profile_refresh_request_npc_fkey FOREIGN KEY (npc_id) REFERENCES public.core_npc(id) ON DELETE CASCADE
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

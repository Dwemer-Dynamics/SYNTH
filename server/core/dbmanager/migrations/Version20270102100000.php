<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Object NPCs (npc.object.v1, managers/NpcRegistration/ObjectNpcWire): the exact world item an object NPC is, as the
// talking-object binding {ref_plugin, ref_id, base_plugin, base_id}. Only object NPCs carry it; they are always scoped to
// their playthrough, and one item is at most one object NPC per playthrough. Existing rows are ordinary NPCs (NULL).
final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the object NPC binding to core_npc';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_npc
                ADD COLUMN IF NOT EXISTS object_binding jsonb,
                DROP CONSTRAINT IF EXISTS core_npc_object_binding_check,
                ADD CONSTRAINT core_npc_object_binding_check
                    CHECK (object_binding IS NULL OR (jsonb_typeof(object_binding) = 'object' AND scope_playthrough_id IS NOT NULL))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS core_npc_object_binding_key
                ON public.core_npc (scope_playthrough_id, object_binding) WHERE object_binding IS NOT NULL
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the column stays.
    public function down(Schema $schema): void
    {
    }
}

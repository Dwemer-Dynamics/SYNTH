<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Talking objects (docs/TALKING-OBJECTS.md): a narrator definition's scope (a private narrator or a talking object, fixed
// at creation) and an optional object hint, the object bindings a private narrator state carries beside its applied
// revisions and persona heads, and the state cause 'bind'. Existing definitions stay narrators and existing states have
// no bindings.
final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add talking-object scope, hint and state bindings to the private narrator tables';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_narrator_definition
                ADD COLUMN IF NOT EXISTS scope text DEFAULT 'narrator' NOT NULL,
                ADD COLUMN IF NOT EXISTS object_hint text,
                DROP CONSTRAINT IF EXISTS core_narrator_definition_scope_check,
                DROP CONSTRAINT IF EXISTS core_narrator_definition_object_hint_check,
                ADD CONSTRAINT core_narrator_definition_scope_check CHECK (scope IN ('narrator', 'object')),
                ADD CONSTRAINT core_narrator_definition_object_hint_check
                    CHECK (object_hint IS NULL OR char_length(object_hint) <= 200)
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_narrator_state
                ADD COLUMN IF NOT EXISTS objects jsonb DEFAULT '{}'::jsonb NOT NULL,
                DROP CONSTRAINT IF EXISTS core_narrator_state_objects_check,
                DROP CONSTRAINT IF EXISTS narrator_states_cause_check,
                ADD CONSTRAINT core_narrator_state_objects_check CHECK (jsonb_typeof(objects) = 'object'),
                ADD CONSTRAINT narrator_states_cause_check CHECK (cause IN ('select', 'input', 'reply', 'bind'))
            SQL);
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

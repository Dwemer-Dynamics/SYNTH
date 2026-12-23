<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Biographies and Descriptions (CHIM 4 parity: managers/LibraryManager/README.md). A biography now records where it came
// from, as descriptions already do: typed or copied in the editor (manual) or uploaded (import, shown as Custom). Nothing
// recorded that before, so existing biographies keep the import default. core_library_removed holds the owner's deleted
// biographies and descriptions as whole rows, so Restore can put them back. Additive: one column and one table.
final class Version20270126100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_npc_biography_template_custom.origin and core_library_removed (Recently Deleted)';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE public.core_npc_biography_template_custom ADD COLUMN IF NOT EXISTS origin text NOT NULL DEFAULT 'import'");
        $this->addSql('ALTER TABLE public.core_npc_biography_template_custom DROP CONSTRAINT IF EXISTS core_npc_biography_template_custom_origin_check');
        $this->addSql("ALTER TABLE public.core_npc_biography_template_custom
            ADD CONSTRAINT core_npc_biography_template_custom_origin_check CHECK (origin IN ('manual', 'import'))");
        $this->addSql("CREATE TABLE IF NOT EXISTS public.core_library_removed (
            library text NOT NULL,
            plugin text NOT NULL DEFAULT '',
            entry_key text NOT NULL,
            record jsonb NOT NULL,
            removed_at timestamp with time zone NOT NULL DEFAULT now(),
            CONSTRAINT core_library_removed_pkey PRIMARY KEY (library, plugin, entry_key),
            CONSTRAINT core_library_removed_library_check CHECK (library IN ('npcbio', 'items')),
            CONSTRAINT core_library_removed_record_check CHECK (jsonb_typeof(record) = 'object')
        )");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS public.core_library_removed');
        $this->addSql('ALTER TABLE public.core_npc_biography_template_custom DROP CONSTRAINT IF EXISTS core_npc_biography_template_custom_origin_check');
        $this->addSql('ALTER TABLE public.core_npc_biography_template_custom DROP COLUMN IF EXISTS origin');
    }
}

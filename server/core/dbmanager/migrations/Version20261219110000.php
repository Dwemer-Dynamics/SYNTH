<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// A load order change can reuse a runtime form ID. Keep every saved row with its recorded plugin.
final class Version20261219110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Scope remembered place names to the NPC origin plugin within each playthrough and form ID';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public static function statements(): array
    {
        return [
            'DROP INDEX public.core_npc_place_name_idx',
            'CREATE UNIQUE INDEX core_npc_place_name_idx ON public.core_npc_place '
                . '(playthrough_id, npc_form_id, lower(npc_plugin), lower(place_name))',
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // Ledger only. Restoring the old key could require deleting places belonging to different plugins.
    public function down(Schema $schema): void
    {
    }
}

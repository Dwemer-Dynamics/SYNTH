<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restrict item name searches to authored overrides and unshadowed stock';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW synth.combined_descriptions AS
            WITH authored AS (
                SELECT plugin, baseid, name, description FROM public.core_item_description_custom
                WHERE origin IN ('manual', 'import')
            )
            SELECT plugin, baseid, name, description FROM authored
            UNION ALL
            SELECT i.plugin, i.baseid, i.name, i.description FROM public.core_item_description i
            WHERE NOT EXISTS (SELECT 1 FROM authored c WHERE c.plugin = i.plugin AND c.baseid = i.baseid)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW synth.combined_descriptions AS
            SELECT c.plugin, c.baseid, c.name, c.description FROM public.core_item_description_custom c
            UNION ALL
            SELECT i.plugin, i.baseid, i.name, i.description FROM public.core_item_description i
            LEFT JOIN public.core_item_description_custom c ON i.plugin = c.plugin AND i.baseid = c.baseid
            WHERE c.baseid IS NULL
            SQL);
    }
}

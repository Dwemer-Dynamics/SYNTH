<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Protect existing custom item descriptions as authored and record future item text sources';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // Historical imports and edits are indistinguishable, including rows with no description.
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_item_description_custom
                ADD COLUMN IF NOT EXISTS origin text NOT NULL DEFAULT 'manual'
                CONSTRAINT core_item_description_custom_origin_check
                CHECK (origin IN ('manual', 'import', 'game', 'picture'))
            SQL);
    }

    // A replay must not accept an unrelated column or a weaker constraint.
    public function postUp(Schema $schema): void
    {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261227120000'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $this->abortIf($expected === [] || array_diff(
            [...$expected, 'table|public|core_item_description_custom|BASE TABLE'],
            $check->liveStructure($this->connection)
        ) !== [],
            'Item description sources do not match the migration.');
    }

    public function down(Schema $schema): void
    {
        // Older servers export and truncate the entire custom table. Never relabel generated rows as authored.
        $this->addSql('LOCK TABLE public.core_item_description_custom IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.core_item_description_custom
                           WHERE origin IS NULL OR origin NOT IN ('manual', 'import')) THEN
                    RAISE EXCEPTION 'Cannot downgrade while generated item descriptions exist';
                END IF;
            END $$
            SQL);
        // Ledger rollback retains the column and the distinction between manual and imported text.
    }
}

<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Synth\Core\Doctrine\SchemaCheck;

final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Archive paired game history and context for audited Events undo';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE public.core_event_removal
                DROP CONSTRAINT core_event_removal_channel_check,
                ADD COLUMN IF NOT EXISTS game_archive jsonb,
                ADD COLUMN IF NOT EXISTS invalidated_at timestamptz,
                ADD CONSTRAINT core_event_removal_channel_check CHECK (
                    (channel IN ('web','cli') AND game_archive IS NULL AND invalidated_at IS NULL)
                    OR (channel = 'game' AND remote_addr IS NULL AND event_rows = '[]'::jsonb
                        AND game_archive IS NOT NULL AND jsonb_typeof(game_archive) = 'array'
                        AND jsonb_array_length(game_archive) = event_count AND event_count <= 100)
                );
            SQL);
    }

    // A replay must not accept an unrelated column or a weaker constraint.
    public function postUp(Schema $schema): void
    {
        require_once dirname(__DIR__).'/SchemaCheck.php';
        $check = SchemaCheck::forTree();
        $entry = $check->loadManifest()['migrations']['Version20261228120000'] ?? [];
        $expected = $check->expectedStructure(['migrations' => [$entry]]);
        $this->abortIf(count($expected) !== 3 || array_diff(
            [...$expected, 'table|public|core_event_removal|BASE TABLE'], $check->liveStructure($this->connection)) !== [],
            'Game removal columns and constraint do not match the migration.');
    }

    public function down(Schema $schema): void
    {
        // Ledger rollback retains the schema. Older writers cannot safely manage paired archives.
        $this->addSql('LOCK TABLE public.core_event_removal IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT FROM public.core_event_removal WHERE channel = 'game'
                           OR game_archive IS NOT NULL OR invalidated_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'Cannot downgrade while paired game archives exist';
                END IF;
            END $$
            SQL);
    }
}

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

    // Older Events writers mark the archive before reading its empty event_rows.
    public const RESTORE_GUARD = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.synth_game_restore_guard() RETURNS trigger
        LANGUAGE plpgsql AS $guard$
        BEGIN
            IF OLD.channel = 'game' AND OLD.restored_at IS NULL AND NEW.restored_at IS NOT NULL THEN
                IF OLD.invalidated_at IS NOT NULL OR NEW.invalidated_at IS NOT NULL
                   OR NEW.game_archive IS DISTINCT FROM OLD.game_archive OR NOT (
                    SELECT count(DISTINCT h.id) = OLD.event_count AND count(DISTINCT e.rowid) = OLD.event_count
                    FROM jsonb_array_elements(OLD.game_archive) item
                    JOIN public.core_history_event h ON h.id = (item#>>'{history,id}')::bigint
                    JOIN public.core_context_event e ON e.rowid = h.eventlog_rowid
                    WHERE to_jsonb(h) = item->'history' AND to_jsonb(e) = h.event_payload
                      AND h.xmin = pg_current_xact_id()::xid AND e.xmin = pg_current_xact_id()::xid
                ) THEN
                    RAISE EXCEPTION 'Game undo requires exact paired restoration in this transaction';
                END IF;
            END IF;
            RETURN NEW;
        END
        $guard$
        SQL;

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
        $this->addSql(self::RESTORE_GUARD);
        $this->addSql('DROP TRIGGER IF EXISTS synth_game_restore_guard ON public.core_event_removal');
        $this->addSql('CREATE TRIGGER synth_game_restore_guard BEFORE UPDATE ON public.core_event_removal
            FOR EACH ROW EXECUTE FUNCTION public.synth_game_restore_guard()');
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

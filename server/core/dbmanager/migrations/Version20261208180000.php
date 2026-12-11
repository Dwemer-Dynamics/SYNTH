<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Runtime actors in production (docs/RUNTIME-ACTORS.md, sections 4.2 and 7):
// - core_context_event.context_metadata: a JSON object per event. Its `unresolved_references` key holds the references an
//   event named before their actor or plugin existed (DeferredReferences); they are resolved and removed when the actor
//   registers or the manifest adds the plugin. The partial GIN index serves only those pending lookups, so read paths and
//   admin pages never scan the event table for them.
// - core_plugin_manifest_revision.last_seen_at: when a manifest was last sent for its playthrough. A playthrough that goes
//   back to an earlier load order records no new revision (the hash is unique per playthrough), so "latest" must follow
//   this column, not the revision id.
// Uses addSql() only, like every migration here, and every statement is idempotent: a fresh install and an upgrade end
// in the same structure, and existing rows get '{}' and now().
final class Version20261208180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_context_event.context_metadata for deferred references and core_plugin_manifest_revision.last_seen_at';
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
            ALTER TABLE public.core_context_event ADD COLUMN IF NOT EXISTS context_metadata jsonb NOT NULL DEFAULT '{}'::jsonb
            SQL,
            <<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'public.core_context_event'::regclass
                               AND conname = 'core_context_event_context_metadata_check') THEN
                    ALTER TABLE public.core_context_event ADD CONSTRAINT core_context_event_context_metadata_check
                        CHECK (jsonb_typeof(context_metadata) = 'object');
                END IF;
            END
            $$
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS core_context_event_unresolved_idx ON public.core_context_event
                USING gin ((context_metadata -> 'unresolved_references') jsonb_path_ops)
                WHERE (context_metadata -> 'unresolved_references') IS NOT NULL
            SQL,
            <<<'SQL'
            ALTER TABLE public.core_plugin_manifest_revision ADD COLUMN IF NOT EXISTS last_seen_at timestamptz NOT NULL DEFAULT now()
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS core_plugin_manifest_revision_latest_idx ON public.core_plugin_manifest_revision
                USING btree (playthrough_id, last_seen_at DESC, id DESC)
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the columns stay.
    public function down(Schema $schema): void
    {
    }
}

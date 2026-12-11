<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// NPC perception (managers/ContextManager/NpcPerception, P21; chevo's core_npc_perception).
// - core_npc_perception keeps the newest cleaned eye-cone scan of one NPC per playthrough: what the game's
//   actor.perception read answered when that NPC was last asked for a reply. The <in_sight> prompt section shows a live
//   scan, or this row while it is at most NpcPerception::MAX_AGE_SECONDS old and from the same session. The key is the
//   playthrough, the NPC's form ID and its plugin in lower case; a newer scan replaces the row.
// Every statement is idempotent, so a re-run changes nothing. No existing row is touched.
final class Version20261209210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_npc_perception';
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
            CREATE TABLE IF NOT EXISTS public.core_npc_perception (
                playthrough_id text NOT NULL,
                actor_form_id text NOT NULL,
                actor_plugin text NOT NULL,
                session_id text NOT NULL,
                scan jsonb NOT NULL,
                observed_at timestamptz DEFAULT clock_timestamp() NOT NULL,
                CONSTRAINT core_npc_perception_pkey PRIMARY KEY (playthrough_id, actor_form_id, actor_plugin),
                CONSTRAINT core_npc_perception_playthrough_check CHECK (length(playthrough_id) BETWEEN 1 AND 128),
                CONSTRAINT core_npc_perception_form_check CHECK (actor_form_id ~ '^0x[0-9A-F]{8}$'),
                CONSTRAINT core_npc_perception_plugin_check CHECK (length(actor_plugin) BETWEEN 1 AND 255 AND actor_plugin = lower(actor_plugin)),
                CONSTRAINT core_npc_perception_session_check CHECK (length(session_id) BETWEEN 1 AND 128),
                CONSTRAINT core_npc_perception_scan_check CHECK (jsonb_typeof(scan) = 'object' AND octet_length(scan::text) <= 16384)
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

    // As for the other migrations here, revertTo() removes only the ledger record; the table stays.
    public function down(Schema $schema): void
    {
    }
}

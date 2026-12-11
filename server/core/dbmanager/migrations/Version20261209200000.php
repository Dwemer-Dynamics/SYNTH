<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// The MCP adapter (managers/McpAdapter):
// - core_mcp_access_policy holds the one installation-wide access mode of /api/v1/mcp (chevo's mcp_access_policy, named
//   by schema decision D2). Only bin/mcp-access.php writes it; settings, presets and imports cannot. No row means off, so
//   a fresh install and an upgrade both start with the endpoint switched off.
// - core_memory_edit_audit.channel also accepts 'mcp', so a memory an agent changed is recorded as such. The check is
//   dropped and added again, which is idempotent and leaves every existing row valid.
// Uses addSql() only, like every migration here.
final class Version20261209200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add core_mcp_access_policy and allow the mcp channel in core_memory_edit_audit';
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
            CREATE TABLE IF NOT EXISTS public.core_mcp_access_policy (
                policy_id smallint NOT NULL,
                access_mode text NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT core_mcp_access_policy_pkey PRIMARY KEY (policy_id),
                CONSTRAINT core_mcp_access_policy_single_check CHECK (policy_id = 1),
                CONSTRAINT core_mcp_access_policy_mode_check CHECK (access_mode IN ('off', 'read-only', 'read-write'))
            )
            SQL,
            <<<'SQL'
            ALTER TABLE public.core_memory_edit_audit DROP CONSTRAINT IF EXISTS core_memory_edit_audit_channel_check
            SQL,
            <<<'SQL'
            ALTER TABLE public.core_memory_edit_audit ADD CONSTRAINT core_memory_edit_audit_channel_check
                CHECK (channel IN ('web', 'cli', 'mcp'))
            SQL,
        ];
    }

    public function up(Schema $schema): void
    {
        foreach (self::statements() as $statement) {
            $this->addSql($statement);
        }
    }

    // As for the other migrations here, revertTo() removes only the ledger record; the table and the wider check stay.
    public function down(Schema $schema): void
    {
    }
}

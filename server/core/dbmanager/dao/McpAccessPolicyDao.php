<?php

// Reads and replaces the single row of core_mcp_access_policy, the installation-wide MCP access mode
// (managers/McpAdapter/McpPolicy). Only the local administrator command writes it.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use Synth\Core\Entities\Base\AbstractMcpAccessPolicy;

/** Finds and replaces the row of core_mcp_access_policy. */
final class McpAccessPolicyDao
{
    use UsesEntityManager;

    /** One row by its primary key, or null. */
    public function find(int|string $policyId): ?AbstractMcpAccessPolicy
    {
        return $this->fresh()->find(AbstractMcpAccessPolicy::class, $policyId);
    }

    /** The stored access mode, or null when no mode was ever set. */
    public function mode(): ?string
    {
        $mode = $this->connection()->fetchOne('SELECT access_mode FROM public.core_mcp_access_policy WHERE policy_id = 1');

        return is_string($mode) ? $mode : null;
    }

    /** Replaces the mode in one statement. */
    public function save(string $mode): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO public.core_mcp_access_policy (policy_id, access_mode, updated_at) VALUES (1, ?, now())
             ON CONFLICT (policy_id) DO UPDATE SET access_mode = EXCLUDED.access_mode, updated_at = EXCLUDED.updated_at',
            [$mode]
        );
    }
}

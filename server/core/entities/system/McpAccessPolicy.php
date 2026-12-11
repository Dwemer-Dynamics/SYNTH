<?php

// The installation-wide MCP access mode as managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\McpAccessPolicyDao;
use Synth\Core\Entities\Base\AbstractMcpAccessPolicy;

/** The row of core_mcp_access_policy: whether /api/v1/mcp is off, read-only or read-write. */
final class McpAccessPolicy extends AbstractMcpAccessPolicy
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractMcpAccessPolicy $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The stored access mode, or null when none was ever set. */
    public static function storedMode(): ?string
    {
        return McpAccessPolicyDao::current()->mode();
    }

    /** Replaces the stored access mode. */
    public static function saveMode(string $mode): void
    {
        McpAccessPolicyDao::current()->save($mode);
    }
}

<?php

declare(strict_types=1);

namespace Synth\Managers\McpAdapter;

use Synth\Core\Entities\System\McpAccessPolicy;

/** The installation-wide access mode of /api/v1/mcp, kept outside the settings and preset catalogs. */
enum McpPolicy: string
{
    case Off = 'off';
    case ReadOnly = 'read-only';
    case ReadWrite = 'read-write';

    /** Reads the installation policy for this request; no row, or a value it does not know, is off. */
    public static function read(): self
    {
        $mode = McpAccessPolicy::storedMode();

        return $mode === null ? self::Off : (self::tryFrom($mode) ?? self::Off);
    }

    /** Replaces the complete mode in one database write; only bin/mcp-access.php calls it. */
    public function save(): void
    {
        McpAccessPolicy::saveMode($this->value);
    }
}

<?php

// The NPCs' newest perception scans as the PipVision page reads them (core_npc_perception).

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcPerceptionDao;

/** What each NPC last had in front of its eyes. */
final class NpcPerceptionScan
{
    /** The newest scans of the save being played, or of the last scanned one. @return list<array{name: string, scan: string, scanned_at: string}> */
    public static function newest(int $limit): array
    {
        return NpcPerceptionDao::current()->newest($limit);
    }
}

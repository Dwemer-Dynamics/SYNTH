<?php

// The NPCs' newest perception scans as the PipVision page reads them, and their view pictures (core_npc_perception).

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

    /** When the view of an NPC scanned in $sessionId was last pictured, in game time; null without a scan. @return array{view_gamets: int|null}|null */
    public static function viewState(string $playthroughId, string $formId, string $plugin, string $sessionId): ?array
    {
        $row = NpcPerceptionDao::current()->viewState($playthroughId, $formId, $plugin, $sessionId);

        return $row === null ? null : ['view_gamets' => $row['view_gamets'] === null ? null : (int) $row['view_gamets']];
    }

    /** Stores what the picture of the NPC's view showed ('' when it could not be told). */
    public static function storeView(string $playthroughId, string $formId, string $plugin, string $sessionId, int $generation, int $gamets, string $text): void
    {
        NpcPerceptionDao::current()->storeView($playthroughId, $formId, $plugin, $sessionId, $generation, $gamets, $text);
    }

    /** The NPC's described view from this session and generation, at most $maxAgeSeconds old; '' without one. */
    public static function recentView(?object $db, string $playthroughId, string $formId, string $plugin, string $sessionId, int $generation, int $maxAgeSeconds): string
    {
        return NpcPerceptionDao::current($db)->recentView($playthroughId, $formId, $plugin, $sessionId, $generation, $maxAgeSeconds);
    }
}

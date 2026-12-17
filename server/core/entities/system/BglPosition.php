<?php

// Background Life position samples as managers write them (core_bgl_position). $db is the caller's legacy session when it
// has one; workers pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglPositionDao;

/** The raw position samples of roster NPCs, a bounded number each. */
final class BglPosition
{
    /** @param array<string, mixed> $sample one sample checked by BglTracker */
    public static function add(?object $db, string $playthroughId, string $npcFormId, int $gamets, array $sample, int $keep): void
    {
        BglPositionDao::current($db)->add($playthroughId, $npcFormId, $gamets, $sample, $keep);
    }

    /** @return array{interior: bool, x: float, y: float, z: float, cell_form_id: ?string, cell_plugin: ?string, worldspace_form_id: ?string, worldspace_plugin: ?string}|null */
    public static function newest(?object $db, string $playthroughId, string $npcFormId): ?array
    {
        return BglPositionDao::current($db)->newest($playthroughId, $npcFormId);
    }
}

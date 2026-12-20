<?php

// Background Life position samples as managers write them (core_bgl_position). $db is the caller's legacy session when it
// has one; workers pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglPositionDao;

/** The raw position samples of roster NPCs, a bounded number each. */
final class BglPosition
{
    /** Bind this read to the current receipt and roster. */
    public static function pin(string $session, string $playthrough, array $actors, bool $noWait = false): array {
        return BglPositionDao::current()->pin($session, $playthrough, $actors, $noWait);
    }

    /** Candidates only. The trade manager must still verify both sides of every transfer. */
    public static function merchantReceipts(string $session, string $playthrough, string $form, array $pin): array
    {
        return BglPositionDao::current()->merchantReceipts($session, $playthrough, $form, $pin);
    }

    /** Publish only while the entire original selection remains eligible. */
    public static function retain(string $session, string $playthrough, array $actors, array $pin, string $request,
        array $samples, int $keep): void {
        BglPositionDao::current()->retain($session, $playthrough, $actors, $pin, $request, $samples, $keep);
    }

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

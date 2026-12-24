<?php

// Background Life drive mode and caps economy as managers read and write them (core_bgl_npc_rule, core_bgl_activity). $db is
// the caller's legacy session when it has one; workers and the web API pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglActivityDao;

/** The player's rules per roster NPC, and what driven NPCs did off screen as the loaded save sees it. */
final class BglActivity
{
    /** @return array<string, array{drive: string, job: string, merchant: string}> by form id; NPCs without rules are absent */
    public static function rules(?object $db, string $playthroughId): array
    {
        return BglActivityDao::current($db)->rules($playthroughId);
    }

    /** @return array{drive: string, job: string, merchant: string} */
    public static function rule(?object $db, string $playthroughId, string $npcFormId): array
    {
        return BglActivityDao::current($db)->rule($playthroughId, $npcFormId);
    }

    public static function setRule(?object $db, string $playthroughId, string $npcFormId, string $drive, string $job, string $merchant): void
    {
        BglActivityDao::current($db)->setRule($playthroughId, $npcFormId, $drive, $job, $merchant);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{caps: int, goods: array<string, int>, busy: int}
     */
    public static function totals(?object $db, string $playthroughId, string $npcFormId, array $load, int $since): array
    {
        return BglActivityDao::current($db)->totals($playthroughId, $npcFormId, $load, $since);
    }

    /**
     * @param list<string> $purses
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, array{traded: int, net: int, suspended: bool}>
     */
    public static function tradeWindow(?object $db, string $playthroughId, array $purses, array $load, int $since): array
    {
        return BglActivityDao::current($db)->tradeWindow($playthroughId, $purses, $load, $since);
    }

    public static function lockEconomy(?object $db, string $playthroughId): void
    {
        BglActivityDao::current($db)->lockEconomy($playthroughId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public static function recent(?object $db, string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        return BglActivityDao::current($db)->recent($playthroughId, $npcFormId, $load, $since, $limit);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return list<array{id: int, action: string, gamets: int}>
     */
    public static function ownDone(?object $db, string $playthroughId, string $npcFormId, array $load, int $since, int $limit): array
    {
        return BglActivityDao::current($db)->ownDone($playthroughId, $npcFormId, $load, $since, $limit);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array{place_name: string, other_name: ?string, gamets: int}|null
     */
    public static function lastTrip(?object $db, string $playthroughId, string $npcFormId, array $load, int $since): ?array
    {
        return BglActivityDao::current($db)->lastTrip($playthroughId, $npcFormId, $load, $since);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, mixed>|null
     */
    public static function dealBetween(?object $db, string $playthroughId, array $load, int $encounterId): ?array
    {
        return BglActivityDao::current($db)->dealBetween($playthroughId, $load, $encounterId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array<string, mixed> $activity
     */
    public static function storeActivity(?object $db, int $runId, string $playthroughId, string $npcFormId, string $npcName, array $load,
        array $activity): int
    {
        return BglActivityDao::current($db)->storeActivity($runId, $playthroughId, $npcFormId, $npcName, $load, $activity);
    }
}

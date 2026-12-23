<?php

// The inner life of Background Life NPCs as managers read and write it (core_bgl_run, core_bgl_entry), with the courier
// receipts of their letters and the player's letters to them. $db is the caller's legacy session when it has one; workers
// and the web API pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglLifeDao;

/** Runs of the bgl-life worker, what they wrote and the letters to and from the player, as the loaded save sees them. */
final class BglLife
{
    public const MEMORY_COPY_TAG = BglLifeDao::MEMORY_COPY_TAG;

    /** @return array<string, mixed>|null */
    public static function mapWorld(?object $db, string $playthroughId): ?array
    {
        return BglLifeDao::current($db)->mapWorld($playthroughId);
    }

    /** @return list<array{form_id: string, origin_plugin: string}> */
    public static function playerLocationRefs(?object $db, string $playthroughId): array
    {
        return BglLifeDao::current($db)->playerLocationRefs($playthroughId);
    }

    /** @return array{session_id: string, generation: int, sequence: int, gamets: int, player: string, location: string}|null */
    public static function load(?object $db, ?string $sessionId, string $playthroughId): ?array
    {
        return BglLifeDao::current($db)->load($sessionId, $playthroughId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public static function due(?object $db, string $playthroughId, array $load, int $slot, int $limit, string $schedule = 'standard'): array
    {
        return BglLifeDao::current($db)->due($playthroughId, $load, $slot, $limit, $schedule);
    }

    public static function runsLastHour(?object $db): int
    {
        return BglLifeDao::current($db)->runsLastHour();
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<string> $kinds
     * @return list<array{id: int, kind: string, title: ?string, body: string, location_name: string, gamets: int}>
     */
    public static function entries(?object $db, string $playthroughId, string $npcFormId, array $load, array $kinds, int $limit): array
    {
        return BglLifeDao::current($db)->entries($playthroughId, $npcFormId, $load, $kinds, $limit);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{type: string, data: string, gamets: ?int}>
     */
    public static function recentHistory(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin, array $load,
        int $limit): array
    {
        return BglLifeDao::current($db)->recentHistory($playthroughId, $npcFormId, $npcPlugin, $load, $limit);
    }

    /** @return array<string, string> */
    public static function profile(?object $db, string $playthroughId, string $npcFormId, string $npcName): array
    {
        return BglLifeDao::current($db)->profile($playthroughId, $npcFormId, $npcName);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{kind: string, title: ?string, recipient: ?string, body: string}> $entries
     * @param list<int> $readLetterIds the player's letters this run read
     * @param int|null $requestId the Run now request this run serves and claims
     * @return int|null the new run's id, or null when a run of that slot (or the request) was taken already
     */
    public static function storeRun(?object $db, string $playthroughId, string $npcFormId, string $npcName, array $load, int $slot,
        string $locationName, array $entries, array $readLetterIds = [], ?int $requestId = null, string $schedule = 'standard'): ?int
    {
        return BglLifeDao::current($db)->storeRun($playthroughId, $npcFormId, $npcName, $load, $slot, $locationName, $entries,
            $readLetterIds, $requestId, $schedule);
    }

    /** @param array{session_id: string, generation: int, sequence: int, gamets: int} $load */
    public static function recordFailure(?object $db, string $playthroughId, string $npcFormId, array $load, int $slot, string $status,
        string $error, ?int $requestId = null, string $schedule = 'standard'): void
    {
        BglLifeDao::current($db)->recordFailure($playthroughId, $npcFormId, $load, $slot, $status, $error, $requestId, $schedule);
    }

    /** @return array<string, mixed>|null the oldest waiting Run now request, as a due() row with its request_id */
    public static function requestedRun(?object $db, string $playthroughId): ?array
    {
        return BglLifeDao::current($db)->requestedRun($playthroughId);
    }

    /** @return array{request_id: int, created: bool} */
    public static function requestRun(?object $db, string $playthroughId, string $npcFormId, string $npcPlugin): array
    {
        return BglLifeDao::current($db)->requestRun($playthroughId, $npcFormId, $npcPlugin);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return array<string, array{status: string, gamets: int, manual: bool}> each NPC's newest run, by form id
     */
    public static function lastRuns(?object $db, string $playthroughId, array $load): array
    {
        return BglLifeDao::current($db)->lastRuns($playthroughId, $load);
    }

    /** @return list<string> form ids with a Run now request waiting */
    public static function waitingRunRequests(?object $db, string $playthroughId): array
    {
        return BglLifeDao::current($db)->waitingRunRequests($playthroughId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, npc_form_id: string, npc_name: string, title: string, body: string, gamets: int, delivered: bool}>
     */
    public static function lettersToDeliver(?object $db, string $playthroughId, array $load, int $now, int $travel, int $maxAge,
        int $limit): array
    {
        return BglLifeDao::current($db)->lettersToDeliver($playthroughId, $load, $now, $travel, $maxAge, $limit);
    }

    /** @param array{session_id: string, generation: int, sequence: int, gamets: int} $load */
    public static function recordDelivery(?object $db, string $playthroughId, int $entryId, string $state, array $load): void
    {
        BglLifeDao::current($db)->recordDelivery($playthroughId, $entryId, $state, $load);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @param list<int> $entryIds
     * @return array<int, string> `read` or `delivered` per letter id
     */
    public static function deliveryStates(?object $db, string $playthroughId, array $load, array $entryIds): array
    {
        return BglLifeDao::current($db)->deliveryStates($playthroughId, $load, $entryIds);
    }

    /** @param array{session_id: string, generation: int, sequence: int, gamets: int} $load */
    public static function writePlayerLetter(?object $db, string $playthroughId, string $npcFormId, string $npcName, string $body,
        array $load, int $arrives, int $fee = 0): ?int
    {
        return BglLifeDao::current($db)->writePlayerLetter($playthroughId, $npcFormId, $npcName, $body, $load, $arrives, $fee);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, body: string, gamets: int, arrives_gamets: int, postage: string, read: bool}>
     */
    public static function playerLetters(?object $db, string $playthroughId, string $npcFormId, array $load, int $limit): array
    {
        return BglLifeDao::current($db)->playerLetters($playthroughId, $npcFormId, $load, $limit);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array{id: int, npc_name: string, fee: int, asked: ?int, asked_elsewhere: bool}>
     */
    public static function unpaidLetters(?object $db, string $playthroughId, array $load, int $limit): array
    {
        return BglLifeDao::current($db)->unpaidLetters($playthroughId, $load, $limit);
    }

    /** @param array{session_id: string, generation: int, sequence: int, gamets: int} $load */
    public static function recordFee(?object $db, string $playthroughId, int $letterId, string $state, int $caps, array $load): void
    {
        BglLifeDao::current($db)->recordFee($playthroughId, $letterId, $state, $caps, $load);
    }

    /** @param array{session_id: string, generation: int, sequence: int} $load */
    public static function countPlayerLetters(?object $db, string $playthroughId, array $load, int $from): int
    {
        return BglLifeDao::current($db)->countPlayerLetters($playthroughId, $load, $from);
    }

    public static function countUncopiedDiaries(?object $db): int
    {
        return BglLifeDao::current($db)->countUncopiedDiaries();
    }

    /** Copies at most $limit diary entries into core_memory; returns how many. Call inside a transaction. */
    public static function copyDiariesToMemory(?object $db, int $limit): int
    {
        return BglLifeDao::current($db)->copyDiariesToMemory($limit);
    }
}

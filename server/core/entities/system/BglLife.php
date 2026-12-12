<?php

// The inner life of Background Life NPCs as managers read and write it (core_bgl_run, core_bgl_entry). $db is the caller's
// legacy session when it has one; workers and the web API pass null.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\BglLifeDao;

/** Runs of the bgl-life worker and the thoughts, diary entries and letters they wrote, as the loaded save sees them. */
final class BglLife
{
    public const MEMORY_COPY_TAG = BglLifeDao::MEMORY_COPY_TAG;

    /** @return array{session_id: string, generation: int, sequence: int, gamets: int, player: string, location: string}|null */
    public static function load(?object $db, ?string $sessionId, string $playthroughId): ?array
    {
        return BglLifeDao::current($db)->load($sessionId, $playthroughId);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int} $load
     * @return list<array<string, mixed>>
     */
    public static function due(?object $db, string $playthroughId, array $load, int $slot, int $limit): array
    {
        return BglLifeDao::current($db)->due($playthroughId, $load, $slot, $limit);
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

    /** @return array<string, string> */
    public static function profile(?object $db, string $playthroughId, string $npcFormId, string $npcName): array
    {
        return BglLifeDao::current($db)->profile($playthroughId, $npcFormId, $npcName);
    }

    /**
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param list<array{kind: string, title: ?string, recipient: ?string, body: string}> $entries
     */
    public static function storeRun(?object $db, string $playthroughId, string $npcFormId, string $npcName, array $load, int $slot,
        string $locationName, array $entries): bool
    {
        return BglLifeDao::current($db)->storeRun($playthroughId, $npcFormId, $npcName, $load, $slot, $locationName, $entries);
    }

    /** @param array{session_id: string, generation: int, sequence: int, gamets: int} $load */
    public static function recordFailure(?object $db, string $playthroughId, string $npcFormId, array $load, int $slot, string $status,
        string $error): void
    {
        BglLifeDao::current($db)->recordFailure($playthroughId, $npcFormId, $load, $slot, $status, $error);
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

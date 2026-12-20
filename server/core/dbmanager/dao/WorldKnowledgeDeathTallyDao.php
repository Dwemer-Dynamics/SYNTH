<?php

// Reads and writes core_worldknowledge_death_tally, the deaths per place behind group-death rumors of gameplay World Knowledge
// (managers/WorldKnowledgeManager/GameplayLearning). A death is added once (event_key), rows of one place older than
// KEEP_DAYS game days before a new one are dropped, and rows after a loaded earlier save's game time are removed. Every
// statement runs inside context admission's transaction.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

/** Deaths at a place and game time, per playthrough. */
final class WorldKnowledgeDeathTallyDao
{
    use UsesEntityManager;

    /** Game days a tallied death is kept: beyond the longest group window (168 game hours). */
    private const KEEP_DAYS = 30;

    /** Adds one death unless its event key is held already; returns whether it was new. */
    public function record(string $playthroughId, string $place, int $gamets, bool $byPlayer, string $eventKey, int $gamesPerDay): bool
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $place, $gamets, $byPlayer, $eventKey, $gamesPerDay) {
                $added = $this->connection()->executeStatement(
                    'INSERT INTO public.core_worldknowledge_death_tally (playthrough_id, place, gamets, by_player, event_key)
                     VALUES (?, ?, ?, ?, ?) ON CONFLICT (event_key) DO NOTHING',
                    [$playthroughId, $place, $gamets, $byPlayer ? 't' : 'f', $eventKey]
                ) > 0;
                if ($added) {
                    $this->connection()->executeStatement(
                        'DELETE FROM public.core_worldknowledge_death_tally WHERE playthrough_id = ? AND place = ? AND gamets < ?',
                        [$playthroughId, $place, $gamets - self::KEEP_DAYS * $gamesPerDay]
                    );
                }

                return $added;
            });
    }

    /**
     * The deaths at $place from $from to $to game time (at most $limit), and whether the player killed every one of them.
     *
     * @return array{count: int, by_player: bool}
     */
    public function countSince(string $playthroughId, string $place, int $from, int $to, int $limit): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT count(*) AS deaths, COALESCE(bool_and(by_player), false) AS by_player FROM (
                SELECT by_player FROM public.core_worldknowledge_death_tally
                 WHERE playthrough_id = ? AND place = ? AND gamets BETWEEN ? AND ? LIMIT ?) d',
            [$playthroughId, $place, $from, $to, $limit]
        );

        return ['count' => (int) ($row['deaths'] ?? 0), 'by_player' => in_array($row['by_player'] ?? false, [true, 't', '1', 1], true)];
    }

    /** Whether a fact with $renewKey was learned from $from game time on, told or not: a group rumor is written once a window. */
    public function hasFactSince(string $playthroughId, string $renewKey, int $from): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM public.core_worldknowledge_fact WHERE playthrough_id = ? AND renew_key = ? AND gamets >= ? LIMIT 1',
            [$playthroughId, $renewKey, $from]
        ) !== false;
    }

    /** Removes the deaths after game time $gamets, which a loaded earlier save never reached; returns how many. */
    public function forgetAfter(string $playthroughId, int $gamets): int
    {
        return TimelineStateDao::using($this->entityManager)->editWorld($playthroughId,
            function () use ($playthroughId, $gamets) {
                return $this->connection()->executeStatement(
                    'DELETE FROM public.core_worldknowledge_death_tally WHERE playthrough_id = ? AND gamets > ?',
                    [$playthroughId, $gamets]
                );
            });
    }
}

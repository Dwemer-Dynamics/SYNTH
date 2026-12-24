<?php

/**
 * Application-facing access to pending sentiment recalculation jobs (public.core_npc_sentiment_recalculation).
 */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcSentimentRecalculationDao;

final class NpcSentimentRecalculation
{
    /**
     * Queues a recalculation of an NPC toward the player, replacing any pending job for the pair.
     *
     * @param array<string, mixed> $state
     */
    public static function queueTowardPlayer(
        string $playthroughId,
        int $npcId,
        array $state,
        ?int $estimatedEvaluations = null,
        ?int $estimatedRequests = null,
        ?object $db = null
    ): int {
        return NpcSentimentRecalculationDao::current($db)->queue(
            $playthroughId,
            $npcId,
            null,
            $state,
            $estimatedEvaluations,
            $estimatedRequests
        );
    }

    /**
     * Returns the pending recalculation job of an NPC toward the player, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findTowardPlayer(string $playthroughId, int $npcId, ?object $db = null): ?array
    {
        return NpcSentimentRecalculationDao::current($db)->find($playthroughId, $npcId);
    }

    /**
     * Returns source NPC IDs with pending recalculations toward the player, oldest request first.
     *
     * @return list<int>
     */
    public static function pendingTowardPlayer(string $playthroughId, ?object $db = null): array
    {
        return NpcSentimentRecalculationDao::current($db)->pendingTowardPlayer($playthroughId);
    }

    /**
     * Advances a pending recalculation job's state, cursors and counters.
     *
     * @param array<string, mixed> $state
     */
    public static function advance(
        int $id,
        array $state,
        ?int $eventId,
        ?int $diaryId,
        int $evaluations,
        int $requests,
        ?object $db = null
    ): bool {
        return NpcSentimentRecalculationDao::current($db)->advance($id, $state, $eventId, $diaryId, $evaluations, $requests);
    }

    /**
     * Replaces the pair's snapshots with $snapshot (when non-null) and deletes the job atomically.
     *
     * @param array<string, mixed>|null $snapshot
     */
    public static function finish(int $id, ?array $snapshot, ?object $db = null): void
    {
        NpcSentimentRecalculationDao::current($db)->finish($id, $snapshot);
    }

    /**
     * Cancels a pending recalculation job toward the player; returns true when one was deleted.
     */
    public static function cancelTowardPlayer(string $playthroughId, int $npcId, ?object $db = null): bool
    {
        return NpcSentimentRecalculationDao::current($db)->cancel($playthroughId, $npcId);
    }
}

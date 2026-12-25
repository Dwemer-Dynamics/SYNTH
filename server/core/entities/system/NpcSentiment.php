<?php

/**
 * Application-facing access to NPC sentiment snapshots (public.core_npc_sentiment_snapshot).
 *
 * NPC -> player rows are written by SentimentWorker; NPC -> NPC start rows are written by SentimentSeeds from bio seeds.
 */
declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\NpcSentimentDao;

final class NpcSentiment
{
    /**
     * Returns the newest sentiment snapshot of an NPC toward the player, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function latestTowardPlayer(string $playthroughId, int $npcId, ?object $db = null): ?array
    {
        return NpcSentimentDao::current($db)->latest($playthroughId, $npcId);
    }

    /**
     * Returns up to $limit newest sentiment snapshots of an NPC toward the player, without internal engine state.
     *
     * @return list<array<string, mixed>>
     */
    public static function historyTowardPlayer(string $playthroughId, int $npcId, int $limit, ?object $db = null): array
    {
        return NpcSentimentDao::current($db)->history($playthroughId, $npcId, null, $limit);
    }

    /**
     * Returns the newest sentiment snapshot of each pair from an NPC toward other NPCs, with the target's name.
     *
     * @return list<array<string, mixed>>
     */
    public static function latestTowardNpcs(string $playthroughId, int $npcId, ?object $db = null): array
    {
        return NpcSentimentDao::current($db)->latestTowardNpcs($playthroughId, $npcId);
    }

    /**
     * Returns NPC IDs that have recorded sentiments toward the player in $playthroughId.
     *
     * @return list<int>
     */
    public static function sourcesTowardPlayer(string $playthroughId, ?object $db = null): array
    {
        return NpcSentimentDao::current($db)->sourcesTowardPlayer($playthroughId);
    }

    /**
     * Appends a snapshot and prunes older ones beyond NpcSentimentDao::KEEP.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function append(array $snapshot, ?object $db = null): int
    {
        return NpcSentimentDao::current($db)->append($snapshot);
    }

    /**
     * Replaces every snapshot of the snapshot's directed pair with $snapshot.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function replace(array $snapshot, ?object $db = null): int
    {
        return NpcSentimentDao::current($db)->replace($snapshot);
    }
}

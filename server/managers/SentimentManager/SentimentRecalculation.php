<?php

/**
 * Estimates, queues, inspects and cancels background sentiment recalculations for an NPC toward the player.
 *
 * A recalculation replays from where the pair's learned history began (state.start, or backfill start for a new pair)
 * using the NPC's current SentimentParameters. Because parameter changes do not alter decision request bodies,
 * replaying after tuning parameters is served almost entirely from tmp_sentiment_decision_cache.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Core\Entities\System\NpcSentimentRecalculation;
use Synth\Managers\ConfigManager\ConfigManager;
use Synth\Workers\Sentiments\SentimentWorker;

final class SentimentRecalculation
{
    public const ESTIMATE_LIMIT = 20000;

    /**
     * Counts items a recalculation would evaluate without calling any model.
     *
     * @return array{evaluations: int, complete: bool, start_gamets: int|null}
     */
    public static function estimate(string $playthroughId, int $npcId, ?ConfigManager $config = null, ?object $db = null): array
    {
        $state = self::startState($playthroughId, $npcId, $config, $db);

        return self::countAfter($playthroughId, $npcId, $state['cursor'], $config, $db)
            + ['start_gamets' => self::startGamets($state)];
    }

    /**
     * Counts chains, reflections and combat items after $cursor without calling any model.
     *
     * @param array<string, array{id: int, gamets: int, gametm: int}> $cursor
     * @return array{evaluations: int, complete: bool}
     */
    public static function countAfter(
        string $playthroughId,
        int $npcId,
        array $cursor,
        ?ConfigManager $config = null,
        ?object $db = null
    ): array {
        $dao = NpcSentimentDao::current($db);
        $npc = $dao->findNpc($npcId);
        $npcName = $npc['npc_name'] ?? "NPC #{$npcId}";
        $names = SentimentManager::playerNamesFor($playthroughId, $config, $db);
        $sources = new SentimentSources($npcId, $npcName, $names['display'], $names['match'], $npc['actor_identity_id'] ?? null);
        $count = 0;
        $read = 0;
        while (true) {
            $input = SentimentWorker::inputsAfter($playthroughId, $npcId, $cursor, $db);
            if ($input['events'] === [] && $input['diaries'] === []) {
                return ['evaluations' => $count, 'complete' => true];
            }
            foreach ($sources->items($input['events'], $input['diaries'], PHP_INT_MAX) as $item) {
                if (in_array($item['kind'], ['chain', 'reflection', 'combat'], true)) {
                    $count++;
                }
            }
            foreach ($input['events'] as $event) {
                $cursor['event'] = ['id' => (int) $event['id'], 'gamets' => (int) $event['gamets'], 'gametm' => (int) ($event['gametm'] ?? 0)];
            }
            foreach ($input['diaries'] as $diary) {
                $cursor['diary'] = ['id' => (int) $diary['id'], 'gamets' => (int) $diary['gamets'], 'gametm' => (int) ($diary['gametm'] ?? 0)];
            }
            $read += count($input['events']) + count($input['diaries']);
            if ($read >= self::ESTIMATE_LIMIT) {
                return ['evaluations' => $count, 'complete' => false];
            }
        }
    }

    /**
     * Queues a recalculation job (replacing any existing job for the pair) and returns its status.
     *
     * @return array{requested_at: string, evaluations: int, requests: int, estimated_evaluations: int|null}
     */
    public static function queue(string $playthroughId, int $npcId, ?ConfigManager $config = null, ?object $db = null): array
    {
        $estimate = self::estimate($playthroughId, $npcId, $config, $db);
        NpcSentimentRecalculation::queueTowardPlayer(
            $playthroughId,
            $npcId,
            self::startState($playthroughId, $npcId, $config, $db),
            $estimate['evaluations'],
            null,
            $db
        );

        return self::status($playthroughId, $npcId, $db) ?? [
            'requested_at' => '',
            'evaluations' => 0,
            'requests' => 0,
            'estimated_evaluations' => $estimate['evaluations'],
        ];
    }

    /**
     * Returns the pending recalculation status of $npcId toward the player, or null.
     *
     * @return array{requested_at: string, evaluations: int, requests: int, estimated_evaluations: int|null}|null
     */
    public static function status(string $playthroughId, int $npcId, ?object $db = null): ?array
    {
        $job = NpcSentimentRecalculation::findTowardPlayer($playthroughId, $npcId, $db);

        return $job === null ? null : [
            'requested_at' => $job['requested_at'],
            'evaluations' => $job['evaluations'],
            'requests' => $job['requests'],
            'estimated_evaluations' => $job['estimated_evaluations'],
        ];
    }

    /**
     * Cancels a pending recalculation job for $npcId toward the player; true if one existed.
     */
    public static function cancel(string $playthroughId, int $npcId, ?object $db = null): bool
    {
        return NpcSentimentRecalculation::cancelTowardPlayer($playthroughId, $npcId, $db);
    }

    /**
     * Fresh starting engine state for recalculating $npcId: preserves the pair's original backfill start if any.
     *
     * @return array<string, mixed>
     */
    public static function startState(string $playthroughId, int $npcId, ?ConfigManager $config = null, ?object $db = null): array
    {
        $latest = NpcSentiment::latestTowardPlayer($playthroughId, $npcId, $db);
        if ($latest === null) {
            return SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId, $db));
        }
        $start = $latest['state']['start'] ?? null;

        return SentimentEngine::initialState(is_array($start) ? $start : null);
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function startGamets(array $state): ?int
    {
        return is_array($state['start'] ?? null) ? (int) $state['start']['gamets'] : null;
    }
}

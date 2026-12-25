<?php

/**
 * Starts NPC -> NPC sentiments from the NPCs' bio seeds (core_npc.sentiments), in one playthrough.
 *
 * A seed (SentimentSeed::validate()) names other NPCs, never the player, so it starts only NPC -> NPC pairs;
 * NPC -> player feelings still start empty and are learned by SentimentWorker. Each seed target whose name is
 * the npc_name of exactly one other core_npc in the playthrough (compared without case) becomes one snapshot row
 * with target_kind = 'npc'. The mapping is one to one:
 * - vector: the seed's 17 feelings, unchanged (0..100), as the engine anchor;
 * - evidence: the seed's Context or History records, unchanged and without a game time, so they never fade;
 * - labels: SentimentClassifier on that vector and evidence, with the NPC's effective thresholds;
 * - interactions 0, so a future learned evaluation reacts at full strength;
 * - the target's name, relation and a SHA-256 digest of the seed target are kept in state.seed.
 * The note, best and worst texts and targets that name no single known NPC stay in the seed only. NPC -> NPC
 * learning is not built yet, so seeded feelings do not fade and change only when the seed does.
 *
 * A snapshot must name a cursor event, so the rows sit on the playthrough's oldest event: loading an older save
 * keeps them, and a playthrough without events gets none yet. Rows are written when an NPC is registered, for its
 * own seed and every seed that names it, while SENTIMENTS_ENABLED is on for the seed's NPC. A seed-only row is
 * replaced when its seed target changes and removed when the target leaves the seed; learned rows are never
 * overwritten or deleted.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use InvalidArgumentException;
use Synth\Core\DbManager\Dao\ContextEventDao;
use Synth\Core\DbManager\Dao\NpcSentimentDao;
use Synth\Core\Entities\System\NpcSentiment;
use Synth\Managers\ConfigManager\ConfigManager;

final class SentimentSeeds
{
    /**
     * Writes the seeded start states of an NPC's own seed and of every other seed that names it;
     * returns the number of rows written or removed.
     */
    public static function seedAround(?ConfigManager $config, string $playthroughId, int $npcId, ?object $db = null): int
    {
        $dao = NpcSentimentDao::current($db);
        $npc = $dao->findSeed($npcId);
        if ($npc === null || strcasecmp($npc['name'], 'The Narrator') === 0) {
            return 0;
        }
        $changed = 0;
        $sources = array_unique([$npcId, ...$dao->findSeedSourcesNaming($npc['name'], $playthroughId)]);
        foreach ($sources as $sourceId) {
            $changed += self::seed($config, $playthroughId, $sourceId, $db);
        }

        return $changed;
    }

    /**
     * Brings one NPC's seeded NPC -> NPC rows in line with its bio seed; returns the number of rows written or removed.
     */
    public static function seed(?ConfigManager $config, string $playthroughId, int $sourceNpcId, ?object $db = null): int
    {
        if (!SentimentManager::enabledFor($config, $sourceNpcId, $db)) {
            return 0;
        }
        $dao = NpcSentimentDao::current($db);
        $sourceRow = $dao->findSeed($sourceNpcId);
        if ($sourceRow === null || strcasecmp($sourceRow['name'], 'The Narrator') === 0) {
            return 0;
        }
        try {
            $seed = SentimentSeed::validate($sourceRow['seed'] ?? null);
        } catch (InvalidArgumentException) {
            // A seed the validator refuses starts nothing; rows it started before are kept.
            return 0;
        }
        $targets = $seed['targets'] ?? [];
        $ids = $dao->findCharactersNamed(array_map('strval', array_keys($targets)), $playthroughId);
        $wanted = [];
        foreach ($targets as $name => $target) {
            $matches = $ids[mb_strtolower((string) $name)] ?? [];
            if (count($matches) === 1 && $matches[0] !== $sourceNpcId) {
                $wanted[$matches[0]] = [(string) $name, $target];
            }
        }
        $existing = [];
        foreach ($dao->latestTowardNpcs($playthroughId, $sourceNpcId) as $row) {
            $existing[(int) $row['target_npc_id']] = $row;
        }
        $changed = 0;
        foreach ($existing as $targetId => $row) {
            // Only rows the seed started go with it; a pair that learned something is kept untouched.
            if (!isset($wanted[$targetId]) && self::seedOnlyRow($row)) {
                $changed += $dao->deleteTowardNpc($playthroughId, $sourceNpcId, $targetId) > 0 ? 1 : 0;
            }
        }
        $anchor = $wanted === [] ? null : ContextEventDao::current($db)->findEarliestEvent($playthroughId);
        if ($anchor === null) {
            return $changed;
        }
        $parameters = SentimentParameters::forNpc($config, $sourceNpcId, $db);
        foreach ($wanted as $targetId => [$name, $target]) {
            $row = $existing[$targetId] ?? null;
            $digest = hash('sha256', json_encode($target, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($row !== null && (!self::seedOnlyRow($row) || ($row['state']['seed']['digest'] ?? null) === $digest)) {
                continue;
            }
            NpcSentiment::replace(
                self::snapshotOf($playthroughId, $sourceNpcId, $targetId, $name, $target, $digest, $anchor, $parameters),
                $db
            );
            $changed++;
        }

        return $changed;
    }

    /**
     * Returns the start snapshot of one seed target: the engine state of a pair never evaluated, anchored on the
     * seed's vector and evidence.
     *
     * @param array<string, mixed> $target A validated seed target.
     * @param array{id: int, gamets: int, gametm: int} $anchor
     * @return array<string, mixed>
     */
    private static function snapshotOf(
        string $playthroughId,
        int $sourceNpcId,
        int $targetNpcId,
        string $name,
        array $target,
        string $digest,
        array $anchor,
        SentimentParameters $parameters
    ): array {
        $vector = [];
        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $vector[$dimension] = (int) $target['vector'][$dimension];
        }
        $evidence = array_values($target['evidence']);
        $state = SentimentEngine::initialState($anchor);
        $state['anchor'] = ['vector' => $vector, 'gamets' => (int) $anchor['gamets']];
        $state['evidence'] = $evidence;
        $state['seed'] = [
            'name' => $name,
            'relation' => is_string($target['relation'] ?? null) ? $target['relation'] : null,
            'digest' => $digest,
        ];

        return [
            'playthrough_id' => $playthroughId,
            'source_npc_id' => $sourceNpcId,
            'target_npc_id' => $targetNpcId,
            'cursor_gamets' => (int) $anchor['gamets'],
            'cursor_gametm' => (int) $anchor['gametm'],
            'cursor_event_id' => (int) $anchor['id'],
            'cursor_diary_id' => null,
            'state' => $state,
            'vector' => $vector,
            'labels' => $parameters->classifier()->classify($vector, $evidence),
            'evaluations' => 0,
        ];
    }

    /**
     * Tells whether a stored snapshot row is still only a seed: started from one and never evaluated.
     *
     * @param array<string, mixed> $row
     */
    private static function seedOnlyRow(array $row): bool
    {
        $state = is_array($row['state'] ?? null) ? $row['state'] : [];

        return is_array($state['seed'] ?? null)
            && (int) ($state['interactions'] ?? 0) === 0
            && (int) ($row['evaluations'] ?? 0) === 0;
    }
}

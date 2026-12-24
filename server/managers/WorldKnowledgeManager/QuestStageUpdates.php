<?php

/**
 * The dynamic update layer of World Knowledge: reads active dynamic appends from
 * public.core_worldknowledge_update (quest/world rules, manual playthrough facts, and
 * gameplay knows/facts) for the active playthrough up to the loaded game time, falling back
 * to on-the-fly evaluation of WorldKnowledgeUpdateRules (K6's 196 Fallout 4 rules + DB
 * overrides/disables) whenever core_worldknowledge_update has not yet been populated for
 * reached core_quest_milestone stages.
 *
 * Respects WORLDKNOWLEDGE_UPDATES_ENABLED and WORLDKNOWLEDGE_UPDATES_SHADOW (in shadow mode,
 * updates stay in DB/audit without entering NPC prompts), returns dynamic tag appends
 * (basic_tags / advanced_tags) alongside text appends, preserves DYNAMIC_TAIL_CHARS = 800
 * via WorldKnowledgeRules::joinWithin(), substitutes {{player}}, and adds relative game-time
 * prefixes ("Yesterday: ", "About 3 days ago: ") when gamets is known.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\DbManager\Database;
use Synth\Core\Entities\System\QuestMilestone;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_topic.php';
require_once dirname(__DIR__, 2) . '/lib/core/game_plugins.php';

final class QuestStageUpdates
{
    public const TAIL_CHARS = WorldKnowledgeRules::DYNAMIC_TAIL_CHARS;
    private const MAX_STAGES = 4096;

    /** @var array{db: ?object, playthrough: string, gamets: int, player: string}|null set by bind() for the native turn */
    private static ?array $bound = null;

    /**
     * @var array<string, array<string, list<array{
     *     rule: string,
     *     basic: string,
     *     advanced: string,
     *     basic_tags: string,
     *     advanced_tags: string,
     *     gamets: int,
     *     dated: bool,
     *     source: string
     * }>>>
     */
    private static array $byTopic = [];

    /** Binds the playthrough, loaded game time and player name the native turn reads articles for. */
    public static function bind(?object $db, string $playthrough, int $gamets, string $player): void
    {
        self::$bound = $playthrough === '' ? null : ['db' => $db, 'playthrough' => $playthrough, 'gamets' => $gamets, 'player' => $player];
        self::$byTopic = [];
    }

    /**
     * Both levels of one article with this playthrough's dynamic appends, dynamic tag appends,
     * applied rule IDs, and tail strings. Returns base texts unchanged when nothing applies or
     * when WORLDKNOWLEDGE_UPDATES_SHADOW is ON / WORLDKNOWLEDGE_UPDATES_ENABLED is OFF.
     *
     * @return array{
     *     advanced: string,
     *     basic: string,
     *     rules: array{advanced: list<string>, basic: list<string>},
     *     tails: array{advanced: string, basic: string},
     *     tags: array{advanced: string, basic: string},
     *     shadow: bool
     * }
     */
    public static function texts(array $row, string $advancedText, string $basicText): array
    {
        $empty = [
            'advanced' => $advancedText,
            'basic' => $basicText,
            'rules' => ['advanced' => [], 'basic' => []],
            'tails' => ['advanced' => '', 'basic' => ''],
            'tags' => ['advanced' => '', 'basic' => ''],
            'shadow' => false,
        ];
        $topic = \synthWorldKnowledgeNormalizeCanonicalTopic(strval($row['canonical_topic'] ?? $row['topic'] ?? ''));
        $scope = self::scope();
        if ($topic === '' || $scope === null) {
            return $empty;
        }
        $settings = self::settings();
        if (!$settings->updatesEnabled || $settings->updatesShadow) {
            $empty['shadow'] = $settings->updatesShadow;

            return $empty;
        }

        $appends = self::appends($scope)[$topic] ?? [];
        if ($appends === []) {
            return $empty;
        }
        $player = $scope['player'] !== '' ? $scope['player'] : 'the Sole Survivor';

        return self::applyAppends($appends, $advancedText, $basicText, $player, $scope['gamets']) + ['shadow' => false];
    }

    /**
     * Pure composition of base texts with dynamic appends using WorldKnowledgeRules tail protection,
     * {{player}} substitution, optional relative game-time prefixes, and dynamic tag collection.
     *
     * @param list<array{
     *     rule: string,
     *     basic?: string,
     *     advanced?: string,
     *     basic_tags?: string,
     *     advanced_tags?: string,
     *     gamets?: int,
     *     dated?: bool
     * }> $appends Oldest first.
     * @return array{
     *     advanced: string,
     *     basic: string,
     *     rules: array{advanced: list<string>, basic: list<string>},
     *     tails: array{advanced: string, basic: string},
     *     tags: array{advanced: string, basic: string}
     * }
     */
    public static function applyAppends(
        array $appends,
        string $advancedText,
        string $basicText,
        string $player = 'the Sole Survivor',
        int $nowGamets = 0
    ): array {
        $result = [
            'advanced' => $advancedText,
            'basic' => $basicText,
            'rules' => ['advanced' => [], 'basic' => []],
            'tails' => ['advanced' => '', 'basic' => ''],
            'tags' => ['advanced' => '', 'basic' => ''],
        ];
        if ($appends === []) {
            return $result;
        }
        $playerName = $player !== '' ? $player : 'the Sole Survivor';

        $basicItems = [];
        $advancedItems = [];
        $basicTagList = [];
        $advancedTagList = [];
        $hasAdvancedAppend = false;

        foreach ($appends as $append) {
            $rule = (string) ($append['rule'] ?? '');
            $gamets = (int) ($append['gamets'] ?? 0);
            $dated = ($append['dated'] ?? false) === true;
            $prefix = WorldKnowledgeUpdateRules::relativeTimePrefix($nowGamets, $gamets, $dated);

            $basic = trim((string) ($append['basic'] ?? ''));
            $advanced = trim((string) ($append['advanced'] ?? ''));
            $bTags = trim((string) ($append['basic_tags'] ?? ''));
            $aTags = trim((string) ($append['advanced_tags'] ?? ''));

            if ($bTags !== '') {
                $basicTagList[] = $bTags;
            }
            if ($aTags !== '') {
                $advancedTagList[] = $aTags;
            }

            if ($basic !== '') {
                $renderedBasic = $prefix . str_replace('{{player}}', $playerName, $basic);
                $basicItems[] = ['rule' => $rule, 'text' => $renderedBasic];
                // Advanced readers always get basic append text before any advanced append text.
                $advancedItems[] = ['rule' => $rule, 'text' => $renderedBasic];
            }
            if ($advanced !== '') {
                $hasAdvancedAppend = true;
                $renderedAdvanced = $prefix . str_replace('{{player}}', $playerName, $advanced);
                $advancedItems[] = ['rule' => $rule, 'text' => $renderedAdvanced];
            }
        }

        if ($basicItems !== []) {
            [$basicTail, $keptBasicRules] = self::boundedTail($basicItems);
            if ($basicTail !== '') {
                $result['basic'] = WorldKnowledgeRules::joinWithin($basicText, $basicTail, WorldKnowledgeRules::MAX_ARTICLE_CHARS);
                $result['tails']['basic'] = $basicTail;
                $result['rules']['basic'] = $keptBasicRules;
            }
        }

        // Empty advanced base with basic-only appends does NOT fabricate an advanced level;
        // seed from basicText only when advanced base exists or an append carries advanced text.
        if ($advancedItems !== [] && ($advancedText !== '' || $hasAdvancedAppend)) {
            [$advancedTail, $keptAdvancedRules] = self::boundedTail($advancedItems);
            if ($advancedTail !== '') {
                $advancedBase = $advancedText !== '' ? $advancedText : $basicText;
                $result['advanced'] = WorldKnowledgeRules::joinWithin($advancedBase, $advancedTail, WorldKnowledgeRules::MAX_ARTICLE_CHARS);
                $result['tails']['advanced'] = $advancedTail;
                $result['rules']['advanced'] = $keptAdvancedRules;
            }
        }

        if ($basicTagList !== []) {
            $result['tags']['basic'] = WorldKnowledgeUpdateRules::mergeTags(...$basicTagList);
        }
        if ($advancedTagList !== []) {
            $result['tags']['advanced'] = WorldKnowledgeUpdateRules::mergeTags(...$advancedTagList);
        }

        return $result;
    }

    /**
     * Keeps newest appended parts within TAIL_CHARS (800 chars), returning [tail, keptRuleIds].
     *
     * @param list<array{rule: string, text: string}> $items Oldest first.
     * @return array{0: string, 1: list<string>}
     */
    private static function boundedTail(array $items): array
    {
        $kept = [];
        $keptRules = [];
        $used = 0;
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $part = trim($items[$i]['text']);
            $rule = $items[$i]['rule'];
            if ($part === '') {
                continue;
            }
            $sep = $kept === [] ? 0 : 2;
            $len = mb_strlen($part, 'UTF-8');
            if ($used + $sep + $len <= self::TAIL_CHARS) {
                array_unshift($kept, $part);
                if ($rule !== '') {
                    array_unshift($keptRules, $rule);
                }
                $used += $sep + $len;
                continue;
            }
            if ($kept === []) {
                $kept[] = WorldKnowledgeRules::cutAtWord($part, self::TAIL_CHARS);
                if ($rule !== '') {
                    $keptRules[] = $rule;
                }
            }
            break;
        }

        return [implode("\n\n", $kept), array_values(array_unique($keptRules))];
    }

    /**
     * Loads active dynamic appends for the bound scope from core_worldknowledge_update,
     * falling back to on-the-fly evaluation of WorldKnowledgeUpdateRules when no rule updates
     * have been materialized for reached core_quest_milestone rows.
     *
     * @param array{db: ?object, playthrough: string, gamets: int, player: string} $scope
     * @return array<string, list<array{rule: string, basic: string, advanced: string, basic_tags: string, advanced_tags: string, gamets: int, dated: bool, source: string}>>
     */
    private static function appends(array $scope): array
    {
        $key = $scope['playthrough'] . '|' . $scope['gamets'];
        if (isset(self::$byTopic[$key])) {
            return self::$byTopic[$key];
        }

        $byTopic = [];
        $materializedRulePairs = [];
        $rules = null;
        try {
            $rules = WorldKnowledgeUpdateRules::current($scope['db']);
        } catch (Throwable) {
            $rules = null;
        }

        $conn = null;
        try {
            $conn = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::connection($scope['db']);
            $now = $scope['gamets'];
            $gameplayReaches = WorldKnowledgeGameplaySettings::reachesPrompts();

            $rows = $conn->fetchAllAssociative(
                "SELECT u.topic, u.basic_text, u.basic_tags, u.advanced_text, u.advanced_tags,
                        u.source, u.rule_id, u.append_index, u.status, u.gamets, u.gameplay_kind, u.provenance,
                        (u.milestone_id IS NULL OR m.source = 'event') AS dated
                 FROM public.core_worldknowledge_update u
                 LEFT JOIN public.core_quest_milestone m ON m.id = u.milestone_id
                 WHERE u.playthrough_id = :playthrough
                   AND (CAST(:now AS bigint) = 0 OR u.gamets <= :now)
                   AND (
                       (u.gameplay_kind IS NULL AND u.source = 'rule')
                       OR (u.status = 'active' AND (
                           (u.gameplay_kind IS NULL AND u.source IN ('manual', 'model'))
                           OR (:gameplay AND u.gameplay_kind = 'knows')
                       ))
                   )
                 ORDER BY u.gamets ASC, u.gametm ASC, u.update_id ASC
                 LIMIT 4096",
                [
                    'playthrough' => $scope['playthrough'],
                    'now' => $now,
                    'gameplay' => $gameplayReaches,
                ],
                ['gameplay' => \Doctrine\DBAL\ParameterType::BOOLEAN]
            );

            foreach ($rows as $row) {
                $src = (string) ($row['source'] ?? '');
                $ruleId = is_string($row['rule_id'] ?? null) ? $row['rule_id'] : '';
                if ($src === 'rule' && $ruleId !== '') {
                    $materializedRulePairs[$ruleId . '|' . (int) ($row['append_index'] ?? 0)] = true;
                }
                if ((string) ($row['status'] ?? '') !== 'active') {
                    continue;
                }
                if ($src === 'rule' && $ruleId !== '' && $rules !== null
                    && ($rules->listing[$ruleId]['status'] ?? null) === \Synth\Core\DbManager\Dao\WorldKnowledgeUpdateRuleDao::STATUS_DISABLED) {
                    continue;
                }
                $topic = \synthWorldKnowledgeNormalizeCanonicalTopic((string) ($row['topic'] ?? ''));
                if ($topic === '') {
                    continue;
                }
                // Skip shadow-tagged gameplay rows.
                $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : [];
                if (is_array($prov) && ($prov['shadow'] ?? false) === true) {
                    continue;
                }
                $ruleLabel = $ruleId !== ''
                    ? $ruleId
                    : ($src === 'manual' ? 'manual' : ($src === 'gameplay' ? 'gameplay' : 'dynamic'));
                $byTopic[$topic][] = [
                    'rule' => $ruleLabel,
                    'basic' => trim((string) ($row['basic_text'] ?? '')),
                    'advanced' => trim((string) ($row['advanced_text'] ?? '')),
                    'basic_tags' => trim((string) ($row['basic_tags'] ?? '')),
                    'advanced_tags' => trim((string) ($row['advanced_tags'] ?? '')),
                    'gamets' => (int) ($row['gamets'] ?? 0),
                    'dated' => (bool) ($row['dated'] ?? false),
                    'source' => $src,
                ];
            }
        } catch (Throwable) {
            // Fall through to K6 milestone evaluation if update table read fails.
        }

        // Always evaluate reached core_quest_milestone rows against active WorldKnowledgeUpdateRules and merge
        // any (rule_id, append_index) pairs not already represented in materialized core_worldknowledge_update rows
        // (respecting disabled rules and suppressed updates so they never reappear).
        try {
            if ($rules === null) {
                $rules = WorldKnowledgeUpdateRules::current($scope['db']);
            }
            $held = [];
            $failedKeys = [];
            $datedByKey = [];
            $orderedKeys = [];
            if ($conn !== null) {
                $msRows = $conn->fetchAllAssociative(
                    "SELECT quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets
                     FROM public.core_quest_milestone
                     WHERE playthrough_id = :playthrough AND (CAST(:now AS bigint) = 0 OR gamets <= :now)
                     ORDER BY gamets ASC, id ASC LIMIT " . self::MAX_STAGES,
                    ['playthrough' => $scope['playthrough'], 'now' => $scope['gamets']]
                );
                foreach ($msRows as $msRow) {
                    $msGamets = (int) ($msRow['gamets'] ?? 0);
                    $msKind = (string) ($msRow['kind'] ?? 'stage');
                    $msStage = (int) ($msRow['stage'] ?? 0);
                    $msQuestName = (string) ($msRow['quest_name'] ?? '');
                    $isDated = (string) ($msRow['source'] ?? '') === 'event';
                    if ($msKind === 'stopped' && $msStage === 0 && str_starts_with($msQuestName, 'actor_death:')) {
                        $tKey = WorldKnowledgeUpdateRules::actorDeathKey(
                            (string) $msRow['quest_plugin'],
                            (string) $msRow['quest_form_id']
                        );
                    } elseif ($msKind === 'stage') {
                        $tKey = WorldKnowledgeUpdateRules::questStageKey(
                            (string) $msRow['quest_plugin'],
                            (string) $msRow['quest_form_id'],
                            $msStage
                        );
                    } else {
                        continue;
                    }
                    if (!isset($held[$tKey])) {
                        $held[$tKey] = $msGamets;
                        $datedByKey[$tKey] = $isDated;
                        $orderedKeys[] = $tKey;
                    }
                    if ((bool) ($msRow['failed'] ?? false)) {
                        $failedKeys[$tKey] = true;
                    }
                }
            } else {
                $stages = QuestMilestone::reachedStages($scope['db'], $scope['playthrough'], $scope['gamets'], self::MAX_STAGES);
                foreach (array_reverse($stages) as $stage) {
                    $tKey = WorldKnowledgeUpdateRules::questStageKey(
                        $stage['quest_plugin'],
                        $stage['quest_form_id'],
                        $stage['stage']
                    );
                    if (!isset($held[$tKey])) {
                        $held[$tKey] = $stage['gamets'];
                        $datedByKey[$tKey] = false;
                        $orderedKeys[] = $tKey;
                    }
                }
            }
            if ($orderedKeys !== []) {
                foreach ($rules->matches($orderedKeys, $held, $failedKeys) as $match) {
                    $pairKey = $match['rule_id'] . '|' . (int) $match['append_index'];
                    if (isset($materializedRulePairs[$pairKey])) {
                        continue;
                    }
                    $materializedRulePairs[$pairKey] = true;
                    $append = $match['append'];
                    $topic = \synthWorldKnowledgeNormalizeCanonicalTopic((string) ($append['topic'] ?? ''));
                    if ($topic === '') {
                        continue;
                    }
                    $byTopic[$topic][] = [
                        'rule' => $match['rule_id'],
                        'basic' => trim((string) ($append['basic_text'] ?? '')),
                        'advanced' => trim((string) ($append['advanced_text'] ?? '')),
                        'basic_tags' => trim((string) ($append['basic_tags'] ?? '')),
                        'advanced_tags' => trim((string) ($append['advanced_tags'] ?? '')),
                        'gamets' => (int) ($held[$match['trigger_key']] ?? 0),
                        'dated' => (bool) ($datedByKey[$match['trigger_key']] ?? false),
                        'source' => 'rule',
                    ];
                }
            }
        } catch (Throwable) {
            // Leave authored articles intact if rules or milestones cannot be read.
        }

        self::$byTopic[$key] = $byTopic;

        return $byTopic;
    }

    /** @return array{db: ?object, playthrough: string, gamets: int, player: string}|null */
    private static function scope(): ?array
    {
        if (self::$bound !== null) {
            return self::$bound;
        }
        $player = \Synth\Bootstrap::config('SYNTH_PLAYER_IDENTITY');
        $playthrough = is_array($player) ? strval($player['playthrough_id'] ?? '') : '';
        if ($playthrough === '') {
            return null;
        }
        $world = \Synth\Bootstrap::config('SYNTH_TURN_WORLD_STATE');

        return [
            'db' => \Synth\Bootstrap::db() ?? null,
            'playthrough' => $playthrough,
            'gamets' => is_array($world) ? max(0, intval($world['game_time_ticks'] ?? 0)) : 0,
            'player' => strval($player['display_name'] ?? ''),
        ];
    }

    private static function settings(): WorldKnowledgeGameplaySettings
    {
        try {
            return WorldKnowledgeGameplaySettings::load();
        } catch (Throwable) {
            return WorldKnowledgeGameplaySettings::fromValues([]);
        }
    }
}

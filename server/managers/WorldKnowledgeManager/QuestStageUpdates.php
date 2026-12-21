<?php

/**
 * The quest-stage layer of World Knowledge: what the reached quest stages of this playthrough add to the articles.
 * It never changes an authored article.
 *
 * A rule of data/fallout_quest_stage_rules.json (QuestStageRules) fires once its stage, and every stage it requires, is
 * in core_quest_milestone at or before the loaded game time, so loading an earlier save drops what had not happened
 * yet. Each append adds its texts to that level of its article, oldest first, after the authored text. Who reads them
 * is still decided by the article's own access classes. The advanced level gives each append's basic text and then its
 * advanced text, an article with no advanced text of its own starts there from its basic text, and the appended text
 * keeps a tail of at most TAIL_CHARS, newest kept, joined with WorldKnowledgeRules::joinWithin() so a long base
 * article never clips the latest world change. Texts name the player as {{player}}, replaced with the player's name
 * when read.
 *
 * The reached stages are read once per playthrough and game time (one bounded query on the milestone time index);
 * a failed read or an unreadable rule package leaves every article as authored.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\QuestMilestone;
use Synth\Managers\QuestManager\QuestStageRules;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_topic.php';
require_once dirname(__DIR__, 2) . '/lib/core/game_plugins.php';

final class QuestStageUpdates
{
    // Room for the appended text at the end of one level, newest kept.
    public const TAIL_CHARS = WorldKnowledgeRules::DYNAMIC_TAIL_CHARS;
    // Stages read per playthrough, newest first.
    private const MAX_STAGES = 4096;

    /** @var array{db: ?object, playthrough: string, gamets: int, player: string}|null set by bind() for the native turn */
    private static ?array $bound = null;
    /** @var array<string, array<string, list<array{rule: string, basic: string, advanced: string}>>> appends by topic, for one scope key */
    private static array $byTopic = [];

    /** Binds the playthrough, loaded game time and player name the native turn reads articles for. */
    public static function bind(?object $db, string $playthrough, int $gamets, string $player): void
    {
        self::$bound = $playthrough === '' ? null : ['db' => $db, 'playthrough' => $playthrough, 'gamets' => $gamets, 'player' => $player];
        self::$byTopic = [];
    }

    /**
     * Both levels of one article with this playthrough's appends, and the rules and tails applied to each level.
     * Called by synthWorldKnowledgeAccessDecision for an article outside the quest gate; the texts are returned
     * unchanged when nothing applies.
     *
     * @return array{
     *     advanced: string,
     *     basic: string,
     *     rules: array{advanced: list<string>, basic: list<string>},
     *     tails: array{advanced: string, basic: string}
     * }
     */
    public static function texts(array $row, string $advancedText, string $basicText): array
    {
        $empty = [
            'advanced' => $advancedText,
            'basic' => $basicText,
            'rules' => ['advanced' => [], 'basic' => []],
            'tails' => ['advanced' => '', 'basic' => ''],
        ];
        $topic = \synthWorldKnowledgeNormalizeCanonicalTopic(strval($row['canonical_topic'] ?? $row['topic'] ?? ''));
        $scope = self::scope();
        if ($topic === '' || $scope === null) {
            return $empty;
        }
        $appends = self::appends($scope)[$topic] ?? [];
        if ($appends === []) {
            return $empty;
        }
        $player = $scope['player'] !== '' ? $scope['player'] : 'the Sole Survivor';

        return self::applyAppends($appends, $advancedText, $basicText, $player);
    }

    /**
     * Pure composition of base texts with fired quest-stage appends using WorldKnowledgeRules tail protection.
     *
     * @param list<array{rule: string, basic: string, advanced: string}> $appends Oldest first.
     * @return array{
     *     advanced: string,
     *     basic: string,
     *     rules: array{advanced: list<string>, basic: list<string>},
     *     tails: array{advanced: string, basic: string}
     * }
     */
    public static function applyAppends(
        array $appends,
        string $advancedText,
        string $basicText,
        string $player = 'the Sole Survivor'
    ): array {
        $result = [
            'advanced' => $advancedText,
            'basic' => $basicText,
            'rules' => ['advanced' => [], 'basic' => []],
            'tails' => ['advanced' => '', 'basic' => ''],
        ];
        if ($appends === []) {
            return $result;
        }
        $playerName = $player !== '' ? $player : 'the Sole Survivor';
        $dynamic = [];
        foreach ($appends as $append) {
            $dynamic[] = [
                'rule' => strval($append['rule'] ?? ''),
                'basic_text' => str_replace(GameplayKnowledge::PLAYER, $playerName, trim(strval($append['basic'] ?? ''))),
                'advanced_text' => str_replace(GameplayKnowledge::PLAYER, $playerName, trim(strval($append['advanced'] ?? ''))),
            ];
        }

        foreach ([WorldKnowledgeValues::LEVEL_BASIC, WorldKnowledgeValues::LEVEL_ADVANCED] as $level) {
            $withBasic = $level === WorldKnowledgeValues::LEVEL_ADVANCED;
            if ($withBasic && trim($advancedText) === '' && WorldKnowledgeRules::dynamicTail($dynamic, $level, false) === '') {
                continue;
            }
            $chunks = [];
            foreach ($dynamic as $entry) {
                $own = $entry[$level . '_text'];
                if ($withBasic) {
                    $basic = $entry['basic_text'];
                    if ($basic !== '' && $basic !== $own) {
                        $chunks[] = ['rule' => $entry['rule'], 'text' => $basic];
                    }
                }
                if ($own !== '') {
                    $chunks[] = ['rule' => $entry['rule'], 'text' => $own];
                }
            }
            while (count($chunks) > 1 && mb_strlen(implode("\n\n", array_column($chunks, 'text')), 'UTF-8') > self::TAIL_CHARS) {
                array_shift($chunks);
            }
            $tail = WorldKnowledgeRules::dynamicTail($dynamic, $level, $withBasic);
            if ($tail === '') {
                continue;
            }
            $base = $level === WorldKnowledgeValues::LEVEL_ADVANCED && trim($advancedText) === ''
                ? $basicText
                : $result[$level];
            $result[$level] = WorldKnowledgeRules::joinWithin($base, $tail, WorldKnowledgeRules::MAX_ARTICLE_CHARS);
            $result['rules'][$level] = array_values(array_unique(array_filter(
                array_column($chunks, 'rule'),
                static fn (string $rule): bool => $rule !== ''
            )));
            $result['tails'][$level] = $tail;
        }

        return $result;
    }

    /**
     * The fired rules' appends of one scope by topic, oldest first (by the game time the last of its stages was reached).
     *
     * @param array{db: ?object, playthrough: string, gamets: int, player: string} $scope
     * @return array<string, list<array{rule: string, basic: string, advanced: string}>>
     */
    private static function appends(array $scope): array
    {
        $key = $scope['playthrough'] . '|' . $scope['gamets'];
        if (isset(self::$byTopic[$key])) {
            return self::$byTopic[$key];
        }
        self::$byTopic = [$key => []];
        try {
            $rules = QuestStageRules::load();
            $stages = QuestMilestone::reachedStages($scope['db'], $scope['playthrough'], $scope['gamets'], self::MAX_STAGES);
        } catch (Throwable $exception) {
            \Synth\Lib\Logger::log(\Synth\Lib\Logger::WARN, 'QuestStageUpdates', 'Quest-stage updates were not read (' . $exception::class . ').');
            return [];
        }
        // Milestones keep the game's FormID; the rules key on the plugin-local one.
        $reached = [];
        $triggers = [];
        foreach ($stages as $stage) {
            $formId = \synthExtractLocalFormIdFromRuntimeFormId($stage['quest_form_id']);
            $stageKey = QuestStageRules::key($stage['quest_plugin'], $formId, $stage['stage']);
            $reached[$stageKey] = min($reached[$stageKey] ?? PHP_INT_MAX, $stage['gamets']);
            $triggers[$stageKey] = [$stage['quest_plugin'], $formId, $stage['stage']];
        }
        $fired = [];
        foreach ($triggers as $stageKey => [$plugin, $formId, $stage]) {
            foreach ($rules->fired($plugin, $formId, $stage, $reached) as $rule) {
                $gamets = $reached[$stageKey];
                foreach ($rule['trigger']['requires'] ?? [] as $required) {
                    $gamets = max($gamets, $reached[QuestStageRules::key($required['plugin'], $required['form_id'], $required['stage'])]);
                }
                $fired[] = [$gamets, $rule['id'], $rule];
            }
        }
        sort($fired);
        $byTopic = [];
        foreach ($fired as [, , $rule]) {
            foreach ($rule['appends'] as $append) {
                $byTopic[$append['topic']][] = ['rule' => $rule['id'], 'basic' => trim($append['basic_text'] ?? ''),
                    'advanced' => trim($append['advanced_text'] ?? '')];
            }
        }

        return self::$byTopic[$key] = $byTopic;
    }

    /** @return array{db: ?object, playthrough: string, gamets: int, player: string}|null the bound native turn, else the legacy request's globals */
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

        return ['db' => \Synth\Bootstrap::db() ?? null, 'playthrough' => $playthrough,
            'gamets' => is_array($world) ? max(0, intval($world['game_time_ticks'] ?? 0)) : 0,
            'player' => strval($player['display_name'] ?? '')];
    }
}

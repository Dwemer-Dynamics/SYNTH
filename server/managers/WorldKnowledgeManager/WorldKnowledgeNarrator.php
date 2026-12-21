<?php

/**
 * Finds the Fallout 4 World Knowledge articles a named narrator knows for its scene and player line.
 *
 * A narrator is not an NPC: it has no actor identity or stored NPC knowledge tags, so its caller
 * supplies the narrator's knowledge tags and profile ID. Topics, tier evaluation, quest-stage
 * appends and character bounds follow WorldKnowledgeRules with strict narrator boundaries:
 * - Tags with no positive tag (null, blank, or only common, esoteric or !tag) know everything:
 *   every level and every append of each candidate topic, whatever its tags. Positive tags narrow
 *   it to exactly what an NPC with those tags knows.
 * - No topic routing, no forced location/race, no audit write, and no own-subject exclusion.
 * - Settings resolve from the narrator's profile -> defaults profile -> global settings -> defaults,
 *   and honor context.prompt_excluded_sections ("knowledge").
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\DbManager\Dao\GeneralSettingsDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\Doctrine\EntityManagerFactory;
use Throwable;

require_once __DIR__ . '/WorldKnowledgeValues.php';
require_once __DIR__ . '/WorldKnowledgeRules.php';
require_once __DIR__ . '/QuestStageUpdates.php';
require_once __DIR__ . '/Native/worldknowledge_retrieval.php';
require_once __DIR__ . '/Native/worldknowledge_runtime.php';

final class WorldKnowledgeNarrator
{
    private const EXCLUDED_SECTION = 'knowledge';

    /**
     * Returns the bounded articles the narrator knows for this place and line, best first.
     *
     * @param string|null $knowledgeTags Comma-separated knowledge tags for the narrator; no positive tag means it knows all.
     * @param int|null $profileId Narrator's profile ID; null falls back to the defaults profile then global.
     * @param string|null $locationName Current location name, when available.
     * @param string|null $playerText Latest player line, when available.
     * @param object|null $db Explicit database handle; null uses Bootstrap::db().
     * @param string|null $playthroughId Optional playthrough ID for QuestStageUpdates appends.
     * @param int $gamets Optional loaded game time ticks for QuestStageUpdates appends.
     * @param string $playerName Optional player display name for {{player}} substitution.
     * @return list<array{topic: string, source: string, access: string, content: string}>
     */
    public static function knowledgeFor(
        ?string $knowledgeTags,
        ?int $profileId,
        ?string $locationName,
        ?string $playerText = null,
        ?object $db = null,
        ?string $playthroughId = null,
        int $gamets = 0,
        string $playerName = ''
    ): array {
        $tags = WorldKnowledgeRules::npcTags($knowledgeTags);
        $knowsAll = $tags === [];

        $db ??= \Synth\Bootstrap::db();
        if (!is_object($db)) {
            return [];
        }

        $settings = self::resolveSettings($db, $profileId);
        if (!$settings['enabled'] || $settings['excluded']) {
            return [];
        }

        $index = \synthWorldKnowledgeFetchSearchIndex($db);
        if ($index === []) {
            return [];
        }

        // Current location remains a candidate while World Knowledge is enabled; no routing or forced context.
        $groups = WorldKnowledgeRules::topicGroups($index, $locationName, $playerText);
        $topics = WorldKnowledgeRules::orderTopics($groups['line'], $groups['location']);
        if ($topics === []) {
            return [];
        }

        $rowsByTopic = \synthWorldKnowledgeFetchArticlesByTopics($db, $topics);
        if ($rowsByTopic === []) {
            return [];
        }

        $boundQuestUpdates = $playthroughId !== null && $playthroughId !== '';
        if ($boundQuestUpdates) {
            QuestStageUpdates::bind($db, $playthroughId, $gamets, $playerName);
        }

        try {
            $known = [];
            $narratorQuestView = [
                'schema' => 'synth.quest.access.v1',
                'perspective' => 'narrator',
                'observation' => 'unavailable',
                'roles' => [],
            ];
            foreach ($topics as $topic) {
                $row = $rowsByTopic[$topic] ?? null;
                if (!is_array($row)) {
                    continue;
                }
                $article = self::selectForNarrator($topic, $row, $tags, $narratorQuestView, $knowsAll);
                if ($article !== null) {
                    $known[] = $article;
                }
            }

            return WorldKnowledgeRules::boundArticles($known, $settings['max_articles']);
        } finally {
            if ($boundQuestUpdates) {
                QuestStageUpdates::bind(null, '', 0, '');
            }
        }
    }

    /**
     * Evaluates one candidate row for a narrator: no own-subject exclusion and no NPC gameplay
     * acquaintances, while preserving QuestStageUpdates appends and reviewed quest-access policy.
     * When $knowsAll is true (no positive tags), tier class-tag gating is bypassed so every
     * non-protected level and append of each candidate topic is readable (while reviewed quest
     * topics still use reviewed safe descriptions and unreviewed quest_* topics stay fail-closed);
     * otherwise Fallout prewar isolation and WorldKnowledgeRules tier semantics apply.
     *
     * @param array<string, mixed> $row
     * @param list<string> $tags
     * @param array<string, mixed> $questView
     * @param bool $knowsAll Bypasses tier class-tag gating while honoring reviewed quest-access gates.
     * @return array{topic: string, source: string, access: string, content: string, tail?: string}|null
     */
    private static function selectForNarrator(string $topic, array $row, array $tags, array $questView, bool $knowsAll = false): ?array
    {
        $questGates = \synthWorldKnowledgeQuestAccessGates($row, $questView);
        $advancedText = trim(strval($questGates === null
            ? ($row['topic_desc'] ?? '')
            : ($questGates['advanced']['description'] ?? '')));
        $basicText = trim(strval($questGates === null
            ? ($row['topic_desc_basic'] ?? '')
            : ($questGates['basic']['description'] ?? '')));

        $questRules = ['advanced' => [], 'basic' => []];
        $tails = ['advanced' => '', 'basic' => ''];
        if ($questGates === null) {
            $updated = QuestStageUpdates::texts($row, $advancedText, $basicText);
            $advancedText = $updated['advanced'];
            $basicText = $updated['basic'];
            $questRules = $updated['rules'];
            $tails = $updated['tails'] ?? ['advanced' => '', 'basic' => ''];
        }

        $standalone = ($row['standalone'] ?? false) === true
            || strval($row['source_kind'] ?? '') === WorldKnowledgeRules::SOURCE_CUSTOM;
        $advancedQuestAllowed = $questGates === null || ($questGates['advanced']['allowed'] ?? false) === true;
        $basicQuestAllowed = $questGates === null || ($questGates['basic']['allowed'] ?? false) === true;

        $advancedAllowed = $advancedQuestAllowed && ($knowsAll || \synthWorldKnowledgeClassDecision(
            strval($row['knowledge_class'] ?? ''),
            $tags,
            false,
            $standalone
        )['allowed']);
        if ($advancedAllowed && $advancedText !== '') {
            $decision = [
                'topic' => $topic,
                'level' => WorldKnowledgeValues::LEVEL_ADVANCED,
                'quest_rules' => $questRules['advanced'],
                'tail' => $tails['advanced'],
            ];
            $article = [
                'topic' => $topic,
                'source' => \synthWorldKnowledgeArticleSource($row, $decision, ''),
                'access' => WorldKnowledgeValues::LEVEL_ADVANCED,
                'content' => $advancedText,
            ];
            if ($tails['advanced'] !== '') {
                $article['tail'] = $tails['advanced'];
            }

            return $article;
        }

        $basicAllowed = $basicQuestAllowed && ($knowsAll || \synthWorldKnowledgeClassDecision(
            strval($row['knowledge_class_basic'] ?? ''),
            $tags,
            true,
            $standalone
        )['allowed']);
        if ($basicAllowed && $basicText !== '') {
            $decision = [
                'topic' => $topic,
                'level' => WorldKnowledgeValues::LEVEL_BASIC,
                'quest_rules' => $questRules['basic'],
                'tail' => $tails['basic'],
            ];
            $article = [
                'topic' => $topic,
                'source' => \synthWorldKnowledgeArticleSource($row, $decision, ''),
                'access' => WorldKnowledgeValues::LEVEL_BASIC,
                'content' => $basicText,
            ];
            if ($tails['basic'] !== '') {
                $article['tail'] = $tails['basic'];
            }

            return $article;
        }

        return null;
    }

    /**
     * Resolves narrator settings across narrator profile -> defaults profile -> global -> defaults.
     *
     * @return array{enabled: bool, max_articles: int, excluded: bool}
     */
    private static function resolveSettings(object $db, ?int $profileId): array
    {
        $layers = [];
        $seenProfiles = [];
        $pushProfile = static function (?int $id) use ($db, &$layers, &$seenProfiles): void {
            if ($id === null || $id <= 0 || isset($seenProfiles[$id])) {
                return;
            }
            $seenProfiles[$id] = true;
            $meta = self::profileSettings($db, $id);
            if ($meta !== []) {
                $layers[] = $meta;
            }
        };

        $pushProfile($profileId);
        foreach (self::defaultProfileIds($db) as $defaultId) {
            $pushProfile($defaultId);
        }
        $layers[] = self::globalSettings($db);

        $enabledRaw = self::firstDefined($layers, ['WORLDKNOWLEDGE_INFINIUM', 'worldknowledge.enabled']);
        $enabled = $enabledRaw === null ? true : self::toBool($enabledRaw, true);

        $limitRaw = self::firstDefined($layers, ['WORLDKNOWLEDGE_RESULT_LIMIT', 'worldknowledge.max_articles']);
        $maxArticles = $limitRaw === null ? WorldKnowledgeRules::DEFAULT_ARTICLES : intval($limitRaw);
        $maxArticles = max(1, min(WorldKnowledgeRules::MAX_ARTICLES, $maxArticles));

        $excludedRaw = self::firstDefined($layers, ['context.prompt_excluded_sections', 'PROMPT_EXCLUDED_SECTIONS']);
        $excluded = self::sectionExcluded($excludedRaw, self::EXCLUDED_SECTION);

        return [
            'enabled' => $enabled,
            'max_articles' => $maxArticles,
            'excluded' => $excluded,
        ];
    }

    /**
     * @param list<array<string, mixed>> $layers
     * @param list<string> $keys
     */
    private static function firstDefined(array $layers, array $keys): mixed
    {
        foreach ($layers as $layer) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $layer) && $layer[$key] !== null && $layer[$key] !== '') {
                    return $layer[$key];
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function profileSettings(object $db, int $profileId): array
    {
        try {
            $row = null;
            if ($db instanceof \sql) {
                $row = ProfileDao::current($db)->rowById($profileId);
            } elseif (method_exists($db, 'fetchOne')) {
                $fetched = $db->fetchOne('SELECT metadata FROM public.core_profiles WHERE id = ' . $profileId . ' LIMIT 1');
                $row = is_array($fetched) ? $fetched : null;
            }
            if (!is_array($row)) {
                return [];
            }
            $meta = $row['metadata'] ?? [];
            if (is_string($meta)) {
                $meta = json_decode($meta, true);
            }
            if (!is_array($meta)) {
                return [];
            }
            $flat = $meta;
            if (isset($meta['settings']) && is_array($meta['settings'])) {
                $flat = array_merge($meta, $meta['settings']);
            }

            return $flat;
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<int> */
    private static function defaultProfileIds(object $db): array
    {
        $ids = [];
        try {
            if ($db instanceof \sql) {
                $connection = EntityManagerFactory::forSharedSession($db)->getConnection();
                $narratorDefault = $connection->fetchOne(
                    "SELECT id FROM public.core_profiles WHERE default_narrator = '1' ORDER BY id ASC LIMIT 1"
                );
                if ($narratorDefault !== false && $narratorDefault !== null && (int) $narratorDefault > 0) {
                    $ids[] = (int) $narratorDefault;
                }
                $npcDefault = ProfileDao::current($db)->defaultNpcId();
                if ($npcDefault !== null && $npcDefault > 0 && !in_array($npcDefault, $ids, true)) {
                    $ids[] = $npcDefault;
                }

                return $ids;
            }
            if (method_exists($db, 'fetchOne')) {
                foreach (['default_narrator', 'default_npc'] as $column) {
                    $row = $db->fetchOne(
                        "SELECT id FROM public.core_profiles WHERE {$column} = '1' ORDER BY id ASC LIMIT 1"
                    );
                    if (is_array($row) && isset($row['id']) && intval($row['id']) > 0) {
                        $id = intval($row['id']);
                        if (!in_array($id, $ids, true)) {
                            $ids[] = $id;
                        }
                    }
                }
            }
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return $ids;
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private static function globalSettings(object $db): array
    {
        $keys = [
            'WORLDKNOWLEDGE_INFINIUM',
            'worldknowledge.enabled',
            'WORLDKNOWLEDGE_RESULT_LIMIT',
            'worldknowledge.max_articles',
            'context.prompt_excluded_sections',
            'PROMPT_EXCLUDED_SECTIONS',
        ];
        try {
            if ($db instanceof \sql) {
                return (new GeneralSettingsDao($db))->values($keys);
            }
            if (method_exists($db, 'fetchAll') && method_exists($db, 'escapeLiteral')) {
                $in = implode(',', array_map(static fn (string $k): string => $db->escapeLiteral($k), $keys));
                $rows = $db->fetchAll(
                    "SELECT config_key, config_value FROM public.core_config_setting WHERE scope = 'general' AND config_key IN ({$in})"
                );
                $result = [];
                if (is_array($rows)) {
                    foreach ($rows as $row) {
                        if (is_array($row) && isset($row['config_key'])) {
                            $result[strval($row['config_key'])] = $row['config_value'] ?? null;
                        }
                    }
                }

                return $result;
            }
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    private static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }

        return !in_array(strtolower(trim(strval($value))), ['0', 'false', 'no', 'off'], true);
    }

    private static function sectionExcluded(mixed $value, string $section): bool
    {
        if ($value === null || $value === '' || $value === false) {
            return false;
        }
        $items = [];
        if (is_array($value)) {
            $items = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            } else {
                $items = preg_split('/\s*[,;|]\s*/', $trimmed) ?: [];
            }
        }
        $target = strtolower(trim($section));
        foreach ($items as $item) {
            if (is_scalar($item) && strtolower(trim(strval($item))) === $target) {
                return true;
            }
        }

        return false;
    }
}

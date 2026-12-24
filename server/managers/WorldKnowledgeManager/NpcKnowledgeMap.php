<?php

/**
 * Builds the full-catalog World Knowledge map for one NPC: every article it can read in the active
 * playthrough across the 1,014+ stock catalog, additive core_worldknowledge_custom overlays,
 * dynamic core_worldknowledge_update appends (rules, manual facts, gameplay knows/facts), and
 * unmaterialized reached quest-stage rules, grouped by what opened each article.
 *
 * Enforces every Fallout 4 runtime invariant:
 * - PersonSubjects::isOwnArticle() own-article exclusion
 * - NpcKnowledgeTags::effective() + K3 PersonSubjects::readerTags() (stripped esoteric/common/blocked, !tag exclusions)
 * - !tag > knowall, denial-only open, standalone advanced common
 * - Fallout 4 prewar base-ID isolation (2077 readers only read articles explicitly tagged prewar)
 * - Reviewed quest-access gates (synthWorldKnowledgeQuestAccessGates)
 * - Respects WORLDKNOWLEDGE_INFINIUM, WORLDKNOWLEDGE_UPDATES_ENABLED/SHADOW, WORLDKNOWLEDGE_GAMEPLAY/SHADOW,
 *   WORLDKNOWLEDGE_RUMORS_LEGENDARY_LORE, and per-NPC/profile WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeUpdateDao;
use Synth\Core\Entities\System\AiQuest;
use Synth\Managers\ConfigManager\ConfigManager;
use Throwable;

require_once __DIR__ . '/Native/worldknowledge_runtime.php';
require_once __DIR__ . '/Native/worldknowledge_topic.php';

final class NpcKnowledgeMap
{
    public const SCOPE = 'full_catalog';
    public const RECENT_DAYS = 7;

    private const MAX_UPDATES_PER_TOPIC = 20;
    private const MAX_KNOWS_PER_TOPIC = 512;

    /** Group kind display order; common knowledge is last and collapsed by default. */
    private const KIND_ORDER = [
        'play' => 0,
        'name' => 1,
        'region' => 2,
        'faction' => 3,
        'tag' => 4,
        'knowall' => 5,
        'common' => 6,
    ];

    /**
     * Returns the full-catalog knowledge map for one NPC, or null if the NPC does not exist.
     * Articles opened only by common/unrestricted knowledge are always counted in groups, and
     * listed in items when $withCommon is true.
     *
     * @return array<string, mixed>|null
     */
    public static function build(int $npcId, bool $withCommon = false, ?object $db = null): ?array
    {
        $ctx = self::readerContext($npcId, $db);
        if ($ctx === null) {
            return null;
        }

        $conn = WorldKnowledgeUpdateRules::connection($db);
        $playthroughId = $ctx['playthrough_id'];
        $nowGamets = $ctx['now_gamets'];
        $settings = $ctx['settings'];
        $tags = $ctx['tags'];
        $prewar = $ctx['prewar'];
        $npcRow = $ctx['npc_row'];
        $questView = $ctx['quest_view'];

        $dynamicByTopic = self::loadDynamicAppends($conn, $db, $playthroughId, $nowGamets, $settings);
        $gainsByTopic = ($settings['gameplay_reaches_prompts'] && $playthroughId !== '')
            ? self::loadGameplayGains($conn, $playthroughId, $tags, $settings['npc_learns'], $nowGamets, $settings['legendary_lore'])
            : [];
        $recentSince = $nowGamets > 0 ? $nowGamets - self::RECENT_DAYS * GameplayKnowledge::GAMETS_PER_DAY : 0;

        $ownTopics = [];
        $nameTags = self::personNameTags($ctx['npc_name'], $npcRow);
        $items = [];
        $groups = [];
        $counts = [
            'catalog_scanned' => 0,
            'total' => 0,
            'shown' => 0,
            'common' => 0,
            'dynamic' => 0,
            'recent' => 0,
            'advanced' => 0,
            'basic' => 0,
            'stock' => 0,
            'custom' => 0,
        ];

        $articleDao = WorldknowledgeArticleDao::current($db);
        $articleDao->scanCombined(static function (array $row, array $combined) use (
            $npcRow,
            $db,
            $dynamicByTopic,
            $gainsByTopic,
            $tags,
            $prewar,
            $questView,
            $nowGamets,
            $nameTags,
            $recentSince,
            $withCommon,
            &$ownTopics,
            &$items,
            &$groups,
            &$counts
        ): void {
            $topic = (string) ($row['topic'] ?? '');
            if ($topic === '') {
                return;
            }
            $counts['catalog_scanned']++;
            $category = (string) ($row['category'] ?? '');

            if (PersonSubjects::isOwnArticle(['topic' => $topic, 'canonical_topic' => $topic, 'category' => $category], $npcRow, $db)) {
                $ownTopics[] = $topic;
                return;
            }

            $combined['dynamic'] = $dynamicByTopic[$topic] ?? [];
            $selected = self::selectForReader($topic, $combined, $tags, $prewar, $questView, $nowGamets);
            if ($selected === null) {
                return;
            }

            $gain = $gainsByTopic[$topic] ?? null;
            $group = self::classifyGroup($combined, $selected['access'], $tags, $nameTags, $prewar, $selected['fact_only']);
            if ($gain !== null && $group['kind'] === 'common') {
                $group = ['key' => 'play', 'kind' => 'play', 'label' => 'Learned in play', 'reason' => 'Learned in play'];
            }

            $recent = $gain !== null && $gain['gamets'] >= $recentSince && $gain['gamets'] > 0;
            $hasDynamic = str_contains($selected['source'], WorldKnowledgeRules::SOURCE_DYNAMIC_SUFFIX);

            $counts['total']++;
            if ($selected['access'] === WorldKnowledgeValues::LEVEL_ADVANCED) {
                $counts['advanced']++;
            } else {
                $counts['basic']++;
            }
            if (str_starts_with($selected['source'], WorldKnowledgeRules::SOURCE_CUSTOM)) {
                $counts['custom']++;
            } else {
                $counts['stock']++;
            }
            if ($group['kind'] === 'common') {
                $counts['common']++;
            }
            if ($gain !== null) {
                $counts['dynamic']++;
                if ($recent) {
                    $counts['recent']++;
                }
            }

            if (!isset($groups[$group['key']])) {
                $groups[$group['key']] = [
                    'key' => $group['key'],
                    'kind' => $group['kind'],
                    'label' => $group['label'],
                    'count' => 0,
                    'dynamic' => 0,
                    'recent' => 0,
                    'advanced' => 0,
                    'basic' => 0,
                    'collapsed' => $group['kind'] === 'common' && !$withCommon,
                ];
            }
            $groups[$group['key']]['count']++;
            if ($selected['access'] === WorldKnowledgeValues::LEVEL_ADVANCED) {
                $groups[$group['key']]['advanced']++;
            } else {
                $groups[$group['key']]['basic']++;
            }
            if ($gain !== null) {
                $groups[$group['key']]['dynamic']++;
                if ($recent) {
                    $groups[$group['key']]['recent']++;
                }
            }

            if ($group['kind'] === 'common' && !$withCommon) {
                return;
            }

            $counts['shown']++;
            $items[] = [
                'topic' => $topic,
                'category' => $category,
                'access' => $selected['access'],
                'source' => $selected['source'],
                'group' => $group['key'],
                'group_kind' => $group['kind'],
                'reason' => $group['reason'],
                'has_dynamic' => $hasDynamic,
                'gain' => $gain === null ? null : [
                    'kind' => $gain['kind'],
                    'gamets' => $gain['gamets'],
                    'recent' => $recent,
                ],
            ];
        });

        $groupList = array_values($groups);
        usort($groupList, static function (array $a, array $b): int {
            $oa = self::KIND_ORDER[$a['kind']] ?? 99;
            $ob = self::KIND_ORDER[$b['kind']] ?? 99;
            if ($oa !== $ob) {
                return $oa <=> $ob;
            }
            if ($a['count'] !== $b['count']) {
                return $b['count'] <=> $a['count'];
            }

            return strcmp($a['label'], $b['label']);
        });

        usort($items, static function (array $a, array $b): int {
            $aGain = $a['gain'] !== null ? 0 : 1;
            $bGain = $b['gain'] !== null ? 0 : 1;
            if ($aGain !== $bGain) {
                return $aGain <=> $bGain;
            }
            $aAdv = $a['access'] === WorldKnowledgeValues::LEVEL_ADVANCED ? 0 : 1;
            $bAdv = $b['access'] === WorldKnowledgeValues::LEVEL_ADVANCED ? 0 : 1;
            if ($aAdv !== $bAdv) {
                return $aAdv <=> $bAdv;
            }

            return strcmp($a['topic'], $b['topic']);
        });

        $notices = [];
        if (!$settings['wk_enabled']) {
            $notices[] = 'World Knowledge is currently turned off in Settings; this preview shows what the NPC would read if enabled.';
        }
        if ($prewar) {
            $notices[] = 'Pre-War (2077) isolation is active for this NPC: only articles explicitly tagged prewar are readable.';
        }
        if ($ownTopics !== []) {
            $notices[] = 'This NPC\'s own person article (' . implode(', ', array_values(array_unique($ownTopics))) . ') is excluded, as in prompts.';
        }
        if ($settings['updates_shadow']) {
            $notices[] = 'World State dynamic updates are in Shadow mode and do not enter NPC prompts.';
        }
        if ($settings['gameplay_shadow']) {
            $notices[] = 'Gameplay learning is in Shadow mode and do not enter NPC prompts.';
        }
        if (!$settings['npc_learns'] && $settings['gameplay_reaches_prompts']) {
            $notices[] = 'Gameplay fact learning is disabled for this NPC (WORLDKNOWLEDGE_GAMEPLAY_NPC_LEARNS is off).';
        }

        return [
            'npc_id' => $npcId,
            'scope' => self::SCOPE,
            'with_common' => $withCommon,
            'playthrough_id' => $playthroughId !== '' ? $playthroughId : null,
            'gamets' => $nowGamets,
            'npc' => [
                'id' => $npcId,
                'name' => $ctx['npc_name'],
                'prewar' => $prewar,
                'tags' => $tags,
                'own_topics' => array_values(array_unique($ownTopics)),
                'learns' => $settings['npc_learns'],
            ],
            'settings' => [
                'enabled' => $settings['wk_enabled'],
                'updates_reach_prompts' => $settings['quest_reaches_prompts'],
                'updates_shadow' => $settings['updates_shadow'],
                'gameplay_reaches_prompts' => $settings['gameplay_reaches_prompts'],
                'gameplay_shadow' => $settings['gameplay_shadow'],
                'legendary_lore' => $settings['legendary_lore'],
                'npc_learns' => $settings['npc_learns'],
            ],
            'notices' => $notices,
            'counts' => $counts,
            'groups' => $groupList,
            'items' => $items,
        ];
    }

    /**
     * Exact reader preview for one topic as this NPC reads it: composed text (stock + custom + dynamic appends),
     * access level, source, group/why-known reason, and own-article marker. Returns null if NPC or article
     * is missing or unreadable by this NPC.
     *
     * @return array<string, mixed>|null
     */
    public static function article(int $npcId, string $topic, ?object $db = null): ?array
    {
        $canonical = WorldKnowledgeValues::canonicalTopic($topic);
        if ($canonical === '') {
            return null;
        }
        $ctx = self::readerContext($npcId, $db);
        if ($ctx === null) {
            return null;
        }

        $conn = WorldKnowledgeUpdateRules::connection($db);
        $playthroughId = $ctx['playthrough_id'];
        $nowGamets = $ctx['now_gamets'];
        $settings = $ctx['settings'];
        $tags = $ctx['tags'];
        $prewar = $ctx['prewar'];
        $npcRow = $ctx['npc_row'];
        $questView = $ctx['quest_view'];

        $articleDao = WorldknowledgeArticleDao::current($db);
        $combinedMap = $articleDao->findCombined([$canonical]);
        if (!isset($combinedMap[$canonical])) {
            return null;
        }

        $meta = $conn->fetchAssociative(
            "SELECT COALESCE(a.category, c.category, '') AS category
             FROM (SELECT canonical_topic, category FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic = :t1 LIMIT 1) a
             FULL OUTER JOIN (SELECT topic, category FROM public.core_worldknowledge_custom WHERE topic = :t2 LIMIT 1) c
               ON c.topic = a.canonical_topic",
            ['t1' => $canonical, 't2' => $canonical]
        );
        $category = is_array($meta) ? (string) ($meta['category'] ?? '') : '';
        $isOwn = PersonSubjects::isOwnArticle(['topic' => $canonical, 'canonical_topic' => $canonical, 'category' => $category], $npcRow, $db);
        if ($isOwn) {
            return null;
        }

        $dynamicByTopic = self::loadDynamicAppends($conn, $db, $playthroughId, $nowGamets, $settings, [$canonical]);
        $gainsByTopic = ($settings['gameplay_reaches_prompts'] && $playthroughId !== '')
            ? self::loadGameplayGains($conn, $playthroughId, $tags, $settings['npc_learns'], $nowGamets, $settings['legendary_lore'], [$canonical])
            : [];

        $combined = $combinedMap[$canonical];
        $combined['dynamic'] = $dynamicByTopic[$canonical] ?? [];

        $selected = self::selectForReader($canonical, $combined, $tags, $prewar, $questView, $nowGamets);
        if ($selected === null) {
            return null;
        }

        $nameTags = self::personNameTags($ctx['npc_name'], $npcRow);
        $gain = $gainsByTopic[$canonical] ?? null;
        $group = self::classifyGroup($combined, $selected['access'], $tags, $nameTags, $prewar, $selected['fact_only']);
        if ($gain !== null && $group['kind'] === 'common') {
            $group = ['key' => 'play', 'kind' => 'play', 'label' => 'Learned in play', 'reason' => 'Learned in play'];
        }

        $recentSince = $nowGamets > 0 ? $nowGamets - self::RECENT_DAYS * GameplayKnowledge::GAMETS_PER_DAY : 0;
        $recent = $gain !== null && $gain['gamets'] >= $recentSince && $gain['gamets'] > 0;

        $appendsPreview = [];
        foreach ($selected['readable_dynamic'] as $append) {
            $levelText = $selected['access'] === WorldKnowledgeValues::LEVEL_ADVANCED
                ? trim(implode("\n", array_filter([
                    trim((string) ($append['basic_text'] ?? '')),
                    trim((string) ($append['advanced_text'] ?? '')),
                ])))
                : trim((string) ($append['basic_text'] ?? ''));
            if ($levelText === '') {
                continue;
            }
            $appendsPreview[] = [
                'text' => str_replace('{{player}}', 'the Sole Survivor', $levelText),
                'gamets' => (int) ($append['gamets'] ?? 0),
                'dated' => (bool) ($append['dated'] ?? false),
                'gameplay' => ($append['audience'] ?? null) !== null,
            ];
        }

        return [
            'topic' => $canonical,
            'category' => $category,
            'source' => $selected['source'],
            'access' => $selected['access'],
            'content' => str_replace('{{player}}', 'the Sole Survivor', $selected['content']),
            'tail' => str_replace('{{player}}', 'the Sole Survivor', $selected['tail']),
            'own' => $isOwn,
            'group' => $group['key'],
            'group_kind' => $group['kind'],
            'group_label' => $group['label'],
            'reason' => $group['reason'],
            'dynamic_appends' => $appendsPreview,
            'gain' => $gain === null ? null : [
                'kind' => $gain['kind'],
                'gamets' => $gain['gamets'],
                'recent' => $recent,
            ],
        ];
    }

    /**
     * Loads NPC row, effective tags, prewar isolation state, playthrough, gamets, quest view, and settings.
     *
     * @return array<string, mixed>|null
     */
    private static function readerContext(int $npcId, ?object $db): ?array
    {
        if ($npcId < 1) {
            return null;
        }
        $conn = WorldKnowledgeUpdateRules::connection($db);
        $npcRow = $conn->fetchAssociative(
            'SELECT id, npc_name, profile_id, actor_identity_id, scope_playthrough_id,
                    worldknowledge_tags, race, metadata, extended_data
             FROM public.core_npc
             WHERE id = :id
             LIMIT 1',
            ['id' => $npcId]
        );
        if (!is_array($npcRow)) {
            return null;
        }

        foreach (['metadata', 'extended_data'] as $jsonCol) {
            if (is_string($npcRow[$jsonCol] ?? null) && $npcRow[$jsonCol] !== '') {
                $decoded = json_decode($npcRow[$jsonCol], true);
                if (is_array($decoded)) {
                    $npcRow[$jsonCol] = $decoded;
                }
            }
            if (!is_array($npcRow[$jsonCol] ?? null)) {
                $npcRow[$jsonCol] = [];
            }
        }

        $npcName = trim((string) ($npcRow['npc_name'] ?? ''));
        $storedTags = (string) ($npcRow['worldknowledge_tags'] ?? '');
        $storedEffective = NpcKnowledgeTags::effective($storedTags);
        $prewar = \synthWorldKnowledgeCurrentNpcIsPrewar($npcRow) || in_array('prewar', $storedEffective, true);

        $inherited = $prewar ? ['prewar'] : NpcKnowledgeTags::inherited($db, $npcRow, $npcName);
        $tags = $prewar ? ['prewar'] : NpcKnowledgeTags::effective($storedTags, $inherited);

        $playthroughId = '';
        try {
            $active = WorldKnowledgeWorldState::activePlaythroughId($db);
            if (is_string($active) && trim($active) !== '') {
                $playthroughId = trim($active);
            }
        } catch (Throwable) {
        }
        if ($playthroughId === '') {
            try {
                $session = AiQuest::loadedSession();
                if (is_string($session['playthrough_id'] ?? null) && trim($session['playthrough_id']) !== '') {
                    $playthroughId = trim($session['playthrough_id']);
                }
            } catch (Throwable) {
            }
        }
        if ($playthroughId === '' && is_string($npcRow['scope_playthrough_id'] ?? null)) {
            $playthroughId = trim($npcRow['scope_playthrough_id']);
        }

        $nowGamets = $playthroughId !== '' ? self::latestGamets($conn, $playthroughId) : 0;
        $questView = [
            'schema' => 'synth.quest.access.v1',
            'perspective' => 'npc',
            'observation' => 'unavailable',
            'roles' => [],
        ];

        $settings = self::resolveSettings($conn, $npcRow);

        return [
            'npc_row' => $npcRow,
            'npc_name' => $npcName,
            'tags' => $tags,
            'prewar' => $prewar,
            'playthrough_id' => $playthroughId,
            'now_gamets' => $nowGamets,
            'quest_view' => $questView,
            'settings' => $settings,
        ];
    }

    /** @return array<string, bool> */
    private static function resolveSettings(\Doctrine\DBAL\Connection $conn, array $npcRow): array
    {
        $gp = WorldKnowledgeGameplaySettings::load();
        $wkEnabled = true;
        $profileSettings = [];
        try {
            $config = ConfigManager::shared();
            $stored = $config->getMany(ConfigManager::EDITABLE_SCOPE, ['WORLDKNOWLEDGE_INFINIUM']);
            if (array_key_exists('WORLDKNOWLEDGE_INFINIUM', $stored)) {
                $wkEnabled = filter_var($stored['WORLDKNOWLEDGE_INFINIUM'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
            }
        } catch (Throwable) {
        }

        $profileId = (int) ($npcRow['profile_id'] ?? 0);
        if ($profileId > 0) {
            try {
                $profMeta = $conn->fetchOne('SELECT metadata FROM public.core_profiles WHERE id = :id LIMIT 1', ['id' => $profileId]);
                if (is_string($profMeta) && $profMeta !== '') {
                    $decoded = json_decode($profMeta, true);
                    if (is_array($decoded)) {
                        $profileSettings = $decoded;
                    }
                }
            } catch (Throwable) {
            }
        }

        $npcSettings = array_merge(
            is_array($npcRow['metadata'] ?? null) ? $npcRow['metadata'] : [],
            is_array($npcRow['extended_data'] ?? null) ? $npcRow['extended_data'] : []
        );
        $npcLearns = $gp->learns($profileSettings, $npcSettings);

        return [
            'wk_enabled' => $wkEnabled,
            'updates_enabled' => $gp->updatesEnabled,
            'updates_shadow' => $gp->updatesShadow,
            'quest_reaches_prompts' => $gp->updatesEnabled && !$gp->updatesShadow,
            'gameplay_enabled' => $gp->enabled,
            'gameplay_shadow' => $gp->shadow,
            'gameplay_reaches_prompts' => $gp->enabled && !$gp->shadow,
            'legendary_lore' => $gp->severity->legendaryLore,
            'npc_learns' => $npcLearns,
        ];
    }

    private static function latestGamets(\Doctrine\DBAL\Connection $conn, string $playthroughId): int
    {
        try {
            return (int) ($conn->fetchOne(
                "SELECT GREATEST(
                    COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_update WHERE playthrough_id = :pt), 0),
                    COALESCE((SELECT MAX(gamets) FROM public.core_quest_milestone WHERE playthrough_id = :pt), 0),
                    COALESCE((SELECT MAX(gamets) FROM public.core_worldknowledge_fact WHERE playthrough_id = :pt), 0),
                    COALESCE((SELECT MAX(gamets) FROM public.core_context_event WHERE gamets > 0), 0)
                )",
                ['pt' => $playthroughId]
            ) ?: 0);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Loads active dynamic appends (rules, manual facts, gameplay knows/facts) plus any unmaterialized
     * reached Fallout 4 quest-stage rules, keyed by canonical topic.
     *
     * @param list<string>|null $onlyTopics
     * @return array<string, list<array<string, mixed>>>
     */
    private static function loadDynamicAppends(
        \Doctrine\DBAL\Connection $conn,
        ?object $db,
        string $playthroughId,
        int $nowGamets,
        array $settings,
        ?array $onlyTopics = null
    ): array {
        if ($playthroughId === '' || (!$settings['quest_reaches_prompts'] && !$settings['gameplay_reaches_prompts'])) {
            return [];
        }

        $updateDao = WorldKnowledgeUpdateDao::current($db);
        $topics = $onlyTopics ?? $updateDao->activeTopics($playthroughId);
        $byTopic = [];
        if ($topics !== []) {
            $liveSql = '(u.expires_gamets IS NULL OR u.expires_gamets > :now OR EXISTS ('
                . "SELECT 1 FROM public.core_worldknowledge_update r WHERE r.parent_update_id = u.update_id "
                . "AND r.gameplay_kind = 'renew' AND r.status = 'active' AND r.expires_gamets > :now AND r.gamets <= :now))";
            $rows = $conn->fetchAllAssociative(
                'SELECT topic, basic_text, basic_tags, advanced_text, advanced_tags, gamets, dated, audience FROM ('
                . 'SELECT u.topic, u.basic_text, u.basic_tags, u.advanced_text, u.advanced_tags, u.gamets, u.gametm, u.update_id, '
                . "(u.milestone_id IS NULL OR m.source = 'event') AS dated, "
                . "CASE WHEN u.gameplay_kind = 'fact' THEN concat_ws(',', u.audience_tags, (SELECT string_agg(s.audience_tags, ',') "
                . "FROM public.core_worldknowledge_update s WHERE s.parent_update_id = u.update_id AND s.gameplay_kind IN ('spread', 'renew') AND s.status = 'active')) END AS audience, "
                . "COALESCE(u.gameplay_kind = 'knows', false) AS knows, "
                . "row_number() OVER (PARTITION BY u.topic, COALESCE(u.gameplay_kind = 'knows', false) "
                . 'ORDER BY u.gamets DESC, u.gametm DESC, u.update_id DESC) AS newest '
                . 'FROM public.core_worldknowledge_update u '
                . 'LEFT JOIN public.core_quest_milestone m ON m.id = u.milestone_id '
                . "WHERE u.playthrough_id = :playthrough AND u.status = 'active' AND u.topic IN (:topics) "
                . "AND COALESCE((u.provenance ->> 'shadow')::boolean, false) = false "
                . "AND (u.rule_id IS NULL OR NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_update_rule dr WHERE dr.rule_id = u.rule_id AND dr.status = 'disabled')) "
                . "AND ((u.gameplay_kind IS NULL AND :quest AND u.source IN ('rule', 'manual', 'model')) OR (u.gameplay_kind IS NOT NULL AND :gameplay)) "
                . "AND u.gameplay_kind IS DISTINCT FROM 'spread' AND u.gameplay_kind IS DISTINCT FROM 'renew' "
                . 'AND (' . $liveSql . ($settings['legendary_lore'] ? " OR (u.gameplay_kind = 'fact' AND u.provenance ->> 'severity' = 'legendary')" : '') . ')) d '
                . 'WHERE d.newest <= CASE WHEN d.knows THEN ' . self::MAX_KNOWS_PER_TOPIC . ' ELSE ' . self::MAX_UPDATES_PER_TOPIC . ' END '
                . 'ORDER BY topic, gamets, gametm, update_id',
                [
                    'playthrough' => $playthroughId,
                    'topics' => $topics,
                    'quest' => $settings['quest_reaches_prompts'],
                    'gameplay' => $settings['gameplay_reaches_prompts'],
                    'now' => $nowGamets,
                ],
                ['topics' => ArrayParameterType::STRING, 'quest' => ParameterType::BOOLEAN, 'gameplay' => ParameterType::BOOLEAN]
            );
            foreach ($rows as $row) {
                $byTopic[(string) $row['topic']][] = [
                    'basic_text' => $row['basic_text'] === null ? null : (string) $row['basic_text'],
                    'basic_tags' => $row['basic_tags'] === null ? null : (string) $row['basic_tags'],
                    'advanced_text' => $row['advanced_text'] === null ? null : (string) $row['advanced_text'],
                    'advanced_tags' => $row['advanced_tags'] === null ? null : (string) $row['advanced_tags'],
                    'gamets' => (int) $row['gamets'],
                    'dated' => (bool) $row['dated'],
                    'audience' => $row['audience'] === null ? null : WorldKnowledgeValues::parseTags((string) $row['audience']),
                ];
            }
        }

        if (!$settings['npc_learns']) {
            foreach ($byTopic as $t => $appends) {
                $byTopic[$t] = array_values(array_filter(
                    $appends,
                    static fn (array $append): bool => ($append['audience'] ?? null) === null
                ));
            }
        }

        if ($settings['quest_reaches_prompts']) {
            try {
                $materialized = [];
                $matRows = $conn->fetchAllAssociative(
                    "SELECT rule_id, append_index FROM public.core_worldknowledge_update
                     WHERE playthrough_id = :pt AND source = 'rule' AND rule_id IS NOT NULL",
                    ['pt' => $playthroughId]
                );
                foreach ($matRows as $mr) {
                    $materialized[(string) $mr['rule_id'] . '#' . (int) ($mr['append_index'] ?? 0)] = true;
                }

                $milestoneRows = $conn->fetchAllAssociative(
                    'SELECT quest_plugin, quest_form_id, quest_name, kind, stage, failed, source, gamets
                     FROM public.core_quest_milestone
                     WHERE playthrough_id = :pt AND (CAST(:now AS bigint) <= 0 OR gamets <= :now)
                     ORDER BY gamets ASC, id ASC',
                    ['pt' => $playthroughId, 'now' => $nowGamets]
                );
                if ($milestoneRows !== []) {
                    $held = [];
                    $failedKeys = [];
                    $datedByKey = [];
                    $orderedKeys = [];
                    foreach ($milestoneRows as $msRow) {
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
                    if ($orderedKeys !== []) {
                        $rules = WorldKnowledgeUpdateRules::current($db);
                        $onlyMap = $onlyTopics !== null ? array_flip($onlyTopics) : null;
                        foreach ($rules->matches($orderedKeys, $held, $failedKeys) as $match) {
                            $key = (string) $match['rule_id'] . '#' . (int) $match['append_index'];
                            if (isset($materialized[$key])) {
                                continue;
                            }
                            $append = $match['append'];
                            $topic = WorldKnowledgeValues::canonicalTopic((string) ($append['topic'] ?? ''));
                            if ($topic === '' || ($onlyMap !== null && !isset($onlyMap[$topic]))) {
                                continue;
                            }
                            $byTopic[$topic][] = [
                                'basic_text' => $append['basic_text'] ?? null,
                                'basic_tags' => $append['basic_tags'] ?? null,
                                'advanced_text' => $append['advanced_text'] ?? null,
                                'advanced_tags' => $append['advanced_tags'] ?? null,
                                'gamets' => (int) ($held[$match['trigger_key']] ?? 0),
                                'dated' => (bool) ($datedByKey[$match['trigger_key']] ?? false),
                                'audience' => null,
                            ];
                        }
                    }
                }
            } catch (Throwable) {
            }
        }

        return $byTopic;
    }

    /**
     * Collects gameplay gains (knows + readable facts/rumors) per topic for this NPC.
     *
     * @param list<string> $tags
     * @param list<string>|null $onlyTopics
     * @return array<string, array{kind: string, gamets: int}>
     */
    private static function loadGameplayGains(
        \Doctrine\DBAL\Connection $conn,
        string $playthroughId,
        array $tags,
        bool $npcLearns,
        int $nowGamets,
        bool $legendaryLore,
        ?array $onlyTopics = null
    ): array {
        if ($playthroughId === '' || $tags === []) {
            return [];
        }

        $tagSet = array_flip($tags);
        $params = ['pt' => $playthroughId, 'now' => $nowGamets];
        $topicClause = '';
        if ($onlyTopics !== null && $onlyTopics !== []) {
            $placeholders = [];
            foreach ($onlyTopics as $i => $t) {
                $key = 't_' . $i;
                $placeholders[] = ':' . $key;
                $params[$key] = $t;
            }
            $topicClause = ' AND u.topic IN (' . implode(', ', $placeholders) . ')';
        }

        try {
            $rows = $conn->fetchAllAssociative(
                "SELECT u.update_id, u.topic, u.gameplay_kind, u.basic_tags, u.advanced_tags,
                        u.audience_tags, u.gamets, u.expires_gamets, u.provenance,
                        COALESCE((
                            SELECT string_agg(s.audience_tags, ',')
                            FROM public.core_worldknowledge_update s
                            WHERE s.parent_update_id = u.update_id
                              AND s.gameplay_kind = 'spread'
                              AND s.status = 'active'
                              AND (CAST(:now AS bigint) <= 0 OR s.gamets <= :now)
                        ), '') AS spread_audience,
                        (
                            SELECT MAX(r.expires_gamets)
                            FROM public.core_worldknowledge_update r
                            WHERE r.parent_update_id = u.update_id
                              AND r.gameplay_kind = 'renew'
                              AND r.status = 'active'
                        ) AS renewed_expires
                 FROM public.core_worldknowledge_update u
                 WHERE u.playthrough_id = :pt
                   AND u.source IN ('gameplay', 'manual')
                   AND u.status = 'active'
                   AND u.gameplay_kind IN ('knows', 'fact')
                   AND COALESCE((u.provenance ->> 'shadow')::boolean, false) = false
                   AND (CAST(:now AS bigint) <= 0 OR u.gamets <= :now)" . $topicClause . '
                 ORDER BY u.gamets DESC, u.update_id DESC',
                $params
            );
        } catch (Throwable) {
            return [];
        }

        $gains = [];
        foreach ($rows as $row) {
            $kind = (string) ($row['gameplay_kind'] ?? '');
            $topic = (string) ($row['topic'] ?? '');
            if ($topic === '') {
                continue;
            }
            if ($kind === 'fact' && !$npcLearns) {
                continue;
            }

            if ($kind === 'fact') {
                $expires = $row['renewed_expires'] !== null ? (int) $row['renewed_expires'] : ($row['expires_gamets'] !== null ? (int) $row['expires_gamets'] : null);
                $prov = is_string($row['provenance'] ?? null) ? json_decode($row['provenance'], true) : (is_array($row['provenance'] ?? null) ? $row['provenance'] : []);
                $isLegendary = ($prov['severity'] ?? '') === 'legendary';
                if ($expires !== null && $nowGamets > 0 && $expires <= $nowGamets && !($legendaryLore && $isLegendary)) {
                    continue;
                }
            }

            $matched = false;
            if ($kind === 'knows') {
                $grantTags = array_merge(
                    WorldKnowledgeValues::parseTags($row['basic_tags'] !== null ? (string) $row['basic_tags'] : null),
                    WorldKnowledgeValues::parseTags($row['advanced_tags'] !== null ? (string) $row['advanced_tags'] : null)
                );
                foreach ($grantTags as $gt) {
                    if ($gt !== '' && $gt[0] !== '!' && isset($tagSet[$gt])) {
                        $matched = true;
                        break;
                    }
                }
            } elseif ($kind === 'fact') {
                $aud = array_merge(
                    WorldKnowledgeValues::parseTags($row['audience_tags'] !== null ? (string) $row['audience_tags'] : null),
                    WorldKnowledgeValues::parseTags((string) ($row['spread_audience'] ?? ''))
                );
                if (in_array(WorldKnowledgeValues::TAG_COMMON, $aud, true)) {
                    $matched = true;
                } else {
                    foreach ($aud as $at) {
                        if ($at !== '' && $at[0] !== '!' && isset($tagSet[$at])) {
                            $matched = true;
                            break;
                        }
                    }
                }
            }

            if (!$matched) {
                continue;
            }

            $gamets = (int) ($row['gamets'] ?? 0);
            if (!isset($gains[$topic]) || $gamets > $gains[$topic]['gamets']) {
                $gains[$topic] = ['kind' => $kind, 'gamets' => $gamets];
            }
        }

        return $gains;
    }

    /**
     * Evaluates one combined article (factory + custom + dynamic) for the reader, enforcing Fallout 4
     * prewar isolation, reviewed quest-access gates, B5 unrestricted-tag merge, !tag > knowall,
     * denial-only open, standalone advanced common, DYNAMIC_TAIL_CHARS = 800, and gameplay-fact fallback.
     *
     * @param array<string, mixed> $combined
     * @param list<string> $tags
     * @param array<string, mixed> $questView
     * @return array{topic: string, source: string, access: string, content: string, tail: string, fact_only: bool, readable_dynamic: list<array<string, mixed>>}|null
     */
    private static function selectForReader(
        string $topic,
        array $combined,
        array $tags,
        bool $prewar,
        array $questView,
        int $nowGamets
    ): ?array {
        $factory = $combined['factory'] ?? null;
        $custom = $combined['custom'] ?? null;
        if ($factory === null && $custom === null) {
            return null;
        }

        $readableDynamic = [];
        foreach (($combined['dynamic'] ?? []) as $append) {
            $audience = $append['audience'] ?? null;
            if ($audience === null) {
                if (!$prewar) {
                    $readableDynamic[] = $append;
                }
                continue;
            }
            if ($prewar && !in_array('prewar', $audience, true)) {
                continue;
            }
            if (in_array(WorldKnowledgeValues::TAG_COMMON, $audience, true) || array_intersect($audience, $tags) !== []) {
                $readableDynamic[] = $append;
            }
        }

        $questGates = \synthWorldKnowledgeQuestAccessGates(['topic' => $topic, 'canonical_topic' => $topic], $questView);
        $standalone = $factory === null;

        foreach ([WorldKnowledgeValues::LEVEL_ADVANCED, WorldKnowledgeValues::LEVEL_BASIC] as $level) {
            if ($questGates !== null) {
                $gate = $questGates[$level] ?? null;
                if (!is_array($gate) || ($gate['allowed'] ?? false) !== true) {
                    continue;
                }
                $base = trim((string) ($gate['description'] ?? ''));
                if ($base === '') {
                    continue;
                }
                $staticTagsStr = WorldKnowledgeUpdateRules::mergeTags(
                    $factory[$level . '_tags'] ?? null,
                    $custom[$level . '_tags'] ?? null
                );
                $dynTagParts = [];
                foreach ($readableDynamic as $append) {
                    $dt = trim((string) ($append[$level . '_tags'] ?? ''));
                    if ($dt !== '') {
                        $dynTagParts[] = $dt;
                    }
                }
                $mergedTagsStr = WorldKnowledgeUpdateRules::mergeAccessTags($staticTagsStr, implode(',', $dynTagParts));
                $levelTags = WorldKnowledgeValues::parseTags($mergedTagsStr);
                if ($prewar) {
                    $positive = array_values(array_filter($levelTags, static fn (string $t): bool => $t !== '' && $t[0] !== '!'));
                    if (!in_array('prewar', $positive, true)) {
                        continue;
                    }
                }
                if (!WorldKnowledgeRules::levelAllows($levelTags, $tags, $level, $standalone)) {
                    continue;
                }
                $source = $standalone ? WorldKnowledgeRules::SOURCE_CUSTOM : WorldKnowledgeRules::SOURCE_FACTORY;

                return [
                    'topic' => $topic,
                    'source' => $source,
                    'access' => $level,
                    'content' => WorldKnowledgeRules::joinWithin($base, '', WorldKnowledgeRules::MAX_ARTICLE_CHARS),
                    'tail' => '',
                    'fact_only' => false,
                    'readable_dynamic' => [],
                ];
            }

            $factoryText = trim((string) ($factory[$level . '_text'] ?? ''));
            $customText = trim((string) ($custom[$level . '_text'] ?? ''));
            $base = implode("\n\n", array_filter([$factoryText, $customText], static fn (string $t): bool => $t !== ''));
            $dynamicText = self::formatDynamicTail($readableDynamic, $level, $level === WorldKnowledgeValues::LEVEL_ADVANCED, $nowGamets);

            if ($level === WorldKnowledgeValues::LEVEL_ADVANCED) {
                if ($base === '' && $dynamicText === '') {
                    continue;
                }
                if ($base === '') {
                    $basicFactory = trim((string) ($factory['basic_text'] ?? ''));
                    $basicCustom = trim((string) ($custom['basic_text'] ?? ''));
                    $base = implode("\n\n", array_filter([$basicFactory, $basicCustom], static fn (string $t): bool => $t !== ''));
                }
            }

            $content = WorldKnowledgeRules::joinWithin($base, $dynamicText, WorldKnowledgeRules::MAX_ARTICLE_CHARS);
            if ($content === '') {
                continue;
            }

            $staticTagsStr = WorldKnowledgeUpdateRules::mergeTags(
                $factory[$level . '_tags'] ?? null,
                $custom[$level . '_tags'] ?? null
            );
            $dynTagParts = [];
            foreach ($readableDynamic as $append) {
                $dt = trim((string) ($append[$level . '_tags'] ?? ''));
                if ($dt !== '') {
                    $dynTagParts[] = $dt;
                }
            }
            $mergedTagsStr = WorldKnowledgeUpdateRules::mergeAccessTags($staticTagsStr, implode(',', $dynTagParts));
            $levelTags = WorldKnowledgeValues::parseTags($mergedTagsStr);

            if ($prewar) {
                $positive = array_values(array_filter($levelTags, static fn (string $t): bool => $t !== '' && $t[0] !== '!'));
                if (!in_array('prewar', $positive, true)) {
                    continue;
                }
            }

            if (!WorldKnowledgeRules::levelAllows($levelTags, $tags, $level, $standalone)) {
                continue;
            }

            $source = WorldKnowledgeRules::SOURCE_FACTORY;
            if ($factory === null) {
                $source = WorldKnowledgeRules::SOURCE_CUSTOM;
            } elseif ($customText !== '' || trim((string) ($custom[$level . '_tags'] ?? '')) !== '') {
                $source = WorldKnowledgeRules::SOURCE_FACTORY_CUSTOM;
            }
            if ($dynamicText !== '' || $dynTagParts !== []) {
                $source .= WorldKnowledgeRules::SOURCE_DYNAMIC_SUFFIX;
            }

            return [
                'topic' => $topic,
                'source' => $source,
                'access' => $level,
                'content' => $content,
                'tail' => $dynamicText,
                'fact_only' => false,
                'readable_dynamic' => $readableDynamic,
            ];
        }

        if (!$prewar) {
            $facts = array_values(array_filter($readableDynamic, static fn (array $append): bool => ($append['audience'] ?? null) !== null));
            $factText = self::formatDynamicTail($facts, WorldKnowledgeValues::LEVEL_BASIC, false, $nowGamets);
            if ($factText !== '') {
                return [
                    'topic' => $topic,
                    'source' => ($standalone ? WorldKnowledgeRules::SOURCE_CUSTOM : WorldKnowledgeRules::SOURCE_FACTORY)
                        . WorldKnowledgeRules::SOURCE_DYNAMIC_SUFFIX,
                    'access' => WorldKnowledgeValues::LEVEL_BASIC,
                    'content' => $factText,
                    'tail' => $factText,
                    'fact_only' => true,
                    'readable_dynamic' => $facts,
                ];
            }
        }

        return null;
    }

    /**
     * Formats dynamic tail with relative game-time prefixes when dated, bounded to DYNAMIC_TAIL_CHARS (800).
     *
     * @param list<array<string, mixed>> $dynamic
     */
    private static function formatDynamicTail(array $dynamic, string $level, bool $withBasic, int $nowGamets): string
    {
        $parts = [];
        foreach ($dynamic as $append) {
            $lines = [];
            if ($withBasic) {
                $bt = trim((string) ($append['basic_text'] ?? ''));
                if ($bt !== '') {
                    $lines[] = $bt;
                }
            }
            $lt = trim((string) ($append[$level . '_text'] ?? ''));
            if ($lt !== '' && !in_array($lt, $lines, true)) {
                $lines[] = $lt;
            }
            if ($lines === []) {
                continue;
            }
            $text = implode(' ', $lines);
            if (!empty($append['dated']) && $nowGamets > 0 && (int) ($append['gamets'] ?? 0) > 0) {
                $prefix = WorldKnowledgeUpdateRules::relativeTimePrefix((int) $append['gamets'], $nowGamets);
                if ($prefix !== '') {
                    $text = $prefix . $text;
                }
            }
            $parts[] = $text;
        }
        if ($parts === []) {
            return '';
        }

        $kept = [];
        $used = 0;
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $chunk = $parts[$i];
            $len = mb_strlen($chunk, 'UTF-8');
            $sep = $kept === [] ? 0 : 2;
            if ($used + $sep + $len > WorldKnowledgeRules::DYNAMIC_TAIL_CHARS) {
                if ($kept === []) {
                    $kept[] = WorldKnowledgeRules::cutAtWord($chunk, WorldKnowledgeRules::DYNAMIC_TAIL_CHARS);
                }
                break;
            }
            array_unshift($kept, $chunk);
            $used += $sep + $len;
        }

        return implode("\n\n", $kept);
    }

    /**
     * Classifies what opened this level for the NPC: play, name, region, faction, tag, knowall, or common.
     *
     * @param array<string, mixed> $combined
     * @param list<string> $tags
     * @param list<string> $nameTags
     * @return array{key: string, kind: string, label: string, reason: string}
     */
    private static function classifyGroup(
        array $combined,
        string $level,
        array $tags,
        array $nameTags,
        bool $prewar,
        bool $factOnly
    ): array {
        if ($factOnly) {
            return [
                'key' => 'play',
                'kind' => 'play',
                'label' => 'Learned in play',
                'reason' => 'Gameplay fact or rumor witnessed or heard in play',
            ];
        }
        if ($prewar) {
            return [
                'key' => 'region:prewar',
                'kind' => 'region',
                'label' => 'Pre-War (2077)',
                'reason' => 'Pre-War (2077) isolation match',
            ];
        }

        $static = [];
        foreach (['factory', 'custom'] as $part) {
            array_push($static, ...WorldKnowledgeValues::parseTags($combined[$part][$level . '_tags'] ?? null));
        }
        $added = [];
        foreach (($combined['dynamic'] ?? []) as $append) {
            array_push($added, ...WorldKnowledgeValues::parseTags($append[$level . '_tags'] ?? null));
        }

        $staticPositive = array_values(array_filter($static, static fn (string $t): bool => $t !== '' && $t[0] !== '!'));
        $staticMatches = array_values(array_intersect($staticPositive, $tags));
        $addedPositive = array_values(array_filter($added, static fn (string $t): bool => $t !== '' && $t[0] !== '!'));
        $addedMatches = array_values(array_intersect($addedPositive, $tags));

        if ($staticMatches === [] && $addedMatches !== []) {
            return [
                'key' => 'play',
                'kind' => 'play',
                'label' => 'Learned in play',
                'reason' => 'Unlocked in play via dynamic tag: ' . $addedMatches[0],
            ];
        }
        if (array_intersect($staticMatches, $nameTags) !== []) {
            $matched = array_values(array_intersect($staticMatches, $nameTags))[0];

            return [
                'key' => 'name',
                'kind' => 'name',
                'label' => 'Knows personally',
                'reason' => 'Personal knowledge tag: ' . $matched,
            ];
        }

        $regionValues = array_values(array_unique(array_values(WorldKnowledgeGameplayRules::REGION_TAGS)));
        foreach ($staticMatches as $tag) {
            if (in_array($tag, $regionValues, true)) {
                return [
                    'key' => 'region:' . $tag,
                    'kind' => 'region',
                    'label' => self::label($tag),
                    'reason' => 'Matched region tag: ' . $tag,
                ];
            }
        }
        foreach ($staticMatches as $tag) {
            if (in_array($tag, WorldKnowledgeGameplayRules::FACTION_TAGS, true)) {
                return [
                    'key' => 'faction:' . $tag,
                    'kind' => 'faction',
                    'label' => self::label($tag),
                    'reason' => 'Matched faction tag: ' . $tag,
                ];
            }
        }
        if ($staticMatches !== []) {
            return [
                'key' => 'tag:' . $staticMatches[0],
                'kind' => 'tag',
                'label' => self::label($staticMatches[0]),
                'reason' => 'Matched knowledge tag: ' . $staticMatches[0],
            ];
        }

        $allPositive = array_values(array_unique([...$staticPositive, ...$addedPositive]));
        if ($allPositive !== [] && !in_array(WorldKnowledgeValues::TAG_COMMON, $allPositive, true)) {
            if ($level === WorldKnowledgeValues::LEVEL_ADVANCED && in_array(WorldKnowledgeRules::TAG_KNOWALL, $tags, true)) {
                return [
                    'key' => 'knowall',
                    'kind' => 'knowall',
                    'label' => 'Knows all',
                    'reason' => 'Opened advanced tier via knowall tag',
                ];
            }

            return [
                'key' => 'play',
                'kind' => 'play',
                'label' => 'Learned in play',
                'reason' => 'Learned through playthrough activity',
            ];
        }

        return [
            'key' => 'common',
            'kind' => 'common',
            'label' => 'Common knowledge',
            'reason' => $allPositive === [] ? 'Open to everyone (unrestricted)' : 'Common knowledge',
        ];
    }

    /** @return list<string> */
    private static function personNameTags(string $npcName, array $npcRow): array
    {
        $names = [];
        $selfTag = GameplayKnowledge::tag($npcName);
        if ($selfTag !== '') {
            $names[] = $selfTag;
        }
        $codename = trim((string) ($npcRow['npc_codename'] ?? ''));
        if ($codename !== '') {
            $codeTag = GameplayKnowledge::tag($codename);
            if ($codeTag !== '') {
                $names[] = $codeTag;
            }
        }

        return array_values(array_unique($names));
    }

    private static function label(string $tag): string
    {
        $special = [
            'brotherhood' => 'Brotherhood of Steel',
            'brotherhood_of_steel' => 'Brotherhood of Steel',
            'children_of_atom' => 'Children of Atom',
            'diamond_city' => 'Diamond City',
            'far_harbor' => 'Far Harbor',
            'nuka_world' => 'Nuka-World',
            'vault_81' => 'Vault 81',
            'vault_tec' => 'Vault-Tec',
            'glowing_sea' => 'Glowing Sea',
            'bunker_hill' => 'Bunker Hill',
            'atom_cats' => 'Atom Cats',
        ];
        if (isset($special[$tag])) {
            return $special[$tag];
        }

        return ucwords(str_replace('_', ' ', $tag));
    }
}

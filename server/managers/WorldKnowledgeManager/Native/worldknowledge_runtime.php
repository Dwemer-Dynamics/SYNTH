<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_retrieval.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_topic.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'WorldKnowledgeValues.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'WorldKnowledgeRules.php';
require_once dirname(__DIR__, 3).'/managers/QuestManager/Native/quest_access.php';

/** Report which already-applied configuration layer supplied a World Knowledge setting.
 *  A native caller passes its admitted NPC and profile rows instead of the request globals. */
function synthWorldKnowledgeSettingSource(string $name, ?array $npc = null, ?array $profile = null): string
{
    $npc = $npc ?? (is_array(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA')
        : []);
    foreach (['extended_data', 'metadata'] as $field) {
        $values = $npc[$field] ?? [];
        if (is_string($values)) {
            $values = json_decode($values, true);
        }
        if (is_array($values) && array_key_exists($name, $values)) {
            return 'npc';
        }
    }
    $profile = $profile ?? (is_array(\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA') ?? null)
        ? \Synth\Bootstrap::config('SYNTH_CORE_CURRENT_PROFILE_DATA')
        : []);
    $metadata = $profile['metadata'] ?? [];
    if (is_string($metadata)) {
        $metadata = json_decode($metadata, true);
    }
    return is_array($metadata) && array_key_exists($name, $metadata) ? 'core_profile' : 'global';
}

/** Resolve Global -> Core Profile -> NPC values into the World Knowledge parity settings contract.
 *  $inputs is the already-layered setting map; ordinary requests use the applied globals. */
function synthWorldKnowledgeEffectiveSettings(?array $inputs = null, ?array $npc = null, ?array $profile = null): array
{
    $inputs ??= \Synth\Bootstrap::snapshot();
    $bool = static function (mixed $value, bool $default = false): bool {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        return !in_array(strtolower(trim(strval($value))), ['0', 'false', 'no', 'off'], true);
    };
    $topicCount = max(1, min(3, intval($inputs['WORLDKNOWLEDGE_AMOUNT'] ?? 1)));
    $resultLimit = max(1, min(5, intval($inputs['WORLDKNOWLEDGE_RESULT_LIMIT'] ?? 3)));
    $fallbackKey = array_key_exists('WORLDKNOWLEDGE_EXTRACTOR_FALLBACK', $inputs)
        ? 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK'
        : 'WORLDKNOWLEDGE_CUSTOM';
    $values = [
        'enabled' => $bool($inputs['WORLDKNOWLEDGE_INFINIUM'] ?? true, true),
        'extractor_fallback_enabled' => $bool($inputs[$fallbackKey] ?? false),
        'topic_count' => $topicCount,
        'result_limit' => $resultLimit,
        'racial_context_enabled' => $bool($inputs['RACE_WORLDKNOWLEDGE'] ?? true, true),
        'faction_context_enabled' => $bool($inputs['FACTION_WORLDKNOWLEDGE'] ?? true, true),
        'location_context_enabled' => $bool($inputs['LOCATION_WORLDKNOWLEDGE'] ?? true, true),
        'extractor_timeout_ms' => max(250, min(3000, intval($inputs['WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS'] ?? 1500))),
        'connector_id' => trim(strval($inputs['CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM'] ?? '')),
    ];
    $sourceKeys = [
        'enabled' => 'WORLDKNOWLEDGE_INFINIUM',
        'extractor_fallback_enabled' => $fallbackKey,
        'topic_count' => 'WORLDKNOWLEDGE_AMOUNT',
        'result_limit' => 'WORLDKNOWLEDGE_RESULT_LIMIT',
        'racial_context_enabled' => 'RACE_WORLDKNOWLEDGE',
        'faction_context_enabled' => 'FACTION_WORLDKNOWLEDGE',
        'location_context_enabled' => 'LOCATION_WORLDKNOWLEDGE',
        'extractor_timeout_ms' => 'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS',
        'connector_id' => 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM',
    ];
    $sources = [];
    foreach ($sourceKeys as $field => $key) {
        $sources[$field] = synthWorldKnowledgeSettingSource($key, $npc, $profile);
    }
    $canonical = $values;
    ksort($canonical, SORT_STRING);
    return [
        'contract' => SynthWorldKnowledgeRetriever::VERSION,
        'values' => $values,
        'sources' => $sources,
        'sha256' => hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
    ];
}

function synthWorldKnowledgeFetchEffectiveCatalog(object $db): array
{
    if (!method_exists($db, 'fetchAll')) {
        return [];
    }
    try {
        $rows = \Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current($db)->effectiveCatalog();
    } catch (SYNTHProtocolCancelled $cancelled) {
        throw $cancelled;
    } catch (Throwable) {
        $rows = \Synth\Core\DbManager\Dao\WorldknowledgeArticleDao::current($db)->fallbackCatalog();
    }
    $rows = is_array($rows) ? array_values($rows) : [];
    $topics = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $topic = synthWorldKnowledgeNormalizeCanonicalTopic(strval($row['canonical_topic']
            ?? synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? ''))));
        if ($topic !== '') $topics[$topic] = true;
    }
    // Reviewed quest topics are available without importing another catalogue or migration.
    // Existing overrides retain their normal classes; the central quest gate replaces their text.
    foreach (synthQuestAccessCatalogRows() as $row) {
        $topic = synthWorldKnowledgeNormalizeCanonicalTopic(strval($row['canonical_topic'] ?? $row['topic'] ?? ''));
        if ($topic === '' || isset($topics[$topic])) continue;
        $rows[] = $row;
        $topics[$topic] = true;
    }
    return $rows;
}

/** Identify known 2077 actors from captured native identity, never from dialogue or names. */
function synthWorldKnowledgeCurrentNpcIsPrewar(?array $npc = null): bool
{
    $npc = $npc ?? (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? null);
    if (!is_array($npc)) {
        return false;
    }
    $actorId = $npc['actor_identity_id'] ?? null;
    if ((!is_int($actorId) && !is_string($actorId))
        || !ctype_digit(strval($actorId)) || intval($actorId) <= 0) {
        return false;
    }
    $captured = $npc['extended_data'] ?? [];
    if (is_string($captured)) {
        $captured = json_decode($captured, true);
    }
    if (!is_array($captured)
        || !is_string($captured['base_origin_plugin'] ?? null)
        || strcasecmp(trim($captured['base_origin_plugin']), 'Fallout4.esm') !== 0
        || !is_string($captured['baseid'] ?? null)
        || preg_match('/^(?:0x)?([0-9a-f]{8})$/i', trim($captured['baseid']), $matches) !== 1) {
        return false;
    }
    // Distinct base-game actor records: MQ101 Prewar Codsworth and Vault-Tec salesman.
    return in_array(strtoupper($matches[1]), ['000AA763', '000ABF9E'], true);
}

/** Access tags for the current actor. A native caller passes its request-owned context
 *  ['db', 'npc', 'tags', 'name', 'world'] instead of the ordinary request globals. */
function synthWorldKnowledgeKnowledgeTags(?array $context = null): array
{
    $currentNpc = $context === null ? (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? []) : ($context['npc'] ?? []);
    if (synthWorldKnowledgeCurrentNpcIsPrewar($context === null ? null : (is_array($currentNpc) ? $currentNpc : []))) {
        // Location, worldspace and same-name postwar factory defaults cannot grant future lore.
        return ['prewar'];
    }
    $stored = (string) ($context === null ? \Synth\Bootstrap::config('WORLDKNOWLEDGE') : ($context['tags'] ?? ''));
    $name = (string) ($context === null ? \Synth\Bootstrap::config('SYNTH_NAME') : ($context['name'] ?? ''));
    $db = $context === null ? \Synth\Bootstrap::db() : ($context['db'] ?? null);
    $tags = \Synth\Managers\WorldKnowledgeManager\NpcKnowledgeTags::inherited(
        $db, is_array($currentNpc) ? $currentNpc : [], $name, $context === null
    );

    if (function_exists('synthWorldKnowledgeCollectLocationSignalGroups')) {
        $signals = $context === null ? synthWorldKnowledgeCollectLocationSignalGroups($db)
            : synthWorldKnowledgeCollectLocationSignalGroups($db, is_array($context['world'] ?? null) ? $context['world'] : []);
        foreach ((array)($signals['location'] ?? []) as $value) {
            $tag = synthWorldKnowledgeNormalizeAccessTag($value);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }
        foreach ((array)($signals['worldspace'] ?? []) as $value) {
            foreach (synthWorldKnowledgeNormalizeRegionTags($value) as $tag) {
                $tags[] = $tag;
            }
        }
    }

    $normalizedTags = \Synth\Managers\WorldKnowledgeManager\NpcKnowledgeTags::effective($stored, $tags);

    return in_array('prewar', $normalizedTags, true) ? ['prewar'] : $normalizedTags;
}

/** Map runtime worldspace variants into Fallout 4 knowledge regions. */
function synthWorldKnowledgeNormalizeRegionTag($value): string
{
    $tags = synthWorldKnowledgeNormalizeRegionTags($value);
    foreach (['commonwealth', 'far_harbor', 'nuka_world'] as $parent) {
        if (in_array($parent, $tags, true)) {
            return $parent;
        }
    }
    return '';
}

/** Map Fallout 4 DLC worldspaces to local scope plus the shared Fallout 4 setting. */
function synthWorldKnowledgeNormalizeRegionTags($value): array
{
    $value = synthWorldKnowledgeNormalizeAccessTag($value);
    if ($value === '') {
        return [];
    }
    $dlcRegions = [
        'far_harbor' => ['far_harbor', 'commonwealth'],
        'the_island' => ['far_harbor', 'commonwealth'],
        'mount_desert_island' => ['far_harbor', 'commonwealth'],
        'nuka_world' => ['nuka_world', 'commonwealth'],
    ];
    foreach ($dlcRegions as $needle => [$local, $parent]) {
        if (str_contains($value, $needle)) {
            return [$local, $parent];
        }
    }
    if (str_contains($value, 'commonwealth') || str_contains($value, 'boston')) {
        return ['commonwealth'];
    }
    return [];
}

/** Resolve authored quest access once for both tiers, independently of profile tags.
 *  A native caller passes the quest reader view obtained for its own request. */
function synthWorldKnowledgeQuestAccessGates(array $row, ?array $questView = null): ?array
{
    $rawTopic = synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? $row['canonical_topic'] ?? ''));
    $rawCanonical = strval($row['canonical_topic'] ?? $rawTopic);
    $topic = synthWorldKnowledgeNormalizeCanonicalTopic($rawTopic);
    $canonical = synthWorldKnowledgeNormalizeCanonicalTopic($rawCanonical);
    $policy = synthQuestAccessTopicPolicy($rawTopic);
    $canonicalPolicy = synthQuestAccessTopicPolicy($rawCanonical);
    if ($policy === null && $canonicalPolicy === null) {
        if (preg_match('/^(?:quest_|fo4_quest_)/i', trim($rawTopic)) === 1
            || preg_match('/^(?:quest_|fo4_quest_)/i', trim($rawCanonical)) === 1) {
            $denied = ['allowed' => false, 'reason' => 'quest_topic_unreviewed',
                'matched' => [], 'description' => ''];
            return ['advanced' => $denied, 'basic' => $denied];
        }
        return null;
    }

    // A conflicting row cannot turn a protected topic into an ordinary alias or override.
    if ($topic !== $canonical) {
        $denied = ['allowed' => false, 'reason' => 'quest_topic_identity_mismatch',
            'matched' => [], 'description' => ''];
        return ['advanced' => $denied, 'basic' => $denied];
    }

    $view = $questView ?? ['schema' => 'synth.quest.access.v1', 'perspective' => 'npc',
        'observation' => 'unavailable', 'roles' => []];
    $event = \Synth\Bootstrap::requestEvent()['json'] ?? null;
    $db = \Synth\Bootstrap::db() ?? null;
    if ($questView === null && is_array($event) && ($event['protocol_version'] ?? null) === 2
        && !empty(\Synth\Bootstrap::claimedRequest()) && is_object($db)) {
        try {
            $view = synthQuestAccessReaderView($db, $event);
        } catch (SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            // Failed evidence remains unavailable; authored public text is still independently safe.
        }
    }
    return [
        'advanced' => synthQuestAccessDecision($rawTopic, 'advanced', $view),
        'basic' => synthQuestAccessDecision($rawTopic, 'basic', $view),
    ];
}

/** Resolve one article to advanced, basic, or denied without exposing protected text.
 *  A native caller passes ['npc', 'quest_view'] for its own request instead of the request globals. */
function synthWorldKnowledgeAccessDecision(array $row, array $knowledgeTags, ?array $context = null): array
{
    // Gameplay acquaintances and person articles join the row's access classes (P25).
    $row = \Synth\Managers\WorldKnowledgeManager\GameplayKnowledge::withAcquaintances($row);
    // The speaking NPC never reads its own person article; its profile already speaks for it.
    if (\Synth\Managers\WorldKnowledgeManager\PersonSubjects::isOwnArticle($row, $context === null ? null
        : (is_array($context['npc'] ?? null) ? $context['npc'] : []))) {
        return ['topic' => synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? $row['canonical_topic'] ?? '')),
            'level' => 'denied', 'reason' => 'own_subject', 'matched' => [], 'description' => ''];
    }
    // Authored quest policy precedes knowall, flat access classes and basic fallback.
    // Protected tiers use reviewed replacements, never raw custom or legacy article text.
    $questGates = synthWorldKnowledgeQuestAccessGates($row, $context === null ? null
        : (is_array($context['quest_view'] ?? null) ? $context['quest_view'] : []));
    $normalizedTags = [];
    foreach ($knowledgeTags as $rawTag) {
        $tag = synthWorldKnowledgeNormalizeAccessTag($rawTag);
        if ($tag === '' || str_starts_with($tag, '!')
            || $tag === \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues::TAG_COMMON
            || $tag === \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::TAG_ESOTERIC) {
            continue;
        }
        $normalizedTags[$tag] = true;
    }
    $normalizedTags = array_keys($normalizedTags);
    $prewarOnly = synthWorldKnowledgeCurrentNpcIsPrewar($context === null ? null
        : (is_array($context['npc'] ?? null) ? $context['npc'] : [])) || in_array('prewar', $normalizedTags, true);
    if ($prewarOnly) {
        $normalizedTags = ['prewar'];
    }
    $topic = synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? $row['canonical_topic'] ?? ''));
    $advancedText = trim(strval($questGates === null
        ? ($row['topic_desc'] ?? '') : ($questGates['advanced']['description'] ?? '')));
    $basicText = trim(strval($questGates === null
        ? ($row['topic_desc_basic'] ?? '') : ($questGates['basic']['description'] ?? '')));
    // This playthrough's dynamic appends (rules, manual facts, gameplay knows) join an article outside the quest gate.
    $questRules = ['advanced' => [], 'basic' => []];
    $tails = ['advanced' => '', 'basic' => ''];
    $dynamicTags = ['advanced' => '', 'basic' => ''];
    if ($questGates === null) {
        $updated = \Synth\Managers\WorldKnowledgeManager\QuestStageUpdates::texts($row, $advancedText, $basicText);
        $advancedText = $updated['advanced'];
        $basicText = $updated['basic'];
        $questRules = $updated['rules'];
        $tails = $updated['tails'] ?? ['advanced' => '', 'basic' => ''];
        $dynamicTags = $updated['tags'] ?? ['advanced' => '', 'basic' => ''];
    }
    $withDynamicMeta = static function (array $decision, string $level) use ($questRules, $tails): array {
        if ($questRules[$level] !== []) {
            $decision['quest_rules'] = $questRules[$level];
        }
        if ($tails[$level] !== '') {
            $decision['tail'] = $tails[$level];
        }

        return $decision;
    };
    $standalone = ($row['standalone'] ?? false) === true
        || strval($row['source_kind'] ?? '') === \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_CUSTOM;
    $advancedQuestAllowed = $questGates === null || ($questGates['advanced']['allowed'] ?? false) === true;
    $basicQuestAllowed = $questGates === null || ($questGates['basic']['allowed'] ?? false) === true;

    $advancedClasses = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::mergeAccessTags(
        strval($row['knowledge_class'] ?? ''),
        strval($dynamicTags['advanced'] ?? '')
    );
    $advanced = synthWorldKnowledgeClassDecision(
        $advancedClasses,
        $normalizedTags,
        false,
        $standalone
    );
    if ($advancedQuestAllowed && $advanced['allowed'] && $advancedText !== '') {
        return $withDynamicMeta([
            'topic' => $topic,
            'level' => 'advanced',
            'reason' => $questGates === null ? $advanced['reason'] : $questGates['advanced']['reason'],
            'matched' => array_values(array_unique(array_merge($advanced['matched'], $questGates['advanced']['matched'] ?? []))),
            'description' => $advancedText,
        ], 'advanced');
    }

    $basicClasses = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeUpdateRules::mergeAccessTags(
        strval($row['knowledge_class_basic'] ?? ''),
        strval($dynamicTags['basic'] ?? '')
    );
    $basic = synthWorldKnowledgeClassDecision(
        $basicClasses,
        $normalizedTags,
        true,
        $standalone
    );
    if ($basicQuestAllowed && $basic['allowed'] && $basicText !== '') {
        return $withDynamicMeta([
            'topic' => $topic,
            'level' => 'basic',
            'reason' => $questGates === null ? $basic['reason'] : $questGates['basic']['reason'],
            'matched' => array_values(array_unique(array_merge($basic['matched'], $questGates['basic']['matched'] ?? []))),
            'description' => $basicText,
        ], 'basic');
    }

    return [
        'topic' => $topic,
        'level' => 'denied',
        'reason' => !$advancedQuestAllowed && !$basicQuestAllowed
            ? strval($questGates['advanced']['reason'] ?? 'quest_access_denied')
            : ($advanced['reason'] === 'negative_class' || $basic['reason'] === 'negative_class'
                ? 'negative_class' : ($prewarOnly ? 'era_not_authorized' : 'knowledge_classes_not_authorized')),
        'matched' => array_values(array_unique(array_merge($advanced['matched'], $basic['matched']))),
        'description' => '',
    ];
}

function synthWorldKnowledgeClassDecision(
    string $classes,
    array $knowledgeTags,
    bool $allowCommon = false,
    bool $standalone = false
): array {
    $rule = synthWorldKnowledgeParseAccessRule($classes);
    $normalizedNpc = [];
    foreach ($knowledgeTags as $rawTag) {
        $tag = synthWorldKnowledgeNormalizeAccessTag($rawTag);
        if ($tag === '' || str_starts_with($tag, '!')
            || $tag === \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues::TAG_COMMON
            || $tag === \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::TAG_ESOTERIC) {
            continue;
        }
        $normalizedNpc[$tag] = true;
    }
    $npcTags = array_keys($normalizedNpc);
    if (in_array('prewar', $npcTags, true)) {
        $npcTags = ['prewar'];
        if (!in_array('prewar', $rule['allowed'], true)) {
            // Legacy blank/common articles are not evidence that their contents existed in 2077.
            return ['allowed' => false, 'reason' => 'era_not_authorized', 'matched' => []];
        }
    }

    $level = $allowCommon
        ? \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues::LEVEL_BASIC
        : \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues::LEVEL_ADVANCED;
    $levelTags = [
        ...$rule['allowed'],
        ...array_map(static fn (string $denied): string => '!' . $denied, $rule['denied']),
    ];
    $allowed = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::levelAllows(
        $levelTags,
        $npcTags,
        $level,
        $standalone
    );

    $negativeMatches = array_values(array_intersect($rule['denied'], $npcTags));
    if ($negativeMatches !== []) {
        return ['allowed' => false, 'reason' => 'negative_class', 'matched' => $negativeMatches];
    }
    if ($rule['allowed'] === []) {
        return ['allowed' => $allowed, 'reason' => 'unrestricted', 'matched' => []];
    }
    if ($allowed
        && in_array(\Synth\Managers\WorldKnowledgeManager\WorldKnowledgeValues::TAG_COMMON, $rule['allowed'], true)
        && ($allowCommon || ($standalone && count($rule['allowed']) === 1))) {
        return ['allowed' => true, 'reason' => 'common', 'matched' => ['common']];
    }
    $positiveMatches = array_values(array_intersect($rule['allowed'], $npcTags));
    if ($positiveMatches !== []) {
        return ['allowed' => $allowed, 'reason' => 'positive_class', 'matched' => $positiveMatches];
    }
    if ($allowed
        && !$allowCommon
        && in_array(\Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::TAG_KNOWALL, $npcTags, true)) {
        return ['allowed' => true, 'reason' => 'knowall', 'matched' => ['knowall']];
    }

    return [
        'allowed' => $allowed,
        'reason' => $allowed ? 'positive_class' : 'missing_class',
        'matched' => [],
    ];
}

function synthWorldKnowledgeArticleSource(array $row, array $decision, string $fallback = ''): string
{
    $rowKind = trim(strval($row['source_kind'] ?? ''));
    $factory = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_FACTORY;
    $factoryCustom = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_FACTORY_CUSTOM;
    $custom = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_CUSTOM;
    $dynamicSuffix = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_DYNAMIC_SUFFIX;
    $base = match ($rowKind) {
        $custom => $custom,
        $factoryCustom => $factoryCustom,
        $factory => $factory,
        default => in_array($fallback, [
            $factory,
            $factoryCustom,
            $custom,
            $factory . $dynamicSuffix,
            $factoryCustom . $dynamicSuffix,
            $custom . $dynamicSuffix,
        ], true) ? $fallback : $factory,
    };
    $hasDynamic = !empty($decision['quest_rules']) || trim(strval($decision['tail'] ?? '')) !== '';
    if ($hasDynamic && !str_ends_with($base, $dynamicSuffix)) {
        $base .= $dynamicSuffix;
    }

    return $base;
}

function synthWorldKnowledgeRenderArticleXml(array $row, array $decision, string $source = ''): string
{
    if (($decision['level'] ?? 'denied') === 'denied') {
        return '';
    }
    $content = trim(strval($decision['description'] ?? ''));
    if ($content === '') {
        return '';
    }
    $article = [
        'topic' => strval($decision['topic'] ?? ''),
        'source' => synthWorldKnowledgeArticleSource($row, $decision, $source),
        'access' => strval($decision['level']),
        'content' => $content,
    ];
    $tail = trim(strval($decision['tail'] ?? ''));
    if ($tail !== '') {
        $article['tail'] = $tail;
    }
    $bounded = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::boundArticles([$article], 1);
    if ($bounded === []) {
        return '';
    }
    $rendered = $bounded[0];
    $topic = htmlspecialchars($rendered['topic'], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $articleSource = htmlspecialchars($rendered['source'], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $access = htmlspecialchars($rendered['access'], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $body = htmlspecialchars($rendered['content'], ENT_QUOTES | ENT_XML1, 'UTF-8');

    return implode("\n", [
        '  <article topic="' . $topic . '" source="' . $articleSource . '" access="' . $access . '">',
        '    <content>' . $body . '</content>',
        '  </article>',
    ]);
}

/**
 * Render bounded World Knowledge articles into a <world_knowledge> prompt block.
 *
 * Accepts either WorldKnowledgeRules article maps ({topic, source, access, content, tail?})
 * or runtime decision tuples ({row, decision, source?}). Denied articles are omitted cleanly
 * from prompt output while callers continue to record them in audit decisions.
 *
 * @param list<array<string, mixed>> $entries
 * @param ?array<string, string> $decisions
 */
function synthWorldKnowledgeRenderXml(
    array $entries,
    int $limit = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::DEFAULT_ARTICLES,
    string $status = 'grounded',
    ?array &$decisions = null
): string {
    $articles = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        if (isset($entry['decision']) && is_array($entry['decision'])) {
            $decision = $entry['decision'];
            if (($decision['level'] ?? 'denied') === 'denied') {
                continue;
            }
            $content = trim(strval($decision['description'] ?? ''));
            if ($content === '') {
                continue;
            }
            $row = is_array($entry['row'] ?? null) ? $entry['row'] : [];
            $article = [
                'topic' => strval($decision['topic'] ?? ''),
                'source' => synthWorldKnowledgeArticleSource($row, $decision, strval($entry['source'] ?? '')),
                'access' => strval($decision['level']),
                'content' => $content,
            ];
            $tail = trim(strval($decision['tail'] ?? ''));
            if ($tail !== '') {
                $article['tail'] = $tail;
            }
            $articles[] = $article;
            continue;
        }
        if (($entry['access'] ?? 'denied') === 'denied') {
            continue;
        }
        $content = trim(strval($entry['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $article = [
            'topic' => strval($entry['topic'] ?? ''),
            'source' => strval($entry['source'] ?? \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::SOURCE_FACTORY),
            'access' => strval($entry['access']),
            'content' => $content,
        ];
        $tail = trim(strval($entry['tail'] ?? ''));
        if ($tail !== '') {
            $article['tail'] = $tail;
        }
        $articles[] = $article;
    }

    $bounded = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::boundArticles($articles, $limit, $decisions);
    if ($bounded === []) {
        return '';
    }

    $lines = ['<world_knowledge status="' . htmlspecialchars($status, ENT_QUOTES | ENT_XML1, 'UTF-8') . '">'];
    foreach ($bounded as $article) {
        $topic = htmlspecialchars($article['topic'], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $articleSource = htmlspecialchars($article['source'], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $access = htmlspecialchars($article['access'], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $body = htmlspecialchars($article['content'], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $lines[] = '  <article topic="' . $topic . '" source="' . $articleSource . '" access="' . $access . '">';
        $lines[] = '    <content>' . $body . '</content>';
        $lines[] = '  </article>';
    }
    $lines[] = '</world_knowledge>';

    return implode("\n", $lines);
}

/**
 * Maps WorldKnowledgeTopicRouter::OUTCOME_* constants, reasons, and direct native matches
 * onto the canonical core_worldknowledge_audit.routing_outcome enum.
 *
 * @param array<string, mixed> $trace
 */
function synthWorldKnowledgeResolveRoutingOutcome(array $trace): string
{
    $explicit = strtolower(trim(strval($trace['routing_outcome'] ?? 'not_attempted')));
    $allowed = \Synth\Core\DbManager\Dao\WorldknowledgeAuditDao::ROUTING_OUTCOMES;
    if ($explicit !== '' && $explicit !== 'not_attempted' && in_array($explicit, $allowed, true)) {
        return $explicit;
    }

    $fallbackMeta = is_array($trace['fallback'] ?? null) ? $trace['fallback'] : [];
    $outcome = strtolower(trim(strval($fallbackMeta['outcome'] ?? '')));
    $reason = strtolower(trim(strval($fallbackMeta['reason'] ?? '')));

    if ($outcome !== '' && $outcome !== 'skipped') {
        $mapped = match ($outcome) {
            'matched', 'routed' => 'routed',
            'no_connector' => 'no_connector',
            'disabled' => $reason === 'no_connector' ? 'no_connector' : 'not_attempted',
            'shortlist_empty', 'no_shortlist' => 'no_shortlist',
            'failed' => match ($reason) {
                'timeout' => 'timeout',
                'error', 'call_failed', 'exception' => 'error',
                default => 'failed',
            },
            'timeout' => 'timeout',
            'error' => 'error',
            'none' => 'none',
            'no_match' => 'no_match',
            'native' => 'native',
            default => 'not_attempted',
        };
        if ($mapped !== 'not_attempted' || $outcome === 'disabled') {
            return $mapped;
        }
    }

    foreach (is_array($trace['grounded_matches'] ?? null) ? $trace['grounded_matches'] : [] as $match) {
        if (!is_array($match)) {
            continue;
        }
        $source = strtolower(trim(strval($match['source'] ?? '')));
        if ($source === 'routed') {
            return 'routed';
        }
        if ($source !== '') {
            return 'native';
        }
    }

    return 'not_attempted';
}

function synthWorldKnowledgeRecordAudit(object $db, array $trace): void
{
    if (!method_exists($db, 'execQuery') || !method_exists($db, 'escapeLiteral')) {
        return;
    }
    try {
        $json = static fn(mixed $value): string => json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $text = static fn(string $key): ?string => ($trace[$key] ?? '') === '' ? null : strval($trace[$key]);
        $fallbackMeta = is_array($trace['fallback'] ?? null) ? $trace['fallback'] : [];
        $routingOutcome = synthWorldKnowledgeResolveRoutingOutcome($trace);
        $topicRows = [];
        if (is_array($trace['topics'] ?? null) && $trace['topics'] !== []) {
            $topicRows = array_slice(array_values($trace['topics']), 0, 200);
        } else {
            foreach (is_array($trace['access_decisions'] ?? null) ? $trace['access_decisions'] : [] as $decision) {
                if (!is_array($decision) || trim(strval($decision['topic'] ?? '')) === '') {
                    continue;
                }
                $topicRows[] = [
                    'topic' => trim(strval($decision['topic'])),
                    'why' => trim(strval($decision['source'] ?? 'named')),
                    'decision' => trim(strval($decision['reason'] ?? ($decision['level'] ?? 'denied'))),
                    'access' => trim(strval($decision['level'] ?? 'denied')),
                ];
                if (count($topicRows) >= 200) {
                    break;
                }
            }
        }
        \Synth\Core\DbManager\Dao\WorldknowledgeAuditDao::current($db)->record([
            'request_id' => $text('request_id'),
            'routing_outcome' => $routingOutcome,
            'topics' => $json($topicRows),
            'algorithm_version' => strval($trace['algorithm_version'] ?? SynthWorldKnowledgeRetriever::VERSION),
            'status' => strval($trace['status'] ?? 'no_match'),
            'request_type' => strval($trace['request_type'] ?? ''),
            'catalog_id' => $text('catalog_id'),
            'catalog_version' => $text('catalog_version'),
            'grounded_matches' => $json($trace['grounded_matches'] ?? []),
            'rejected_candidates' => $json($trace['rejected_candidates'] ?? []),
            'fallback' => $json($fallbackMeta),
            'forced_signals' => $json($trace['forced_signals'] ?? []),
            'access_decisions' => $json($trace['access_decisions'] ?? []),
            'selected_articles' => $json($trace['selected_articles'] ?? []),
            'catalog_checksum' => $text('catalog_checksum'),
            'prompt_hash' => $text('prompt_hash'),
            'retrieval_elapsed_ms' => strval(round(floatval($trace['retrieval_elapsed_ms'] ?? 0), 3)),
            'elapsed_ms' => strval(round(floatval($trace['elapsed_ms'] ?? 0), 3)),
        ]);
    } catch (Throwable $exception) {
        if (class_exists('Logger')) {
            Logger::warn('[WORLDKNOWLEDGE] Unable to record structured audit: ' . $exception->getMessage());
        }
    }
}

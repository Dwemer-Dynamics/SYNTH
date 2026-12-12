<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_retrieval.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_topic.php';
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

/** Resolve Global -> Core Profile -> NPC values into the Oghma parity settings contract.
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
    $tags = [];
    foreach (explode(',', strval($context === null ? (\Synth\Bootstrap::config('WORLDKNOWLEDGE') ?? '') : ($context['tags'] ?? ''))) as $value) {
        $tags[] = $value;
    }

    $npcName = synthWorldKnowledgeNormalizeAccessTag(strval($context === null
        ? (\Synth\Bootstrap::config('SYNTH_NAME') ?? '') : ($context['name'] ?? '')));
    if ($npcName !== '') {
        $tags[] = $npcName;
    }

    $db = $context === null ? (\Synth\Bootstrap::db() ?? null) : ($context['db'] ?? null);
    $npcCodename = is_array($currentNpc)
        ? trim(strval($currentNpc['npc_codename'] ?? ''))
        : '';
    // Read factory template tags into the request context so existing profiles
    // gain controlled defaults without changing their user-authored database row.
    if ($npcCodename !== '' && $db && method_exists($db, 'fetchOne') && method_exists($db, 'escape')) {
        try {
            $template = \Synth\Core\DbManager\Dao\NpcBiographyTemplateDao::current($db)->worldknowledgeTagsByName($npcCodename);
            foreach (explode(',', strval($template['worldknowledge_tags'] ?? '')) as $value) {
                $tags[] = $value;
            }
        } catch (Throwable) {
            // Custom installs may not have loaded the optional factory templates yet.
        }
    }
    if (function_exists('synthWorldKnowledgeCurrentNpcSignals')) {
        $signals = synthWorldKnowledgeCurrentNpcSignals($db,
            $context === null ? null : (is_array($currentNpc) ? $currentNpc : []));
        foreach ((array)($signals['race'] ?? []) as $value) {
            $tag = synthWorldKnowledgeNormalizeAccessTag($value);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }
        foreach ((array)($signals['faction'] ?? []) as $value) {
            $tag = synthWorldKnowledgeNormalizeAccessTag($value);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }
    }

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

    $normalizedTags = array_values(array_unique(array_filter(array_map(
        'synthWorldKnowledgeNormalizeAccessTag',
        $tags
    ))));
    if (in_array('prewar', $normalizedTags, true)) {
        return ['prewar'];
    }
    return array_values(array_filter(
        $normalizedTags,
        static fn(string $tag): bool => !in_array($tag, ['blocked', 'common'], true)
    ));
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
    // Authored quest policy precedes knowall, flat access classes and basic fallback.
    // Protected tiers use reviewed replacements, never raw custom or legacy article text.
    $questGates = synthWorldKnowledgeQuestAccessGates($row, $context === null ? null
        : (is_array($context['quest_view'] ?? null) ? $context['quest_view'] : []));
    $normalizedTags = array_values(array_unique(array_filter(array_map(
        'synthWorldKnowledgeNormalizeAccessTag',
        $knowledgeTags
    ))));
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
    $advancedQuestAllowed = $questGates === null || ($questGates['advanced']['allowed'] ?? false) === true;
    $basicQuestAllowed = $questGates === null || ($questGates['basic']['allowed'] ?? false) === true;
    if ($advancedQuestAllowed && in_array('knowall', $normalizedTags, true) && $advancedText !== '') {
        return [
            'topic' => $topic,
            'level' => 'advanced',
            'reason' => $questGates === null ? 'knowall' : $questGates['advanced']['reason'],
            'matched' => array_values(array_unique(array_merge(['knowall'], $questGates['advanced']['matched'] ?? []))),
            'description' => $advancedText,
        ];
    }
    $advanced = synthWorldKnowledgeClassDecision(strval($row['knowledge_class'] ?? ''), $normalizedTags);
    if ($advancedQuestAllowed && $advanced['allowed'] && $advancedText !== '') {
        return [
            'topic' => $topic,
            'level' => 'advanced',
            'reason' => $questGates === null ? $advanced['reason'] : $questGates['advanced']['reason'],
            'matched' => array_values(array_unique(array_merge($advanced['matched'], $questGates['advanced']['matched'] ?? []))),
            'description' => $advancedText,
        ];
    }

    $basic = synthWorldKnowledgeClassDecision(strval($row['knowledge_class_basic'] ?? ''), $normalizedTags, true);
    if ($basicQuestAllowed && $basic['allowed'] && $basicText !== '') {
        return [
            'topic' => $topic,
            'level' => 'basic',
            'reason' => $questGates === null ? $basic['reason'] : $questGates['basic']['reason'],
            'matched' => array_values(array_unique(array_merge($basic['matched'], $questGates['basic']['matched'] ?? []))),
            'description' => $basicText,
        ];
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

function synthWorldKnowledgeClassDecision(string $classes, array $knowledgeTags, bool $allowCommon = false): array
{
    $rule = synthWorldKnowledgeParseAccessRule($classes);
    $knowledgeTags = array_values(array_unique(array_filter(array_map(
        'synthWorldKnowledgeNormalizeAccessTag',
        $knowledgeTags
    ))));
    if (in_array('prewar', $knowledgeTags, true)) {
        $knowledgeTags = ['prewar'];
        if (!in_array('prewar', $rule['allowed'], true)) {
            // Legacy blank/common articles are not evidence that their contents existed in 2077.
            return ['allowed' => false, 'reason' => 'era_not_authorized', 'matched' => []];
        }
    }
    if ($rule['unrestricted']) {
        return ['allowed' => true, 'reason' => 'unrestricted', 'matched' => []];
    }
    $negativeMatches = array_values(array_intersect($rule['denied'], $knowledgeTags));
    if ($negativeMatches !== []) {
        return ['allowed' => false, 'reason' => 'negative_class', 'matched' => $negativeMatches];
    }
    if ($allowCommon && in_array('common', $rule['allowed'], true)) {
        return ['allowed' => true, 'reason' => 'common', 'matched' => ['common']];
    }
    $positiveMatches = array_values(array_intersect($rule['allowed'], $knowledgeTags));
    return [
        'allowed' => $positiveMatches !== [],
        'reason' => $positiveMatches !== [] ? 'positive_class' : 'missing_class',
        'matched' => $positiveMatches,
    ];
}

function synthWorldKnowledgeRenderArticleXml(array $row, array $decision, string $source): string
{
    $topic = htmlspecialchars(strval($decision['topic'] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
    $articleSource = htmlspecialchars($source, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $access = htmlspecialchars(strval($decision['level'] ?? 'denied'), ENT_QUOTES | ENT_XML1, 'UTF-8');
    $lines = ['  <article topic="' . $topic . '" source="' . $articleSource . '" access="' . $access . '">'];
    if (($decision['level'] ?? 'denied') === 'denied') {
        $reason = htmlspecialchars(
            strval($decision['reason'] ?? 'knowledge_classes_not_authorized'),
            ENT_QUOTES | ENT_XML1,
            'UTF-8'
        );
        $lines[] = '    <denial reason="' . $reason . '" />';
    } else {
        $content = htmlspecialchars(strval($decision['description'] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $lines[] = '    <content>' . $content . '</content>';
    }
    $lines[] = '  </article>';
    return implode("\n", $lines);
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
        \Synth\Core\DbManager\Dao\WorldknowledgeAuditDao::current($db)->record([
            'algorithm_version' => strval($trace['algorithm_version'] ?? SynthWorldKnowledgeRetriever::VERSION),
            'status' => strval($trace['status'] ?? 'no_match'),
            'request_type' => strval($trace['request_type'] ?? ''),
            'npc_name' => strval($trace['npc_name'] ?? ''),
            'input_text' => strval($trace['input_text'] ?? ''),
            'normalized_input' => strval($trace['normalized_input'] ?? ''),
            'catalog_id' => $text('catalog_id'),
            'catalog_version' => $text('catalog_version'),
            'grounded_matches' => $json($trace['grounded_matches'] ?? []),
            'rejected_candidates' => $json($trace['rejected_candidates'] ?? []),
            'tag_decisions' => $json($trace['tag_decisions'] ?? []),
            'context_tags' => $json($trace['context_tags'] ?? []),
            'fallback' => $json($trace['fallback'] ?? []),
            'forced_signals' => $json($trace['forced_signals'] ?? []),
            'access_decisions' => $json($trace['access_decisions'] ?? []),
            'selected_articles' => $json($trace['selected_articles'] ?? []),
            'settings' => $json($trace['settings'] ?? []),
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

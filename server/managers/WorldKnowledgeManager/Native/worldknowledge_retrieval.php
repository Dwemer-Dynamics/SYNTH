<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'worldknowledge_topic.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'WorldKnowledgeRules.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'WorldKnowledgeValues.php';
require_once dirname(__DIR__, 3) . '/managers/QuestManager/Native/quest_access.php';

if (!function_exists('synthWorldKnowledgeNormalizeSearchIndex')) {
    /**
     * Converts raw catalog or index rows into the lightweight search index shape used by
     * WorldKnowledgeRules and WorldKnowledgeTopicRouter.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{
     *     entry_id: int|string|null,
     *     topic: string,
     *     canonical_topic: string,
     *     aliases: string,
     *     retrieval_phrases: string,
     *     category: string,
     *     source_kind: string,
     *     catalog_id: string,
     *     catalog_version: string
     * }>
     */
    function synthWorldKnowledgeNormalizeSearchIndex(array $rows): array
    {
        $index = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (array_key_exists('is_active', $row)
                && in_array($row['is_active'], [false, 0, '0', 'f', 'false', 'off'], true)) {
                continue;
            }
            $topicParts = synthWorldKnowledgeTopicParts(strval($row['topic'] ?? $row['title'] ?? ''));
            $rawCanonical = trim(strval($row['canonical_topic'] ?? ($topicParts[0] ?? '')));
            $canonical = synthWorldKnowledgeNormalizeCanonicalTopic($rawCanonical);
            if ($canonical === '' || isset($seen[$canonical])) {
                continue;
            }
            $seen[$canonical] = true;
            $aliasParts = array_merge(
                array_slice($topicParts, 1),
                synthWorldKnowledgeSplitAliases(strval($row['aliases'] ?? ''))
            );
            $index[] = [
                'entry_id' => $row['entry_id'] ?? null,
                'topic' => $canonical,
                'canonical_topic' => $canonical,
                'aliases' => implode(', ', $aliasParts),
                'retrieval_phrases' => trim(strval($row['retrieval_phrases'] ?? '')),
                'category' => strtolower(trim(strval($row['category'] ?? ''))),
                'source_kind' => trim(strval($row['source_kind'] ?? 'factory')) ?: 'factory',
                'catalog_id' => trim(strval($row['catalog_id'] ?? '')),
                'catalog_version' => trim(strval($row['catalog_version'] ?? '')),
            ];
        }

        return $index;
    }
}

if (!function_exists('synthWorldKnowledgeFetchSearchIndex')) {
    /**
     * Loads ONLY the lightweight search metadata for all effective catalog rows (no article body
     * text, access classes, tags or vectors), plus lightweight entries for reviewed quest topics.
     *
     * @return list<array{
     *     entry_id: int|string|null,
     *     topic: string,
     *     canonical_topic: string,
     *     aliases: string,
     *     retrieval_phrases: string,
     *     category: string,
     *     source_kind: string,
     *     catalog_id: string,
     *     catalog_version: string
     * }>
     */
    function synthWorldKnowledgeFetchSearchIndex(object $db): array
    {
        $effectiveSql = <<<'SQL'
            SELECT a.entry_id, a.topic, a.canonical_topic,
                   CASE
                       WHEN coalesce(btrim(c.aliases), '') <> '' AND coalesce(btrim(a.aliases), '') <> '' THEN a.aliases || ', ' || c.aliases
                       WHEN coalesce(btrim(c.aliases), '') <> '' THEN c.aliases
                       ELSE coalesce(a.aliases, '')
                   END AS aliases,
                   coalesce(a.retrieval_phrases, '') AS retrieval_phrases,
                   coalesce(NULLIF(btrim(c.category), ''), a.category, '') AS category,
                   CASE WHEN c.topic IS NOT NULL THEN 'factory+custom' ELSE 'factory' END AS source_kind,
                   coalesce(a.catalog_id, '') AS catalog_id,
                   coalesce(a.catalog_version, '') AS catalog_version
              FROM public.core_worldknowledge_article a
              JOIN public.core_worldknowledge_catalog cat
                ON cat.catalog_id = a.catalog_id AND cat.catalog_version = a.catalog_version AND cat.is_active
              LEFT JOIN public.core_worldknowledge_custom c
                ON c.topic = a.canonical_topic AND c.kind = 'addition'
             WHERE a.source_kind = 'factory' AND a.is_active
            UNION ALL
            SELECT (-abs(hashtext(c.topic))::bigint) AS entry_id, c.topic, c.topic AS canonical_topic,
                   coalesce(c.aliases, '') AS aliases,
                   ''::text AS retrieval_phrases,
                   coalesce(c.category, '') AS category,
                   'custom'::text AS source_kind,
                   ''::text AS catalog_id,
                   ''::text AS catalog_version
              FROM public.core_worldknowledge_custom c
             WHERE c.kind = 'custom_only'
            UNION ALL
            SELECT wk.entry_id, wk.topic, wk.canonical_topic,
                   coalesce(wk.aliases, '') AS aliases,
                   coalesce(wk.retrieval_phrases, '') AS retrieval_phrases,
                   coalesce(wk.category, '') AS category,
                   'custom'::text AS source_kind,
                   ''::text AS catalog_id,
                   ''::text AS catalog_version
              FROM public.core_worldknowledge_article wk
             WHERE wk.source_kind = 'custom' AND wk.is_active
               AND NOT EXISTS (SELECT 1 FROM public.core_worldknowledge_custom c WHERE c.topic = wk.canonical_topic)
             ORDER BY canonical_topic
            SQL;
        $fallbackSql = <<<'SQL'
            SELECT entry_id, topic, lower(btrim(split_part(topic, ',', 1))) AS canonical_topic,
                   ''::text AS aliases, coalesce(category, '') AS category,
                   'custom'::text AS source_kind, ''::text AS catalog_id, ''::text AS catalog_version
              FROM public.core_worldknowledge_article
             ORDER BY lower(btrim(split_part(topic, ',', 1)))
            SQL;

        $rows = synthWorldKnowledgeQueryRows($db, $effectiveSql, [], $fallbackSql, []);
        $index = synthWorldKnowledgeNormalizeSearchIndex($rows);
        $seen = [];
        foreach ($index as $entry) {
            $seen[$entry['canonical_topic']] = true;
        }
        foreach (synthQuestAccessCatalogRows() as $questRow) {
            $canonical = synthWorldKnowledgeNormalizeCanonicalTopic(strval($questRow['canonical_topic'] ?? $questRow['topic'] ?? ''));
            if ($canonical === '' || isset($seen[$canonical])) {
                continue;
            }
            $seen[$canonical] = true;
            $index[] = [
                'entry_id' => $questRow['entry_id'] ?? null,
                'topic' => $canonical,
                'canonical_topic' => $canonical,
                'aliases' => trim(strval($questRow['aliases'] ?? '')),
                'retrieval_phrases' => '',
                'category' => strtolower(trim(strval($questRow['category'] ?? 'quest'))),
                'source_kind' => trim(strval($questRow['source_kind'] ?? 'factory')) ?: 'factory',
                'catalog_id' => trim(strval($questRow['catalog_id'] ?? '')),
                'catalog_version' => trim(strval($questRow['catalog_version'] ?? '')),
            ];
        }

        return $index;
    }
}

if (!function_exists('synthWorldKnowledgeFetchArticlesByTopics')) {
    /**
     * Fetches full effective article rows ONLY for the given canonical topic IDs.
     *
     * @param list<string> $topics
     * @return array<string, array<string, mixed>> Keyed by normalized canonical topic.
     */
    function synthWorldKnowledgeFetchArticlesByTopics(object $db, array $topics): array
    {
        $wanted = [];
        foreach ($topics as $topic) {
            $canonical = synthWorldKnowledgeNormalizeCanonicalTopic(strval($topic));
            if ($canonical !== '') {
                $wanted[$canonical] = $canonical;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $params = array_values($wanted);
        $placeholders = implode(',', array_fill(0, count($params), '?'));
        $effectiveSql = "SELECT COALESCE(a.entry_id, (-abs(hashtext(c.topic))::bigint)) AS entry_id, "
            . "COALESCE(a.topic, c.topic) AS topic, "
            . "COALESCE(a.canonical_topic, c.topic) AS canonical_topic, "
            . "COALESCE(a.aliases, '') AS factory_aliases, "
            . "COALESCE(a.retrieval_phrases, '') AS retrieval_phrases, "
            . "a.topic_desc AS f_advanced_text, a.knowledge_class AS f_advanced_tags, "
            . "a.topic_desc_basic AS f_basic_text, a.knowledge_class_basic AS f_basic_tags, "
            . "a.tags AS f_tags, a.category AS f_category, "
            . "a.catalog_id, a.catalog_version, "
            . "(a.canonical_topic IS NOT NULL) AS has_factory, "
            . "c.topic AS custom_topic, c.kind AS c_kind, c.source AS c_source, "
            . "c.advanced_text AS c_advanced_text, c.advanced_tags AS c_advanced_tags, "
            . "c.basic_text AS c_basic_text, c.basic_tags AS c_basic_tags, "
            . "c.aliases AS c_aliases, c.tags AS c_tags, c.category AS c_category "
            . "FROM (SELECT wk.* FROM public.core_worldknowledge_article wk "
            . "JOIN public.core_worldknowledge_catalog cat ON cat.catalog_id = wk.catalog_id "
            . "AND cat.catalog_version = wk.catalog_version AND cat.is_active "
            . "WHERE wk.source_kind = 'factory' AND wk.is_active) a "
            . "FULL OUTER JOIN public.core_worldknowledge_custom c ON c.topic = a.canonical_topic "
            . "WHERE a.canonical_topic IN ({$placeholders}) OR c.topic IN ({$placeholders})";
        $fallbackSql = "SELECT entry_id, topic, coalesce(aliases, '') AS aliases, canonical_topic, "
            . "topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, "
            . "source_kind, catalog_id, catalog_version, is_active "
            . "FROM synth.worldknowledge_effective "
            . "WHERE canonical_topic IN ({$placeholders})";

        $rows = synthWorldKnowledgeQueryRows($db, $effectiveSql, [...$params, ...$params], $fallbackSql, $params);
        $joinText = static function (?string $a, ?string $b): string {
            $parts = array_filter([trim((string) $a), trim((string) $b)], static fn (string $v): bool => $v !== '');
            return implode("\n\n", $parts);
        };
        $joinCsv = static function (?string $a, ?string $b): string {
            $parts = array_filter([trim((string) $a), trim((string) $b)], static fn (string $v): bool => $v !== '');
            return implode(', ', $parts);
        };
        $byTopic = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $canonical = synthWorldKnowledgeNormalizeCanonicalTopic(strval(
                $row['canonical_topic'] ?? synthWorldKnowledgeCanonicalTopic(strval($row['topic'] ?? ''))
            ));
            if ($canonical === '' || !isset($wanted[$canonical])) {
                continue;
            }
            if (array_key_exists('has_factory', $row)) {
                $hasFactory = $row['has_factory'] === true || $row['has_factory'] === 't' || $row['has_factory'] === 1 || $row['has_factory'] === '1';
                $hasCustom = $row['custom_topic'] !== null;
                $factory = $hasFactory ? [
                    'basic_text' => (string) ($row['f_basic_text'] ?? ''),
                    'basic_tags' => (string) ($row['f_basic_tags'] ?? ''),
                    'advanced_text' => (string) ($row['f_advanced_text'] ?? ''),
                    'advanced_tags' => (string) ($row['f_advanced_tags'] ?? ''),
                ] : null;
                $custom = $hasCustom ? [
                    'kind' => (string) ($row['c_kind'] ?? ($hasFactory ? 'addition' : 'custom_only')),
                    'source' => (string) ($row['c_source'] ?? 'manual'),
                    'basic_text' => $row['c_basic_text'] === null ? null : (string) $row['c_basic_text'],
                    'basic_tags' => $row['c_basic_tags'] === null ? null : (string) $row['c_basic_tags'],
                    'advanced_text' => $row['c_advanced_text'] === null ? null : (string) $row['c_advanced_text'],
                    'advanced_tags' => $row['c_advanced_tags'] === null ? null : (string) $row['c_advanced_tags'],
                ] : null;
                $sourceKind = $hasFactory
                    ? ($hasCustom ? 'factory+custom' : 'factory')
                    : 'custom';
                $byTopic[$canonical] = [
                    'entry_id' => $row['entry_id'],
                    'topic' => (string) $row['topic'],
                    'canonical_topic' => $canonical,
                    'aliases' => $joinCsv((string) ($row['factory_aliases'] ?? ''), $row['c_aliases'] ?? null),
                    'retrieval_phrases' => (string) ($row['retrieval_phrases'] ?? ''),
                    'topic_desc' => $joinText($factory['advanced_text'] ?? null, $custom['advanced_text'] ?? null),
                    'knowledge_class' => $joinCsv($factory['advanced_tags'] ?? null, $custom['advanced_tags'] ?? null),
                    'topic_desc_basic' => $joinText($factory['basic_text'] ?? null, $custom['basic_text'] ?? null),
                    'knowledge_class_basic' => $joinCsv($factory['basic_tags'] ?? null, $custom['basic_tags'] ?? null),
                    'tags' => trim((string) ($row['c_tags'] ?? '')) !== '' ? (string) $row['c_tags'] : (string) ($row['f_tags'] ?? ''),
                    'category' => trim((string) ($row['c_category'] ?? '')) !== '' ? (string) $row['c_category'] : (string) ($row['f_category'] ?? ''),
                    'source_kind' => $sourceKind,
                    'standalone' => !$hasFactory,
                    'catalog_id' => $row['catalog_id'] ?? null,
                    'catalog_version' => $row['catalog_version'] ?? null,
                    'is_active' => true,
                    'factory' => $factory,
                    'custom' => $custom,
                ];
            } else {
                $byTopic[$canonical] = $row;
            }
        }
        // Active legacy custom rows in core_worldknowledge_article (without a core_worldknowledge_custom overlay)
        // continue to serve as legacy custom rows for backward compatibility with direct article-table writers.
        $legacyTopics = array_values(array_filter(
            array_keys($wanted),
            static fn (string $topic): bool => !isset($byTopic[$topic]) || ($byTopic[$topic]['custom'] ?? null) === null
        ));
        if ($legacyTopics !== []) {
            $lPlace = implode(',', array_fill(0, count($legacyTopics), '?'));
            $legacySql = "SELECT entry_id, topic, coalesce(aliases, '') AS aliases, canonical_topic, "
                . "coalesce(retrieval_phrases, '') AS retrieval_phrases, "
                . "topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, "
                . "source_kind, catalog_id, catalog_version, is_active "
                . "FROM public.core_worldknowledge_article "
                . "WHERE source_kind = 'custom' AND is_active AND canonical_topic IN ({$lPlace})";
            foreach (synthWorldKnowledgeQueryRows($db, $legacySql, $legacyTopics, $legacySql, $legacyTopics) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $canonical = synthWorldKnowledgeNormalizeCanonicalTopic(strval($row['canonical_topic'] ?? ''));
                if ($canonical !== '' && isset($wanted[$canonical])) {
                    $row['standalone'] = !isset($byTopic[$canonical]) || ($byTopic[$canonical]['factory'] ?? null) === null;
                    $byTopic[$canonical] = $row;
                }
            }
        }
        foreach (synthQuestAccessCatalogRows() as $questRow) {
            $canonical = synthWorldKnowledgeNormalizeCanonicalTopic(strval($questRow['canonical_topic'] ?? $questRow['topic'] ?? ''));
            if ($canonical !== '' && isset($wanted[$canonical]) && !isset($byTopic[$canonical])) {
                $byTopic[$canonical] = $questRow;
            }
        }

        return $byTopic;
    }
}

if (!function_exists('synthWorldKnowledgeQueryRows')) {
    /**
     * Executes a read-only parameterized SELECT against either a real sql session (via Doctrine
     * shared-session DBAL connection) or a lightweight test double.
     *
     * @param list<string> $params
     * @param list<string> $fallbackParams
     * @return list<array<string, mixed>>
     */
    function synthWorldKnowledgeQueryRows(
        object $db,
        string $primarySql,
        array $params,
        string $fallbackSql,
        array $fallbackParams
    ): array {
        $run = static function (string $sql, array $values) use ($db): array {
            if ($db instanceof \sql) {
                return \Synth\Core\Doctrine\EntityManagerFactory::forSharedSession($db)
                    ->getConnection()
                    ->fetchAllAssociative($sql, $values);
            }
            if (method_exists($db, 'fetchAllAssociative')) {
                $result = $db->fetchAllAssociative($sql, $values);

                return is_array($result) ? array_values($result) : [];
            }
            if (method_exists($db, 'fetchAll')) {
                $interpolated = $sql;
                if ($values !== []) {
                    $index = 0;
                    $interpolated = preg_replace_callback('/\?/', static function () use (&$index, $values, $db): string {
                        $val = strval($values[$index++] ?? '');

                        return method_exists($db, 'escapeLiteral')
                            ? $db->escapeLiteral($val)
                            : ("'" . str_replace("'", "''", $val) . "'");
                    }, $sql) ?? $sql;
                }
                $result = $db->fetchAll($interpolated);

                return is_array($result) ? array_values($result) : [];
            }

            return [];
        };

        try {
            return $run($primarySql, $params);
        } catch (\SYNTHProtocolCancelled $cancelled) {
            throw $cancelled;
        } catch (\Throwable) {
            try {
                return $run($fallbackSql, $fallbackParams);
            } catch (\SYNTHProtocolCancelled $cancelled) {
                throw $cancelled;
            } catch (\Throwable) {
                return [];
            }
        }
    }
}

/** Deterministically grounds Fallout dialogue in the installed World Knowledge catalog. */
final class SynthWorldKnowledgeRetriever
{
    public const VERSION = 'synth-fallout4-parity-v2';

    /** @var list<array{entry_id: int|string|null, topic: string, canonical_topic: string, aliases: string, retrieval_phrases: string, category: string, source_kind: string, catalog_id: string, catalog_version: string}>|null */
    private ?array $preparedIndex = null;

    /** @param list<array<string, mixed>> $catalog Full rows or lightweight search index entries. */
    public function __construct(array $catalog = [])
    {
        if ($catalog !== []) {
            $this->preparedIndex = synthWorldKnowledgeNormalizeSearchIndex($catalog);
        }
    }

    public static function isEligibleRequest(string $requestType): bool
    {
        return in_array(strtolower(trim($requestType)), [
            'inputtext',
            'inputtext_s',
            'ginputtext',
            'ginputtext_s',
            'rechat',
            'continue',
            'instruction',
            'suggestion',
        ], true);
    }

    public static function isExplicitKnowledgeRequest(string $text): bool
    {
        return \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::asksForLore($text);
    }

    /** Limit history carry-over to short, explicitly referential follow-up lines. */
    public static function shouldUsePreviousExchange(string $text): bool
    {
        $normalized = self::normalize($text);
        if ($normalized === '' || mb_strlen($normalized, 'UTF-8') > 240) {
            return false;
        }
        if (preg_match('/^(?:ok(?:ay)?|thanks?|thank you|sure|right|fine|good|got it|i see|never mind|nevermind|forget it|lets go|let us go)$/u', $normalized) === 1) {
            return false;
        }
        if (preg_match('/\b(?:tell me more|go on|what else|anything else|what happened next|why is that|how so)\b/u', $normalized) === 1) {
            return true;
        }
        $reference = preg_match('/\b(?:it|its|they|them|their|theirs|he|him|his|she|her|hers|this|that|these|those|there|former|latter)\b/u', $normalized) === 1;
        $cue = preg_match('/\b(?:who|what|where|when|why|how|which|leader|leaders|founder|founders|origin|origins|history|story|purpose|member|members|enemy|enemies|ally|allies|located|happened|mean|means|more|else|dangerous|safe|powerful|important)\b/u', $normalized) === 1;

        return $reference && $cue;
    }

    /**
     * Strips an optional leading "Speaker: " label (as in legacy dialogue lines) so speaker names
     * are not mistaken for lore topics mentioned in the utterance.
     */
    public static function stripSpeakerLabel(string $text): string
    {
        if (!preg_match('/^\s*([^:\r\n]{1,60}):\s+(.+)$/su', $text, $match)) {
            return trim($text);
        }
        $label = self::normalize(strval($match[1]));
        $tokens = preg_split('/\s+/u', $label) ?: [];
        if ($label === '' || count($tokens) > 4 || preg_match('/^(?:i|we|they|he|she|you|it|there)\b/u', $label)) {
            return trim($text);
        }

        return trim(strval($match[2]));
    }

    /**
     * Extracts all whole-word topics named in $text using WorldKnowledgeRules::topicGroups() and
     * orderTopics() — no single-word lore suppression and no artificial 1-topic cap.
     *
     * @param list<array<string, mixed>> $catalog
     * @return array{version: string, topics: list<string>, matches: list<array<string, mixed>>, rejected: list<array<string, mixed>>, tag_decisions: list<array<string, mixed>>, fallback_eligible: bool, elapsed_ms: float}
     */
    public function extract(
        string $text,
        array $catalog = [],
        int $limit = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::MAX_CANDIDATES,
        ?string $locationName = null
    ): array {
        $started = hrtime(true);
        $limit = max(1, min(\Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::MAX_CANDIDATES, $limit));
        $utterance = self::stripSpeakerLabel($text);
        $explicitRequest = self::isExplicitKnowledgeRequest($utterance);
        $index = $this->indexFor($catalog);
        if (($utterance === '' && trim((string) $locationName) === '') || $index === []) {
            return $this->result([], [], [], [], $explicitRequest, $started);
        }

        $groups = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::topicGroups($index, $locationName, $utterance);
        $ordered = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::orderTopics($groups['line'], $groups['location']);
        $topics = array_slice($ordered, 0, $limit);

        $lineSet = array_flip($groups['line']);
        $matches = [];
        foreach ($topics as $position => $topic) {
            $matches[] = [
                'topic' => $topic,
                'source' => isset($lineSet[$topic]) ? 'named' : 'location',
                'rank' => $position,
            ];
        }

        return $this->result(
            $matches,
            [],
            [],
            $topics,
            $groups['line'] === [] && $explicitRequest,
            $started
        );
    }

    /**
     * Resolves suggestions only when each suggestion names exactly one catalog topic.
     *
     * @param list<string> $suggestions
     * @param list<array<string, mixed>> $catalog
     * @return list<string>
     */
    public function resolveSuggestions(
        array $suggestions,
        array $catalog = [],
        int $limit = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::MAX_CANDIDATES
    ): array {
        $index = $this->indexFor($catalog);
        $limit = max(1, min(\Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::MAX_CANDIDATES, $limit));
        $resolved = [];
        foreach ($suggestions as $suggestion) {
            if (!is_string($suggestion) || trim($suggestion) === '') {
                continue;
            }
            $topic = \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeTopicRouter::resolve($index, trim($suggestion));
            if ($topic !== null && !in_array($topic, $resolved, true)) {
                $resolved[] = $topic;
            }
            if (count($resolved) >= $limit) {
                break;
            }
        }

        return $resolved;
    }

    public static function normalize(string $value): string
    {
        return \Synth\Managers\WorldKnowledgeManager\WorldKnowledgeRules::searchText($value);
    }

    public static function compact(string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', self::normalize($value)) ?? '';
    }

    /**
     * @param list<array<string, mixed>> $catalog
     * @return list<array{entry_id: int|string|null, topic: string, canonical_topic: string, aliases: string, retrieval_phrases: string, category: string, source_kind: string, catalog_id: string, catalog_version: string}>
     */
    private function indexFor(array $catalog): array
    {
        if ($catalog !== []) {
            return synthWorldKnowledgeNormalizeSearchIndex($catalog);
        }

        return $this->preparedIndex ?? [];
    }

    /**
     * @param list<array<string, mixed>> $matches
     * @param list<array<string, mixed>> $rejected
     * @param list<array<string, mixed>> $tagDecisions
     * @param list<string> $topics
     * @return array{version: string, topics: list<string>, matches: list<array<string, mixed>>, rejected: list<array<string, mixed>>, tag_decisions: list<array<string, mixed>>, fallback_eligible: bool, elapsed_ms: float}
     */
    private function result(array $matches, array $rejected, array $tagDecisions, array $topics, bool $fallbackEligible, int $started): array
    {
        return [
            'version' => self::VERSION,
            'topics' => array_values($topics),
            'matches' => array_values($matches),
            'rejected' => array_values($rejected),
            'tag_decisions' => array_values($tagDecisions),
            'fallback_eligible' => $fallbackEligible,
            'elapsed_ms' => round((hrtime(true) - $started) / 1_000_000, 3),
        ];
    }
}

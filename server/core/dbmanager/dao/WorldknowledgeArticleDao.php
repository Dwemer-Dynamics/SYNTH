<?php

// Reads and writes public.core_worldknowledge_article (factory catalog rows and legacy custom compatibility)
// and reads combined factory + additive core_worldknowledge_custom rows in single statements.

declare(strict_types=1);

namespace Synth\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use LogicException;
use Synth\Core\Entities\Base\AbstractWorldknowledgeArticle;
use Synth\Managers\WorldKnowledgeManager\WorldKnowledgeImporter;

/** Finds and manages rows of core_worldknowledge_article. */
class WorldknowledgeArticleDao
{
    use UsesEntityManager;

    private const TIME_FORMAT = 'Y-m-d H:i:s';

    /** One row by its primary key, or null. */
    public function find(int|string $entryId): ?AbstractWorldknowledgeArticle
    {
        return $this->fresh()->find(AbstractWorldknowledgeArticle::class, $entryId);
    }

    /** One active factory article by canonical topic, or null. */
    public function findByCanonicalTopic(string $canonicalTopic): ?AbstractWorldknowledgeArticle
    {
        return $this->fresh()->getRepository(AbstractWorldknowledgeArticle::class)->findOneBy([
            'canonicalTopic' => $canonicalTopic,
            'sourceKind' => 'factory',
            'isActive' => true,
        ]);
    }

    /** Tells whether an active factory article exists for this canonical topic. */
    public function existsFactoryTopic(string $canonicalTopic): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1 FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic = ? LIMIT 1",
            [$canonicalTopic]
        ) !== false;
    }

    /** Returns row_sha256 of every active factory article keyed by canonical_topic. @return array<string, string> */
    public function checksums(): array
    {
        $checksums = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT canonical_topic, row_sha256 FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active"
        ) as $row) {
            $checksums[(string) $row['canonical_topic']] = (string) $row['row_sha256'];
        }

        return $checksums;
    }

    /**
     * Writes validated factory rows idempotently: new topics are inserted, changed ones rewritten, unchanged ones left alone.
     * Topics missing from the package are kept.
     *
     * @param list<array<string, string>> $rows
     * @param array<string, string> $storedChecksums canonical_topic => row_sha256
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public function saveRows(
        array $rows,
        array $storedChecksums,
        string $catalogId,
        string $catalogVersion,
        DateTimeImmutable $now
    ): array {
        $connection = $this->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $unchangedTopics = [];
        $nullable = static fn (mixed $value): ?string => trim(strval($value)) === '' ? null : trim(strval($value));
        $nowUtc = $now->format(self::TIME_FORMAT);

        foreach ($rows as $row) {
            $topic = (string) $row['topic'];
            $sha = (string) $row['row_sha256'];
            $stored = $storedChecksums[$topic] ?? null;
            if ($stored === $sha && $sha !== '') {
                $unchangedTopics[] = $topic;
                $counts['unchanged']++;
                continue;
            }
            $aliases = (string) ($row['aliases'] ?? '');
            $retrievalPhrases = (string) ($row['retrieval_phrases'] ?? '');
            $advancedText = $nullable($row['advanced_text'] ?? $row['topic_desc'] ?? '');
            $advancedTags = $nullable($row['advanced_tags'] ?? $row['knowledge_class'] ?? '');
            $basicText = (string) ($row['basic_text'] ?? $row['topic_desc_basic'] ?? '');
            $basicTags = $nullable($row['basic_tags'] ?? $row['knowledge_class_basic'] ?? '');
            $keywords = (string) ($row['keywords'] ?? $row['tags'] ?? '');
            $category = (string) ($row['category'] ?? '');

            if ($stored === null) {
                $connection->executeStatement(
                    'INSERT INTO public.core_worldknowledge_article ('
                    . 'topic, canonical_topic, aliases, retrieval_phrases, topic_desc, knowledge_class, '
                    . 'topic_desc_basic, knowledge_class_basic, tags, category, source_kind, catalog_id, '
                    . 'catalog_version, content_hash, row_sha256, is_active, created_at, updated_at, native_vector'
                    . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'factory\', ?, ?, ?, ?, TRUE, ?, ?, '
                    . "setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'A')"
                    . "|| setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'A')"
                    . "|| setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'B')"
                    . "|| setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'C'))",
                    [
                        $topic, $topic, $aliases, $retrievalPhrases, $advancedText, $advancedTags,
                        $basicText, $basicTags, $keywords, $category, $catalogId, $catalogVersion,
                        $sha, $sha, $nowUtc, $nowUtc,
                        $topic, $aliases, $advancedText, $basicText,
                    ]
                );
                $counts['inserted']++;
            } else {
                $connection->executeStatement(
                    "UPDATE public.core_worldknowledge_article
                        SET aliases = ?, retrieval_phrases = ?, topic_desc = ?, knowledge_class = ?,
                            topic_desc_basic = ?, knowledge_class_basic = ?, tags = ?, category = ?,
                            catalog_id = ?, catalog_version = ?, content_hash = ?, row_sha256 = ?,
                            updated_at = ?,
                            native_vector = setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'A')
                                || setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'A')
                                || setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'B')
                                || setweight(to_tsvector('simple', coalesce(CAST(? AS text), '')), 'C')
                      WHERE source_kind = 'factory' AND is_active AND canonical_topic = ?",
                    [
                        $aliases, $retrievalPhrases, $advancedText, $advancedTags,
                        $basicText, $basicTags, $keywords, $category,
                        $catalogId, $catalogVersion, $sha, $sha, $nowUtc,
                        $topic, $aliases, $advancedText, $basicText,
                        $topic,
                    ]
                );
                $counts['updated']++;
            }
        }

        if ($unchangedTopics !== []) {
            $this->repointTopicsToCatalog($unchangedTopics, $catalogId, $catalogVersion);
        }

        return $counts;
    }

    /**
     * Aligns active factory rows for $topics to ($catalogId, $catalogVersion) without rewriting content or timestamps.
     *
     * @param list<string> $topics
     */
    public function repointTopicsToCatalog(array $topics, string $catalogId, string $catalogVersion): int
    {
        if ($topics === []) {
            return 0;
        }
        $updated = 0;
        $connection = $this->connection();
        foreach (array_chunk(array_values(array_unique($topics)), 5000) as $chunk) {
            $updated += (int) $connection->executeStatement(
                "UPDATE public.core_worldknowledge_article
                    SET catalog_id = :catalogId, catalog_version = :catalogVersion
                  WHERE source_kind = 'factory'
                    AND is_active
                    AND canonical_topic IN (:topics)
                    AND (catalog_id IS DISTINCT FROM :catalogId OR catalog_version IS DISTINCT FROM :catalogVersion)",
                [
                    'catalogId' => $catalogId,
                    'catalogVersion' => $catalogVersion,
                    'topics' => $chunk,
                ],
                ['topics' => ArrayParameterType::STRING]
            );
        }

        return $updated;
    }

    /**
     * Moves active factory rows owned by $fromCatalogId (excluding any version prefix in $excludeVersionPrefixes,
     * or restricted to $onlyVersionPrefix when given) to ($toCatalogId, $toCatalogVersion) so kept-absent rows stay visible.
     *
     * @param list<string> $excludeVersionPrefixes
     */
    public function repointCatalogOwnedRows(
        string $fromCatalogId,
        string $toCatalogId,
        string $toCatalogVersion,
        ?string $onlyVersionPrefix = null,
        array $excludeVersionPrefixes = []
    ): int {
        $sql = "UPDATE public.core_worldknowledge_article
                   SET catalog_id = :toCatalogId, catalog_version = :toCatalogVersion
                 WHERE source_kind = 'factory'
                   AND is_active
                   AND catalog_id = :fromCatalogId
                   AND (catalog_id IS DISTINCT FROM :toCatalogId OR catalog_version IS DISTINCT FROM :toCatalogVersion)";
        $params = [
            'fromCatalogId' => $fromCatalogId,
            'toCatalogId' => $toCatalogId,
            'toCatalogVersion' => $toCatalogVersion,
        ];
        if ($onlyVersionPrefix !== null && $onlyVersionPrefix !== '') {
            $sql .= " AND COALESCE(catalog_version, '') LIKE :onlyPrefix ESCAPE '!'";
            $params['onlyPrefix'] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $onlyVersionPrefix) . '%';
        }
        foreach (array_values($excludeVersionPrefixes) as $index => $prefix) {
            if ($prefix === '') {
                continue;
            }
            $key = 'excludePrefix' . $index;
            $sql .= " AND COALESCE(catalog_version, '') NOT LIKE :{$key} ESCAPE '!'";
            $params[$key] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%';
        }

        return (int) $this->connection()->executeStatement($sql, $params);
    }

    /**
     * Returns catalog_version for each active factory topic present among $topics.
     *
     * @param list<string> $topics
     * @return array<string, string>
     */
    public function catalogVersionsOf(array $topics): array
    {
        if ($topics === []) {
            return [];
        }
        $versions = [];
        foreach (array_chunk($topics, 5000) as $chunk) {
            foreach ($this->connection()->fetchAllAssociative(
                "SELECT canonical_topic, COALESCE(catalog_version, '') AS catalog_version "
                . "FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND canonical_topic IN (:topics)",
                ['topics' => $chunk],
                ['topics' => ArrayParameterType::STRING]
            ) as $row) {
                $versions[(string) $row['canonical_topic']] = (string) $row['catalog_version'];
            }
        }

        return $versions;
    }

    /** Number of active factory articles. */
    public function countFactory(): int
    {
        return (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active"
        );
    }

    /** Distinct nonblank categories of active factory articles, in byte order. @return list<string> */
    public function categories(): array
    {
        $categories = array_map('strval', $this->connection()->fetchFirstColumn(
            "SELECT DISTINCT category FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active AND COALESCE(category, '') <> ''"
        ));
        sort($categories, SORT_STRING);

        return $categories;
    }

    /**
     * Lightweight search index across active factory articles (with any custom addition aliases) and custom_only entries.
     * Never reads article bodies.
     *
     * @return list<array{topic: string, aliases: string, retrieval_phrases: string}>
     */
    public function searchIndex(): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT a.canonical_topic AS topic, "
            . "CASE WHEN COALESCE(btrim(c.aliases), '') <> '' AND COALESCE(btrim(a.aliases), '') <> '' THEN a.aliases || ', ' || c.aliases "
            . "WHEN COALESCE(btrim(c.aliases), '') <> '' THEN c.aliases ELSE COALESCE(a.aliases, '') END AS aliases, "
            . "COALESCE(a.retrieval_phrases, '') AS retrieval_phrases "
            . "FROM public.core_worldknowledge_article a "
            . "LEFT JOIN public.core_worldknowledge_custom c ON c.topic = a.canonical_topic AND c.kind = 'addition' "
            . "WHERE a.source_kind = 'factory' AND a.is_active "
            . "UNION ALL "
            . "SELECT c.topic, COALESCE(c.aliases, '') AS aliases, '' AS retrieval_phrases "
            . "FROM public.core_worldknowledge_custom c WHERE c.kind = 'custom_only' "
            . 'ORDER BY topic'
        );

        return array_map(static fn (array $row): array => [
            'topic' => (string) $row['topic'],
            'aliases' => (string) $row['aliases'],
            'retrieval_phrases' => (string) $row['retrieval_phrases'],
        ], $rows);
    }

    /**
     * Pages the World Knowledge library: every stock article and every authored entry in core_worldknowledge_custom.
     *
     * @param array{q: string, category: string, source: string, order: string, limit: int, offset: int} $options
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function library(array $options): array
    {
        $connection = $this->connection();
        $library = "SELECT canonical_topic AS topic, 'stock' AS source, 'stock' AS kind, aliases, tags AS keywords, category, "
            . 'topic_desc_basic AS basic_text, knowledge_class_basic AS basic_tags, topic_desc AS advanced_text, knowledge_class AS advanced_tags '
            . "FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active "
            . "UNION ALL SELECT c.topic, CASE WHEN c.source = 'manual' THEN 'manual' ELSE 'custom' END, c.kind, "
            . 'c.aliases, c.tags, COALESCE(c.category, a.category), '
            . 'c.basic_text, c.basic_tags, c.advanced_text, c.advanced_tags '
            . "FROM public.core_worldknowledge_custom c LEFT JOIN public.core_worldknowledge_article a "
            . "ON a.canonical_topic = c.topic AND a.source_kind = 'factory' AND a.is_active";
        $where = '1 = 1';
        $parameters = [];
        if ($options['q'] !== '') {
            $where .= " AND (lower(l.topic) LIKE :q ESCAPE '!' OR lower(coalesce(l.aliases, '')) LIKE :q ESCAPE '!' "
                . "OR lower(coalesce(l.keywords, '')) LIKE :q ESCAPE '!' OR lower(coalesce(l.basic_tags, '')) LIKE :q ESCAPE '!' "
                . "OR lower(coalesce(l.advanced_tags, '')) LIKE :q ESCAPE '!')";
            $parameters['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($options['q'])) . '%';
        }
        if ($options['category'] !== '') {
            $where .= ' AND l.category = :category';
            $parameters['category'] = $options['category'];
        }
        if ($options['source'] !== '') {
            $where .= ' AND l.source = :source';
            $parameters['source'] = $options['source'];
        }
        $total = (int) $connection->fetchOne('SELECT count(*) FROM (' . $library . ') l WHERE ' . $where, $parameters);
        $direction = $options['order'] === 'desc' ? ' DESC' : '';
        $items = $connection->fetchAllAssociative(
            'SELECT l.* FROM (' . $library . ') l WHERE ' . $where
            . ' ORDER BY l.topic' . $direction . ", CASE WHEN l.source = 'stock' THEN 0 ELSE 1 END"
            . ' LIMIT ' . $options['limit'] . ' OFFSET ' . $options['offset'],
            $parameters
        );

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Returns supplied factory rows and authored overlays from core_worldknowledge_custom in one statement.
     *
     * @param list<string> $topics
     * @return array<string, array{factory: ?array<string, string>, custom: ?array<string, mixed>}>
     */
    public function findCombined(array $topics): array
    {
        if ($topics === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT COALESCE(a.canonical_topic, c.topic) AS topic, a.canonical_topic AS factory_topic, '
            . 'a.topic_desc_basic AS f_basic_text, a.knowledge_class_basic AS f_basic_tags, '
            . 'a.topic_desc AS f_advanced_text, a.knowledge_class AS f_advanced_tags, '
            . 'c.topic AS custom_topic, c.kind AS c_kind, '
            . 'c.basic_text AS c_basic_text, c.basic_tags AS c_basic_tags, '
            . 'c.advanced_text AS c_advanced_text, c.advanced_tags AS c_advanced_tags '
            . "FROM (SELECT * FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active) a "
            . 'FULL OUTER JOIN public.core_worldknowledge_custom c ON c.topic = a.canonical_topic '
            . 'WHERE a.canonical_topic IN (:articleTopics) OR c.topic IN (:customTopics)',
            ['articleTopics' => $topics, 'customTopics' => $topics],
            ['articleTopics' => ArrayParameterType::STRING, 'customTopics' => ArrayParameterType::STRING]
        );

        $combined = [];
        foreach ($rows as $row) {
            $combined[(string) $row['topic']] = [
                'factory' => $row['factory_topic'] === null ? null : [
                    'basic_text' => (string) ($row['f_basic_text'] ?? ''),
                    'basic_tags' => (string) ($row['f_basic_tags'] ?? ''),
                    'advanced_text' => (string) ($row['f_advanced_text'] ?? ''),
                    'advanced_tags' => (string) ($row['f_advanced_tags'] ?? ''),
                ],
                'custom' => $row['custom_topic'] === null ? null : [
                    'kind' => (string) $row['c_kind'],
                    'basic_text' => $row['c_basic_text'],
                    'basic_tags' => $row['c_basic_tags'],
                    'advanced_text' => $row['c_advanced_text'],
                    'advanced_tags' => $row['c_advanced_tags'],
                ],
            ];
        }

        return $combined;
    }

    /** Visits combined topics in bounded chunks for an administrative preview. */
    public function scanCombined(callable $visit): void
    {
        $connection = $this->connection();
        $after = '';
        do {
            $rows = $connection->fetchAllAssociative(
                "SELECT COALESCE(a.canonical_topic, c.topic) AS topic, "
                . 'COALESCE(a.category, c.category, \'\') AS category, a.catalog_version '
                . "FROM (SELECT canonical_topic, category, catalog_version FROM public.core_worldknowledge_article WHERE source_kind = 'factory' AND is_active) a "
                . 'FULL OUTER JOIN public.core_worldknowledge_custom c ON c.topic = a.canonical_topic '
                . 'WHERE COALESCE(a.canonical_topic, c.topic) > ? ORDER BY COALESCE(a.canonical_topic, c.topic) LIMIT 100',
                [$after]
            );
            if ($rows === []) {
                break;
            }
            $combined = $this->findCombined(array_map('strval', array_column($rows, 'topic')));
            foreach ($rows as $row) {
                $topic = (string) $row['topic'];
                if (isset($combined[$topic])) {
                    $visit($row, $combined[$topic]);
                }
                $after = $topic;
            }
        } while (count($rows) === 100);
    }

    /** Stores an embedding (a '[1,2,...]' vector text) on the article whose first topic part matches (any case). */
    public function setVectorByTopic(string $canonicalTopic, string $vectorText): void
    {
        $this->connection()->executeStatement(
            "update core_worldknowledge_article set vector384=CAST(? AS public.vector) where lower(split_part(topic, ',', 1))=lower(?)",
            [$vectorText, $canonicalTopic]
        );
    }

    /**
     * The five articles closest to four query embeddings (topic fields and the five distance columns).
     *
     * @param list<string> $vectors four vector texts
     * @return list<array<string, mixed>>
     */
    public function nearestToVectors(array $vectors): array
    {
        [$v1, $v2, $v3, $v4] = array_values($vectors);

        return $this->connection()->fetchAllAssociative(
            "SELECT  topic_desc,
                                topic,
                                knowledge_class,
                                knowledge_class_basic,
                                topic_desc_basic,
                    vector384 <-> CAST(:v1 AS public.vector) as distance1,
                    vector384 <-> CAST(:v2 AS public.vector) as distance2,
                    vector384 <-> CAST(:v3 AS public.vector) as distance3,
                    vector384 <-> CAST(:v4 AS public.vector) as distance4,
                    ((vector384 <-> CAST(:v1 AS public.vector)) + (vector384 <-> CAST(:v2 AS public.vector))/4 + (vector384 <-> CAST(:v3 AS public.vector))/2 + (vector384 <-> CAST(:v4 AS public.vector))/2 )/2 as distance
                FROM public.core_worldknowledge_article
                WHERE vector384 IS NOT NULL
                ORDER BY ((vector384 <-> CAST(:v1 AS public.vector)) + (vector384 <-> CAST(:v2 AS public.vector))/4 + (vector384 <-> CAST(:v3 AS public.vector))/2 + (vector384 <-> CAST(:v4 AS public.vector))/2 )/4 ASC
                LIMIT 5 OFFSET 0",
            ['v1' => $v1, 'v2' => $v2, 'v3' => $v3, 'v4' => $v4]
        );
    }

    /** Rows ordered by primary key, at most $limit. @return list<AbstractWorldknowledgeArticle> */
    public function findAll(int $limit = 1000): array
    {
        return array_values($this->fresh()->getRepository(AbstractWorldknowledgeArticle::class)->findBy([], ['entryId' => 'ASC'], max(1, $limit)));
    }

    /** The topic and aliases of every effective article, aliases never null. @return list<array<string, mixed>> */
    public function effectiveAliasRows(): array
    {
        return $this->connection()->fetchAllAssociative("SELECT topic, coalesce(aliases, '') AS aliases FROM synth.worldknowledge_effective");
    }

    /** topic, canonical_topic and source_kind of the effective article with that canonical topic, or null. @return array<string, mixed>|null */
    public function effectiveOrigin(string $canonicalTopic): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT topic, canonical_topic, source_kind FROM synth.worldknowledge_effective WHERE canonical_topic = ? LIMIT 1',
            [$canonicalTopic]
        );

        return $row === false ? null : $row;
    }

    /**
     * Inserts or updates the active custom article with that canonical topic.
     *
     * @param array<string, mixed> $f
     */
    public function upsertCustom(array $f): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO public.core_worldknowledge_article (
                topic, aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, canonical_topic, source_kind, is_active
             )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'custom', TRUE)
             ON CONFLICT (canonical_topic) WHERE source_kind='custom' AND is_active
             DO UPDATE SET
                topic = EXCLUDED.topic, aliases = EXCLUDED.aliases, topic_desc = EXCLUDED.topic_desc,
                knowledge_class = EXCLUDED.knowledge_class, topic_desc_basic = EXCLUDED.topic_desc_basic,
                knowledge_class_basic = EXCLUDED.knowledge_class_basic, tags = EXCLUDED.tags, category = EXCLUDED.category,
                updated_at = CURRENT_TIMESTAMP",
            [$f['topic'], $f['aliases'], $f['topic_desc'], $f['knowledge_class'], $f['topic_desc_basic'], $f['knowledge_class_basic'], $f['tags'], $f['category'], $f['canonical_topic']]
        );
    }

    /**
     * Inserts one active custom article and returns its entry_id.
     *
     * @param array<string, mixed> $f
     */
    public function insertCustom(array $f): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO public.core_worldknowledge_article (
                topic, aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category, canonical_topic, source_kind, is_active
             )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'custom', TRUE)
             RETURNING entry_id",
            [$f['topic'], $f['aliases'], $f['topic_desc'], $f['knowledge_class'], $f['topic_desc_basic'], $f['knowledge_class_basic'], $f['tags'], $f['category'], $f['canonical_topic']]
        );
    }

    /** Rewrites the active custom article $entryId with $f. Returns the number of rows changed. @param array<string, mixed> $f */
    public function updateActiveCustom(int $entryId, array $f): int
    {
        return (int) $this->connection()->executeStatement(
            "UPDATE public.core_worldknowledge_article
                SET topic = ?, aliases = ?, topic_desc = ?, knowledge_class = ?, topic_desc_basic = ?, knowledge_class_basic = ?, tags = ?,
                    category = ?, canonical_topic = ?, updated_at = CURRENT_TIMESTAMP
              WHERE entry_id = ? AND source_kind = 'custom' AND is_active",
            [$f['topic'], $f['aliases'], $f['topic_desc'], $f['knowledge_class'], $f['topic_desc_basic'], $f['knowledge_class_basic'], $f['tags'], $f['category'], $f['canonical_topic'], $entryId]
        );
    }

    /** Moves the custom article $entryId out of (false) or back into (true) use. */
    public function setCustomActive(int $entryId, bool $active): int
    {
        return (int) $this->connection()->executeStatement(
            "UPDATE public.core_worldknowledge_article SET is_active = ?, updated_at = CURRENT_TIMESTAMP
              WHERE entry_id = ? AND source_kind = 'custom' AND is_active = ?",
            [$active, $entryId, !$active],
            [ParameterType::BOOLEAN, ParameterType::INTEGER, ParameterType::BOOLEAN]
        );
    }

    /** The source_kind, is_active, topic and canonical_topic of one article, or null. @return array<string, mixed>|null */
    public function ownership(int $entryId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT entry_id, source_kind, is_active, topic, canonical_topic FROM public.core_worldknowledge_article WHERE entry_id = ?',
            [$entryId]
        );

        return $row === false ? null : $row;
    }

    /** Recomputes the search vector of the custom article with that canonical topic. Throws on a database error. */
    public function refreshCustomVector(string $canonicalTopic): void
    {
        $this->connection()->executeStatement(
            "UPDATE public.core_worldknowledge_article
                SET native_vector =
                      setweight(to_tsvector(coalesce(topic, '')), 'A')
                    || setweight(to_tsvector(coalesce(aliases, '')), 'A')
                    || setweight(to_tsvector(coalesce(topic_desc, '')), 'B')
                    || setweight(to_tsvector(coalesce(topic_desc_basic, '')), 'C')
              WHERE canonical_topic = ? AND source_kind = 'custom'",
            [$canonicalTopic]
        );
    }

    /** The active custom articles for CSV export (ordered by canonical topic). @return list<array<string, mixed>> */
    public function exportCustom(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT topic, aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic, tags, category
               FROM public.core_worldknowledge_article WHERE source_kind = 'custom' AND is_active ORDER BY canonical_topic"
        );
    }

    /** Deletes every custom article; factory rows stay. */
    public function deleteAllCustom(): void
    {
        $this->connection()->executeStatement("DELETE FROM public.core_worldknowledge_article WHERE source_kind = 'custom'");
    }

    /** Topic and description of every article that has no 384-dimension vector yet. @return list<array<string, mixed>> */
    public function withoutVector384(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT topic, topic_desc FROM core_worldknowledge_article WHERE vector384 IS NULL');
    }

    /** Number of active factory articles in active catalogs (home dashboard). */
    public function dashboardFactoryCount(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM public.core_worldknowledge_article AS article JOIN public.core_worldknowledge_catalog AS catalog'
            . ' ON article.catalog_id=catalog.catalog_id AND article.catalog_version=catalog.catalog_version'
            . " WHERE article.source_kind='factory' AND article.is_active AND catalog.is_active"
        );
    }

    /** The effective World Knowledge projection. @return list<array<string, mixed>> */
    public function effectiveCatalog(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT entry_id, topic, aliases, canonical_topic, topic_desc, knowledge_class, topic_desc_basic,
                    knowledge_class_basic, tags, category, source_kind, catalog_id, catalog_version, is_active
               FROM synth.worldknowledge_effective
              ORDER BY canonical_topic"
        );
    }

    /** The article table read as custom rows, for installs whose projection view is missing. @return list<array<string, mixed>> */
    public function fallbackCatalog(): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT topic, ''::text AS aliases, lower(btrim(split_part(topic, ',', 1))) AS canonical_topic,
                    topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic,
                    tags, category, 'custom'::text AS source_kind, NULL::text AS catalog_id,
                    NULL::text AS catalog_version, TRUE AS is_active
               FROM public.core_worldknowledge_article
              ORDER BY lower(btrim(split_part(topic, ',', 1)))"
        );
    }

    /**
     * Effective rows whose topic or an alias normalizes to one of the signals.
     *
     * @param list<string> $signals
     * @return list<array<string, mixed>>
     */
    public function effectiveRowsForSignals(array $signals): array
    {
        $in = implode(',', array_fill(0, count($signals), '?'));

        return $this->connection()->fetchAllAssociative(
            "SELECT topic, aliases, canonical_topic, topic_desc, knowledge_class, topic_desc_basic,
                        knowledge_class_basic, category, source_kind, catalog_id, catalog_version
                   FROM synth.worldknowledge_effective
                  WHERE EXISTS (
                        SELECT 1
                          FROM regexp_split_to_table(concat_ws(',', topic, aliases), E'\\\\s*,\\\\s*') AS topic_alias
                         WHERE btrim(regexp_replace(replace(lower(topic_alias), '_', ' '), '[^a-z0-9]+', ' ', 'g'))
                               IN (" . $in . ")
                  )",
            array_values($signals)
        );
    }

    /**
     * The article-table form of effectiveRowsForSignals(), for installs whose projection view is missing.
     *
     * @param list<string> $signals
     * @return list<array<string, mixed>>
     */
    public function articleRowsForSignals(array $signals): array
    {
        $in = implode(',', array_fill(0, count($signals), '?'));

        return $this->connection()->fetchAllAssociative(
            "SELECT topic, ''::text AS aliases, topic_desc, knowledge_class, topic_desc_basic, knowledge_class_basic
                   FROM public.core_worldknowledge_article
                  WHERE EXISTS (
                        SELECT 1
                          FROM regexp_split_to_table(topic, E'\\\\s*,\\\\s*') AS topic_alias
                         WHERE btrim(regexp_replace(replace(lower(topic_alias), '_', ' '), '[^a-z0-9]+', ' ', 'g'))
                               IN (" . $in . ")
                  )",
            array_values($signals)
        );
    }

    /** Deletes every factory article; false when the statement fails. */
    public function deleteFactoryRows(): bool
    {
        return $this->run("DELETE FROM public.core_worldknowledge_article WHERE source_kind='factory'", []);
    }

    /** Clears factory catalogue metadata from non-factory rows; false when the statement fails. */
    public function detachCustomRowsFromCatalog(): bool
    {
        return $this->run("UPDATE public.core_worldknowledge_article SET catalog_id=NULL, catalog_version=NULL WHERE source_kind<>'factory'"
            . ' AND (catalog_id IS NOT NULL OR catalog_version IS NOT NULL)', []);
    }

    /**
     * Inserts one factory article with its weighted search vector, retrieval_phrases and row_sha256.
     *
     * @param array<string, string> $row
     */
    public function insertFactoryRow(array $row, string $catalogId, string $catalogVersion): bool
    {
        $nullable = static fn (mixed $value): ?string => trim(strval($value)) === '' ? null : trim(strval($value));
        $retrievalPhrases = trim(strval($row['retrieval_phrases'] ?? ''));
        $rowSha256 = trim(strval($row['row_sha256'] ?? ''));
        if ($rowSha256 === '') {
            $rowSha256 = WorldKnowledgeImporter::rowSha256([
                'topic' => strval($row['canonical_topic'] ?? $row['topic'] ?? ''),
                'aliases' => strval($row['aliases'] ?? ''),
                'retrieval_phrases' => $retrievalPhrases,
                'topic_desc' => $nullable($row['topic_desc'] ?? '') ?? '',
                'knowledge_class' => $nullable($row['knowledge_class'] ?? '') ?? '',
                'topic_desc_basic' => strval($row['topic_desc_basic'] ?? ''),
                'knowledge_class_basic' => $nullable($row['knowledge_class_basic'] ?? '') ?? '',
                'tags' => strval($row['tags'] ?? ''),
                'category' => strval($row['category'] ?? ''),
            ]);
        }

        return $this->run(
            'INSERT INTO public.core_worldknowledge_article ('
            . 'topic,canonical_topic,aliases,retrieval_phrases,topic_desc,knowledge_class,topic_desc_basic,knowledge_class_basic,'
            . 'tags,category,source_kind,catalog_id,catalog_version,content_hash,row_sha256,native_vector'
            . ') VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'
            . "setweight(to_tsvector('simple',coalesce(CAST(? AS text),'')),'A')"
            . "||setweight(to_tsvector('simple',coalesce(CAST(? AS text),'')),'A')"
            . "||setweight(to_tsvector('simple',coalesce(CAST(? AS text),'')),'B')"
            . "||setweight(to_tsvector('simple',coalesce(CAST(? AS text),'')),'C'))",
            [
                $row['topic'], $row['canonical_topic'], $row['aliases'], $retrievalPhrases,
                $nullable($row['topic_desc']), $nullable($row['knowledge_class']),
                $row['topic_desc_basic'], $nullable($row['knowledge_class_basic']),
                $row['tags'], $row['category'], 'factory', $catalogId, $catalogVersion,
                $row['content_hash'], $rowSha256,
                $row['topic'], $row['aliases'], $nullable($row['topic_desc']), $row['topic_desc_basic'],
            ]
        );
    }

    /** @param list<mixed> $parameters */
    private function run(string $sql, array $parameters): bool
    {
        try {
            $this->connection()->executeStatement($sql, $parameters);

            return true;
        } catch (DbalException|DriverException) {
            return false;
        }
    }

    /** Only effective factory metadata. The manager rechecks positive classes and quest policy. */
    public function mapCandidates(int $after = 0): array
    {
        return $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT entry_id, split_part(topic, ',', 1) AS topic, canonical_topic, category, knowledge_class_basic
              FROM synth.worldknowledge_effective
             WHERE source_kind = 'factory' AND is_active AND entry_id > ?
               AND category IN ('concept','creature','culture','faction','flora','food_drink','history',
                                'item','location','medicine','organization','robot','technology')
               AND octet_length(topic) BETWEEN 1 AND 256 AND octet_length(canonical_topic) BETWEEN 1 AND 128
               AND octet_length(knowledge_class_basic) <= 256
               AND knowledge_class_basic ~ '(^|,)[ ]*prewar[ ]*(,|$)'
               AND knowledge_class_basic NOT LIKE '%!%' AND topic_desc_basic ~ '[^[:space:]]'
             ORDER BY entry_id LIMIT 257
            SQL, [$after]);
    }
}

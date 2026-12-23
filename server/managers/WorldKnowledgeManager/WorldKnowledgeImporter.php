<?php

// Reads and validates World Knowledge catalog packages, authored addition exports, and legacy review files.
// Reads shipped Fallout 4 CSV/manifest/subjects files dynamically so catalog data updates flow automatically.

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Synth\Core\Entities\System\WorldKnowledgeCatalogState;
use Synth\Core\Entities\System\WorldKnowledgeCustom;

require_once __DIR__ . '/Native/worldknowledge_catalog.php';

final class WorldKnowledgeImporter
{
    public const PACKAGE_FORMAT = 'synth-worldknowledge-catalog';
    public const CUSTOM_FORMAT = 'synth-worldknowledge-custom';
    public const REVIEW_FORMAT = 'synth-worldknowledge-legacy-review';
    private const FORMAT_VERSION = 1;

    private const SUBJECTS_CSV = 'fallout_worldknowledge_subjects.csv';

    // Package row fields covered by row_sha256 in deterministic order.
    public const PACKAGE_ROW_FIELDS = [
        'topic', 'aliases', 'retrieval_phrases', 'topic_desc', 'knowledge_class',
        'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category',
    ];

    private const PACKAGE_COLUMNS = [
        'aliases' => 'aliases',
        'retrieval_phrases' => 'retrieval_phrases',
        'topic_desc_basic' => 'basic_text',
        'knowledge_class_basic' => 'basic_tags',
        'topic_desc' => 'advanced_text',
        'knowledge_class' => 'advanced_tags',
        'tags' => 'keywords',
        'category' => 'category',
    ];

    private const LEGACY_LEVELS = [
        WorldKnowledgeValues::LEVEL_BASIC => ['text' => 'topic_desc_basic', 'tags' => 'knowledge_class_basic'],
        WorldKnowledgeValues::LEVEL_ADVANCED => ['text' => 'topic_desc', 'tags' => 'knowledge_class'],
    ];

    private const MAX_MANIFEST_BYTES = 1048576;
    private const MAX_ARTICLES_BYTES = 33554432;
    private const MAX_CUSTOM_BYTES = 16777216;
    private const MAX_LEGACY_BYTES = 67108864;
    private const MAX_LEGACY_ROWS = 20000;
    private const MAX_SUBJECTS_BYTES = 8388608;
    private const MAX_SUBJECTS = 50000;
    private const SUBJECT_FIELDS = ['plugin', 'formid', 'topic'];
    private const PLUGIN_PATTERN = '/^[^\x00-\x1f\/\\\\:*?"<>|]{1,250}\.(esm|esp|esl)$/D';
    private const FORMID_PATTERN = '/^[0-9A-Fa-f]{8}$/D';
    private const MAX_READER_TAGS_BYTES = 8388608;
    private const MAX_READER_TOPICS = 50000;

    private const SHA256_PATTERN = '/^[a-f0-9]{64}$/D';
    private const VERSION_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,100}$/D';

    /** Computes the deterministic row_sha256 over the nine canonical package fields. */
    public static function rowSha256(array $fields): string
    {
        $ordered = [];
        foreach (self::PACKAGE_ROW_FIELDS as $field) {
            $ordered[$field] = (string) ($fields[$field] ?? '');
        }

        return hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Reads the bundled Fallout 4 primary catalog and subjects supplement dynamically from server/data/.
     *
     * @return array{primary: array<string, mixed>, supplements: array<string, array<string, mixed>>}
     */
    public static function loadBundled(?string $rootPath = null): array
    {
        $root = $rootPath ?? dirname(__DIR__, 2);
        $catalog = \synthWorldKnowledgeLoadFactoryCatalog($root);
        $manifest = $catalog['manifest'];
        $manifestPath = rtrim($root, '/\\') . '/data/fallout_worldknowledge_manifest.json';
        $manifestRaw = self::readFile($manifestPath, self::MAX_MANIFEST_BYTES);

        $rows = [];
        foreach ($catalog['rows'] as $rawRow) {
            $topic = WorldKnowledgeValues::canonicalTopic((string) ($rawRow['canonical_topic'] ?? $rawRow['topic'] ?? ''));
            if ($topic === null) {
                throw new InvalidArgumentException("Bundled catalog contains an invalid topic: '" . ($rawRow['topic'] ?? '') . "'.");
            }
            $ordered = [
                'topic' => $topic,
                'aliases' => (string) ($rawRow['aliases'] ?? ''),
                'retrieval_phrases' => (string) ($rawRow['retrieval_phrases'] ?? ''),
                'topic_desc' => (string) ($rawRow['topic_desc'] ?? ''),
                'knowledge_class' => (string) ($rawRow['knowledge_class'] ?? ''),
                'topic_desc_basic' => (string) ($rawRow['topic_desc_basic'] ?? ''),
                'knowledge_class_basic' => (string) ($rawRow['knowledge_class_basic'] ?? ''),
                'tags' => (string) ($rawRow['tags'] ?? ''),
                'category' => (string) ($rawRow['category'] ?? ''),
            ];
            $rows[$topic] = [
                'topic' => $topic,
                'aliases' => $ordered['aliases'],
                'retrieval_phrases' => $ordered['retrieval_phrases'],
                'basic_text' => $ordered['topic_desc_basic'],
                'basic_tags' => $ordered['knowledge_class_basic'],
                'advanced_text' => $ordered['topic_desc'],
                'advanced_tags' => $ordered['knowledge_class'],
                'keywords' => $ordered['tags'],
                'category' => $ordered['category'],
                'row_sha256' => self::rowSha256($ordered),
            ];
        }
        ksort($rows, SORT_STRING);

        $primary = [
            'catalog_id' => trim((string) $manifest['catalog_id']),
            'catalog_version' => trim((string) $manifest['catalog_version']),
            'display_name' => trim((string) $manifest['display_name']),
            'manifest' => $manifest,
            'articles_sha256' => (string) $catalog['checksum_sha256'],
            'manifest_sha256' => hash('sha256', $manifestRaw),
            'row_count' => count($rows),
            'rows' => array_values($rows),
            'subjects' => [],
            'reader_tags' => [],
        ];

        $supplements = [];
        $subjectsPath = rtrim($root, '/\\') . '/data/' . self::SUBJECTS_CSV;
        if (is_file($subjectsPath)) {
            $parsedSubjects = self::loadSubjectsCsv($subjectsPath, $primary['catalog_version'], $rows);
            $supplements['subjects'] = $parsedSubjects;
        }

        return ['primary' => $primary, 'supplements' => $supplements];
    }

    /**
     * Reads and validates a subjects CSV (plugin,formid,topic,reader_tags) into a supplement package payload.
     *
     * @param array<string, array<string, string>>|null $knownTopics Optional map of known topics.
     * @return array<string, mixed>
     */
    public static function loadSubjectsCsv(string $csvPath, string $catalogVersion, ?array $knownTopics = null): array
    {
        $raw = self::readFile($csvPath, self::MAX_SUBJECTS_BYTES);
        $sha = hash('sha256', $raw);
        $handle = fopen($csvPath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException("Unable to open subjects CSV: {$csvPath}");
        }
        $subjects = [];
        $readerTagsByTopic = [];
        $csvRows = 0;
        try {
            $header = fgetcsv($handle, 0, ',', '"', '\\');
            if ($header !== ['plugin', 'formid', 'topic', 'reader_tags']) {
                throw new InvalidArgumentException('Subjects CSV header must be plugin,formid,topic,reader_tags.');
            }
            while (($cells = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if ($cells === [null] || count($cells) !== 4) {
                    continue;
                }
                $plugin = strtolower(trim((string) $cells[0]));
                $formid = strtoupper(trim((string) $cells[1]));
                $topic = WorldKnowledgeValues::canonicalTopic((string) $cells[2]);
                if (preg_match(self::PLUGIN_PATTERN, $plugin) !== 1
                    || preg_match(self::FORMID_PATTERN, $formid) !== 1
                    || $topic === null) {
                    continue;
                }
                if ($knownTopics !== null && !isset($knownTopics[$topic])) {
                    throw new InvalidArgumentException("Subjects CSV references unknown topic '{$topic}'.");
                }
                $csvRows++;
                $key = $plugin . '|' . $formid;
                $tags = array_values(array_filter(
                    WorldKnowledgeValues::parseTags((string) $cells[3]),
                    static fn (string $tag): bool => $tag[0] !== '!'
                        && !in_array($tag, [WorldKnowledgeValues::TAG_COMMON, WorldKnowledgeRules::TAG_ESOTERIC], true)
                ));
                if (!isset($subjects[$key])) {
                    $subjects[$key] = ['plugin' => $plugin, 'formid' => $formid, 'topic' => $topic];
                }
                if ($tags !== []) {
                    $merged = array_values(array_unique(array_merge($readerTagsByTopic[$topic] ?? [], $tags)));
                    $readerTagsByTopic[$topic] = $merged;
                }
            }
        } finally {
            fclose($handle);
        }

        ksort($subjects, SORT_STRING);
        $readerTags = [];
        foreach ($readerTagsByTopic as $topic => $tags) {
            $readerTags[$topic] = implode(', ', $tags);
        }
        ksort($readerTags, SORT_STRING);

        return [
            'catalog_id' => 'fallout-4-subjects',
            'catalog_version' => 'subjects-' . $catalogVersion,
            'articles_sha256' => $sha,
            'manifest_sha256' => $sha,
            'row_count' => 0,
            'csv_row_count' => $csvRows,
            'rows' => [],
            'subjects' => array_values($subjects),
            'reader_tags' => $readerTags,
        ];
    }

    /**
     * Reads and validates a standalone JSON catalog package directory (manifest.json + articles.json + optional subjects/reader_tags).
     *
     * @return array<string, mixed>
     */
    public static function loadPackage(string $directory): array
    {
        $manifestRaw = self::readFile($directory . '/manifest.json', self::MAX_MANIFEST_BYTES);
        $manifest = self::decodeObject($manifestRaw, 'manifest.json');
        if (($manifest['format'] ?? null) !== self::PACKAGE_FORMAT || ($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException('manifest.json is not a ' . self::PACKAGE_FORMAT . ' version ' . self::FORMAT_VERSION . ' manifest.');
        }
        $version = $manifest['catalog_version'] ?? null;
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException('manifest.json has no valid catalog_version.');
        }
        if (($manifest['articles_file'] ?? null) !== 'articles.json'
            || !is_string($manifest['articles_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['articles_sha256']) !== 1
            || !is_int($manifest['articles_bytes'] ?? null) || !is_int($manifest['row_count'] ?? null)
            || ($manifest['row_fields'] ?? null) !== self::PACKAGE_ROW_FIELDS) {
            throw new InvalidArgumentException('manifest.json does not describe articles.json with its size, checksum, row count and row fields.');
        }

        $articlesRaw = self::readFile($directory . '/articles.json', self::MAX_ARTICLES_BYTES);
        $articlesSha256 = hash('sha256', $articlesRaw);
        if (strlen($articlesRaw) !== $manifest['articles_bytes'] || !hash_equals($manifest['articles_sha256'], $articlesSha256)) {
            throw new InvalidArgumentException('articles.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $articles = json_decode($articlesRaw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('articles.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($articles) || !array_is_list($articles) || count($articles) !== $manifest['row_count']) {
            throw new InvalidArgumentException('articles.json does not hold the ' . $manifest['row_count'] . ' rows manifest.json gives.');
        }

        $rows = [];
        foreach ($articles as $index => $article) {
            $row = self::packageRow($article, $index);
            if (isset($rows[$row['topic']])) {
                throw new InvalidArgumentException("articles.json row {$index} repeats topic '{$row['topic']}'.");
            }
            $rows[$row['topic']] = $row;
        }
        ksort($rows, SORT_STRING);

        return [
            'catalog_id' => is_string($manifest['catalog_id'] ?? null) ? $manifest['catalog_id'] : 'fallout-4-starter-official',
            'catalog_version' => $version,
            'articles_sha256' => $articlesSha256,
            'manifest_sha256' => hash('sha256', $manifestRaw),
            'row_count' => count($rows),
            'rows' => array_values($rows),
            'subjects' => self::loadSubjectsJson($directory, $manifest),
            'reader_tags' => self::loadReaderTagsJson($directory, $manifest),
        ];
    }

    /**
     * Imports either a package directory or the bundled catalog (when $directory is null).
     *
     * @return array<string, mixed>
     */
    public static function importCatalog(?string $directory, bool $dryRun, DateTimeImmutable $now, ?string $supplement = null, ?object $db = null): array
    {
        if ($directory === null) {
            $bundled = self::loadBundled();
            $package = $supplement === null ? $bundled['primary'] : ($bundled['supplements'][$supplement] ?? throw new InvalidArgumentException("Unknown bundled supplement '{$supplement}'."));
        } else {
            $package = self::loadPackage($directory);
        }
        if ($dryRun) {
            return ['dry_run' => true, ...WorldKnowledgeCatalogState::planImport($package, $supplement, $db)];
        }

        return ['dry_run' => false, ...WorldKnowledgeCatalogState::importCatalog($package, $now, $supplement, $db)];
    }

    /** Returns every authored addition as an export document that importCustom() reads back unchanged. */
    public static function exportCustom(DateTimeImmutable $now, ?object $db = null): array
    {
        $export = WorldKnowledgeCustom::exportAll($db);

        return [
            'format' => self::CUSTOM_FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => $now->format(DATE_ATOM),
            'catalog_version' => $export['catalog_version'],
            'rows' => $export['rows'],
        ];
    }

    /** Imports an export document of authored additions: all rows or none. */
    public static function importCustom(string $json, DateTimeImmutable $now, bool $dryRun = false, ?object $db = null): array
    {
        if (strlen($json) > self::MAX_CUSTOM_BYTES) {
            throw new InvalidArgumentException('The additions file is larger than ' . self::MAX_CUSTOM_BYTES . ' bytes.');
        }
        $document = self::decodeObject($json, 'The additions file');
        if (($document['format'] ?? null) !== self::CUSTOM_FORMAT || ($document['format_version'] ?? null) !== self::FORMAT_VERSION
            || !is_array($document['rows'] ?? null) || !array_is_list($document['rows'])) {
            throw new InvalidArgumentException('The additions file is not a ' . self::CUSTOM_FORMAT . ' version ' . self::FORMAT_VERSION . ' document with a rows list.');
        }

        return WorldKnowledgeCustom::importRows($document['rows'], $now, $dryRun, $db);
    }

    /**
     * Sorts edits from an older installation into additions to import and rows a person must review.
     *
     * @param string|null $packageDirectory Optional package directory; null uses the bundled Fallout 4 catalog.
     * @return array{summary: array<string, int>, import: array<string, mixed>, review: array<string, mixed>}
     */
    public static function reviewLegacy(string $json, ?string $packageDirectory, DateTimeImmutable $now): array
    {
        if (strlen($json) > self::MAX_LEGACY_BYTES) {
            throw new InvalidArgumentException('The legacy file is larger than ' . self::MAX_LEGACY_BYTES . ' bytes.');
        }
        try {
            $legacy = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The legacy file is not valid JSON: ' . $exception->getMessage());
        }
        $legacyRows = is_array($legacy) && !array_is_list($legacy) ? ($legacy['rows'] ?? null) : $legacy;
        if (!is_array($legacyRows) || !array_is_list($legacyRows) || count($legacyRows) > self::MAX_LEGACY_ROWS) {
            throw new InvalidArgumentException('The legacy file must be a list of at most ' . self::MAX_LEGACY_ROWS . ' rows.');
        }

        $package = match (true) {
            $packageDirectory === null => self::loadBundled()['primary'],
            is_file(rtrim($packageDirectory, '/\\') . '/manifest.json') => self::loadPackage($packageDirectory),
            default => self::loadBundled($packageDirectory)['primary'],
        };
        $factory = array_column($package['rows'], null, 'topic');
        $topicCounts = array_count_values(array_filter(array_map(self::legacyTopic(...), $legacyRows), 'is_string'));
        $duplicates = array_filter($topicCounts, static fn (int $count): bool => $count > 1);
        $imports = [];
        $reviews = [];
        $unchanged = 0;

        foreach ($legacyRows as $index => $legacyRow) {
            $topic = self::legacyTopic($legacyRow);
            $outcome = $topic !== null && isset($duplicates[$topic])
                ? ['topic' => $topic, 'legacy' => $legacyRow, 'factory_row_sha256' => $factory[$topic]['row_sha256'] ?? null, 'reasons' => ['duplicate_topic']]
                : self::sortLegacyRow($legacyRow, $index, $factory, $package['catalog_version']);
            if ($outcome === null) {
                $unchanged++;
            } elseif (isset($outcome['reasons'])) {
                $reviews[] = $outcome;
            } else {
                $imports[] = $outcome;
            }
        }

        return [
            'summary' => [
                'legacy_rows' => count($legacyRows),
                'unchanged' => $unchanged,
                'additions' => count($imports),
                'review' => count($reviews),
                'duplicate_topics' => count($duplicates),
            ],
            'import' => [
                'format' => self::CUSTOM_FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'exported_at' => $now->format(DATE_ATOM),
                'catalog_version' => $package['catalog_version'],
                'rows' => $imports,
            ],
            'review' => [
                'format' => self::REVIEW_FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'created_at' => $now->format(DATE_ATOM),
                'catalog_version' => $package['catalog_version'],
                'rows' => $reviews,
            ],
        ];
    }

    /** @return array<string, string> */
    private static function packageRow(mixed $article, int $index): array
    {
        if (!is_array($article) || array_is_list($article)) {
            throw new InvalidArgumentException("articles.json row {$index} is not an object.");
        }
        $ordered = [];
        foreach (self::PACKAGE_ROW_FIELDS as $field) {
            if (!is_string($article[$field] ?? null) || !mb_check_encoding($article[$field], 'UTF-8')) {
                throw new InvalidArgumentException("articles.json row {$index} has no text '{$field}'.");
            }
            $ordered[$field] = $article[$field];
        }
        $checksum = self::rowSha256($ordered);
        if (!is_string($article['row_sha256'] ?? null) || !hash_equals($checksum, $article['row_sha256'])) {
            throw new InvalidArgumentException("articles.json row {$index} ('{$ordered['topic']}') does not match its row_sha256.");
        }
        $topic = WorldKnowledgeValues::canonicalTopic($ordered['topic']);
        if ($topic === null || (trim($ordered['topic_desc']) === '' && trim($ordered['topic_desc_basic']) === '')) {
            throw new InvalidArgumentException("articles.json row {$index} has an invalid topic or no text.");
        }
        foreach (['knowledge_class', 'knowledge_class_basic'] as $field) {
            if (count(WorldKnowledgeValues::parseTags($ordered[$field])) !== count(array_filter(array_map('trim', explode(',', $ordered[$field])), 'strlen'))) {
                throw new InvalidArgumentException("articles.json row {$index} ('{$topic}') has an unreadable tag in {$field}.");
            }
        }
        $row = ['topic' => $topic];
        foreach (self::PACKAGE_COLUMNS as $field => $column) {
            $row[$column] = $ordered[$field];
        }
        $row['row_sha256'] = $checksum;

        return $row;
    }

    /** @param array<string, mixed> $manifest @return list<array{plugin: string, formid: string, topic: string}> */
    private static function loadSubjectsJson(string $directory, array $manifest): array
    {
        if (!array_key_exists('subjects_file', $manifest)) {
            return [];
        }
        if ($manifest['subjects_file'] !== 'subjects.json'
            || !is_string($manifest['subjects_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['subjects_sha256']) !== 1
            || !is_int($manifest['subjects_bytes'] ?? null) || !is_int($manifest['subject_count'] ?? null)
            || $manifest['subject_count'] < 0 || $manifest['subject_count'] > self::MAX_SUBJECTS) {
            throw new InvalidArgumentException('manifest.json does not describe subjects.json with its size, checksum and subject count.');
        }
        $raw = self::readFile($directory . '/subjects.json', self::MAX_SUBJECTS_BYTES);
        if (strlen($raw) !== $manifest['subjects_bytes'] || !hash_equals($manifest['subjects_sha256'], hash('sha256', $raw))) {
            throw new InvalidArgumentException('subjects.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $entries = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('subjects.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($entries) || !array_is_list($entries) || count($entries) !== $manifest['subject_count']) {
            throw new InvalidArgumentException('subjects.json does not hold the ' . $manifest['subject_count'] . ' subjects manifest.json gives.');
        }
        $subjects = [];
        foreach ($entries as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry) || array_keys($entry) !== self::SUBJECT_FIELDS) {
                throw new InvalidArgumentException("subjects.json entry {$index} is not an object of plugin, formid and topic.");
            }
            $plugin = is_string($entry['plugin']) ? strtolower(trim($entry['plugin'])) : '';
            $formid = is_string($entry['formid']) ? strtoupper($entry['formid']) : '';
            $topic = is_string($entry['topic']) ? WorldKnowledgeValues::canonicalTopic($entry['topic']) : null;
            if (preg_match(self::PLUGIN_PATTERN, $plugin) !== 1 || preg_match(self::FORMID_PATTERN, $formid) !== 1 || $topic === null) {
                throw new InvalidArgumentException("subjects.json entry {$index} has an invalid plugin, formid or topic.");
            }
            $key = $plugin . '|' . $formid;
            if (isset($subjects[$key])) {
                throw new InvalidArgumentException("subjects.json entry {$index} repeats {$plugin} {$formid}; a base record has one article.");
            }
            $subjects[$key] = ['plugin' => $plugin, 'formid' => $formid, 'topic' => $topic];
        }
        ksort($subjects, SORT_STRING);

        return array_values($subjects);
    }

    /** @param array<string, mixed> $manifest @return array<string, string> */
    private static function loadReaderTagsJson(string $directory, array $manifest): array
    {
        if (!array_key_exists('reader_tags_file', $manifest)) {
            return [];
        }
        if ($manifest['reader_tags_file'] !== 'reader_tags.json'
            || !is_string($manifest['reader_tags_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['reader_tags_sha256']) !== 1
            || !is_int($manifest['reader_tags_bytes'] ?? null) || !is_int($manifest['reader_topic_count'] ?? null)
            || $manifest['reader_topic_count'] < 0 || $manifest['reader_topic_count'] > self::MAX_READER_TOPICS) {
            throw new InvalidArgumentException('manifest.json does not describe reader_tags.json with its size, checksum and topic count.');
        }
        $raw = self::readFile($directory . '/reader_tags.json', self::MAX_READER_TAGS_BYTES);
        if (strlen($raw) !== $manifest['reader_tags_bytes'] || !hash_equals($manifest['reader_tags_sha256'], hash('sha256', $raw))) {
            throw new InvalidArgumentException('reader_tags.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $entries = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('reader_tags.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($entries) || ($entries !== [] && array_is_list($entries)) || count($entries) !== $manifest['reader_topic_count']) {
            throw new InvalidArgumentException('reader_tags.json is not an object of the ' . $manifest['reader_topic_count'] . ' topics manifest.json gives.');
        }
        $readerTags = [];
        foreach ($entries as $rawTopic => $tags) {
            $topic = WorldKnowledgeValues::canonicalTopic((string) $rawTopic);
            if ($topic === null || isset($readerTags[$topic]) || !is_array($tags) || !array_is_list($tags) || count($tags) > WorldKnowledgeValues::MAX_TAGS) {
                throw new InvalidArgumentException("reader_tags.json has an invalid, repeated or oversized entry for '{$rawTopic}'.");
            }
            foreach ($tags as $tag) {
                if (!is_string($tag) || WorldKnowledgeValues::parseTags($tag) !== [$tag] || $tag[0] === '!'
                    || in_array($tag, [WorldKnowledgeValues::TAG_COMMON, WorldKnowledgeRules::TAG_ESOTERIC], true)) {
                    throw new InvalidArgumentException("reader_tags.json gives '{$rawTopic}' a tag that is not a plain knowledge tag.");
                }
            }
            $readerTags[$topic] = implode(', ', array_values(array_unique($tags)));
        }
        ksort($readerTags, SORT_STRING);

        return $readerTags;
    }

    /** @param array<string, array<string, string>> $factory @return array<string, mixed>|null */
    private static function sortLegacyRow(mixed $legacyRow, int $index, array $factory, string $catalogVersion): ?array
    {
        if (!is_array($legacyRow) || array_is_list($legacyRow)) {
            return ['topic' => null, 'reasons' => ['not_an_object'], 'legacy' => $legacyRow, 'factory_row_sha256' => null];
        }
        $topic = self::legacyTopic($legacyRow);
        $article = $topic === null ? null : ($factory[$topic] ?? null);
        $review = ['topic' => $topic, 'legacy' => $legacyRow, 'factory_row_sha256' => $article['row_sha256'] ?? null];
        if ($topic === null) {
            return $review + ['reasons' => ['invalid_topic']];
        }
        if ($article === null) {
            return $review + ['reasons' => ['not_in_catalog']];
        }

        $reasons = [];
        $additions = [];
        foreach (self::LEGACY_LEVELS as $level => $fields) {
            $oldText = $legacyRow[$fields['text']] ?? null;
            if (is_string($oldText)) {
                $factoryText = trim($article[$level . '_text']);
                $oldText = trim($oldText);
                if ($oldText !== $factoryText) {
                    if ($factoryText === '' || !str_starts_with($oldText, $factoryText) || trim(substr($oldText, strlen($factoryText))) === '') {
                        $reasons[] = "text_rewritten_{$level}";
                    } else {
                        $additions[$level . '_text'] = trim(substr($oldText, strlen($factoryText)));
                    }
                }
            } elseif ($oldText !== null) {
                $reasons[] = "text_not_text_{$level}";
            }

            $oldTags = $legacyRow[$fields['tags']] ?? null;
            if (is_string($oldTags)) {
                $old = WorldKnowledgeValues::parseTags($oldTags);
                $supplied = WorldKnowledgeValues::parseTags($article[$level . '_tags']);
                if (array_diff($supplied, $old) !== []) {
                    $reasons[] = "tags_removed_{$level}";
                }
                $extra = array_values(array_diff($old, $supplied));
                if ($extra !== []) {
                    $additions[$level . '_tags'] = implode(', ', $extra);
                }
            } elseif ($oldTags !== null) {
                $reasons[] = "tags_not_text_{$level}";
            }
        }

        if ($reasons === [] && $additions === []) {
            return null;
        }
        $row = [
            'topic' => $topic,
            'kind' => WorldKnowledgeCustom::KIND_ADDITION,
            'source' => WorldKnowledgeCustom::SOURCE_LEGACY,
            'basic_text' => $additions['basic_text'] ?? null,
            'basic_tags' => $additions['basic_tags'] ?? null,
            'advanced_text' => $additions['advanced_text'] ?? null,
            'advanced_tags' => $additions['advanced_tags'] ?? null,
            'provenance' => [
                'origin' => 'legacy_review',
                'legacy_row_index' => $index,
                'legacy_fields' => array_diff_key($legacyRow, array_flip(['topic', 'topic_desc', 'topic_desc_basic', 'knowledge_class', 'knowledge_class_basic'])),
                'factory_row_sha256' => $article['row_sha256'],
                'catalog_version' => $catalogVersion,
            ],
            'created_at' => null,
            'updated_at' => null,
        ];
        if ($reasons === []) {
            $reasons = self::invalidAdditionReasons($row);
        }

        return $reasons === [] ? $row : $review + ['reasons' => $reasons];
    }

    private static function legacyTopic(mixed $legacyRow): ?string
    {
        if (!is_array($legacyRow) || array_is_list($legacyRow) || !is_string($legacyRow['topic'] ?? null)) {
            return null;
        }

        return WorldKnowledgeValues::canonicalTopic($legacyRow['topic']);
    }

    /** @param array<string, mixed> $row @return list<string> */
    private static function invalidAdditionReasons(array $row): array
    {
        $reasons = [];
        foreach (WorldKnowledgeCustom::AUTHORED_FIELDS as $column => $level) {
            try {
                if (str_ends_with($column, '_tags')) {
                    WorldKnowledgeValues::validateTags($row[$column], $column, $level);
                } else {
                    WorldKnowledgeValues::validateText($row[$column], $column);
                }
            } catch (InvalidArgumentException $exception) {
                $reasons[] = 'invalid_addition: ' . $exception->getMessage();
            }
        }
        if (strlen(json_encode($row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 16384) {
            $reasons[] = 'provenance_too_large';
        }

        return $reasons;
    }

    private static function readFile(string $path, int $maxBytes): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > $maxBytes) {
            throw new InvalidArgumentException("{$path} is missing, unreadable or larger than {$maxBytes} bytes.");
        }
        $content = file_get_contents($path);

        return $content === false ? throw new InvalidArgumentException("{$path} cannot be read.") : $content;
    }

    /** @return array<string, mixed> */
    private static function decodeObject(string $json, string $what): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("{$what} is not valid JSON: " . $exception->getMessage());
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("{$what} must be a JSON object.");
        }

        return $decoded;
    }
}

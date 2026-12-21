<?php

// Person articles and the NPCs they describe: the own-article guard and the reader tags of bound NPCs.
// Reads DB-backed core_worldknowledge_subject + core_worldknowledge_reader_tags when connected and populated,
// falling back cleanly to data/fallout_worldknowledge_subjects.csv when offline or unseeded.

declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use DateTimeImmutable;
use DateTimeZone;
use Synth\Core\DbManager\Dao\WorldKnowledgeReaderTagsDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeSubjectDao;
use Throwable;

final class PersonSubjects
{
    private const FILE = 'fallout_worldknowledge_subjects.csv';

    /** @var array<string, list<array{topic: string, tags: list<string>}>>|null */
    private static ?array $csvBindings = null;

    /** @var array<string, list<array{topic: string, tags: list<string>}>>|null */
    private static ?array $dbBindings = null;

    private static ?object $dbBindingSource = null;

    /** Clears cached DB and CSV bindings (used after catalog sync and in tests). */
    public static function resetCache(): void
    {
        self::$csvBindings = null;
        self::$dbBindings = null;
        self::$dbBindingSource = null;
    }

    /**
     * Synchronizes subject bindings and reader tags from data/fallout_worldknowledge_subjects.csv into
     * public.core_worldknowledge_subject and public.core_worldknowledge_reader_tags.
     *
     * @return array{csv_rows: int, subject_bindings: int, reader_tag_topics: int, subjects: array{inserted: int, updated: int, unchanged: int}, reader_tags: array{inserted: int, updated: int, unchanged: int}, sha256: string, catalog_version: string}
     */
    public static function syncFromCsv(object $db, ?string $rootPath = null, ?string $catalogVersion = null): array
    {
        $root = $rootPath ?? dirname(__DIR__, 2);
        $csvPath = rtrim($root, '/\\') . '/data/' . self::FILE;
        $version = $catalogVersion !== null && trim($catalogVersion) !== ''
            ? trim($catalogVersion)
            : 'subjects-csv';
        $package = WorldKnowledgeImporter::loadSubjectsCsv($csvPath, $version);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $subjectDao = WorldKnowledgeSubjectDao::current($db);
        $readerTagsDao = WorldKnowledgeReaderTagsDao::current($db);
        $subjectCounts = $subjectDao->saveRows($package['subjects'], $subjectDao->topicsByKey(), $package['catalog_version'], $now);
        $readerTagCounts = $readerTagsDao->saveReaderTags($package['reader_tags'], $readerTagsDao->readerTagsByTopic(), $package['catalog_version'], $now);

        self::resetCache();

        return [
            'csv_rows' => (int) ($package['csv_row_count'] ?? count($package['subjects'])),
            'subject_bindings' => count($package['subjects']),
            'reader_tag_topics' => count($package['reader_tags']),
            'subjects' => $subjectCounts,
            'reader_tags' => $readerTagCounts,
            'sha256' => (string) $package['articles_sha256'],
            'catalog_version' => (string) $package['catalog_version'],
        ];
    }

    /**
     * Whether $row is the speaking NPC's own article. $npc is the request's NPC row (native callers); null reads the
     * legacy request globals, as the other access checks do.
     */
    public static function isOwnArticle(array $row, ?array $npc, ?object $db = null): bool
    {
        $name = $npc === null ? strval(\Synth\Bootstrap::config('SYNTH_NAME') ?? '') : strval($npc['npc_name'] ?? '');
        $npc = $npc ?? (\Synth\Bootstrap::config('SYNTH_CORE_CURRENT_NPC_DATA') ?? null);
        $topic = GameplayKnowledge::tag(strval($row['canonical_topic'] ?? $row['topic'] ?? ''));
        if ($topic === '') {
            return false;
        }
        if (strtolower(trim(strval($row['category'] ?? ''))) === 'person' && GameplayKnowledge::tag($name) === $topic) {
            return true;
        }
        foreach (self::boundTo(is_array($npc) ? $npc : null, $db) as $binding) {
            if ($binding['topic'] === $topic) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reader tags of the person articles bound to the NPC's base record; empty without a binding.
     *
     * @return list<string>
     */
    public static function readerTags(array $npc, ?object $db = null): array
    {
        $tags = [];
        foreach (self::boundTo($npc, $db) as $binding) {
            array_push($tags, ...$binding['tags']);
        }

        return array_values(array_unique($tags));
    }

    /**
     * Bindings of the NPC's captured base record (extended_data base_origin_plugin and baseid).
     *
     * @return list<array{topic: string, tags: list<string>}>
     */
    private static function boundTo(?array $npc, ?object $db = null): array
    {
        $captured = $npc['extended_data'] ?? [];
        if (is_string($captured)) {
            $captured = json_decode($captured, true);
        }
        if (!is_array($captured) || !is_string($captured['base_origin_plugin'] ?? null) || !is_string($captured['baseid'] ?? null)
            || preg_match('/^(?:0x)?[0-9a-f]{2}([0-9a-f]{6})$/i', trim($captured['baseid']), $match) !== 1) {
            return [];
        }

        $key = strtolower(trim($captured['base_origin_plugin'])) . '|' . strtoupper($match[1]);

        return self::bindings($db)[$key] ?? [];
    }

    /** @return array<string, list<array{topic: string, tags: list<string>}>> */
    private static function bindings(?object $db = null): array
    {
        $connection = $db ?? (is_object(\Synth\Bootstrap::db() ?? null) ? \Synth\Bootstrap::db() : null);
        if (is_object($connection)) {
            if (self::$dbBindings !== null && self::$dbBindingSource === $connection) {
                return self::$dbBindings;
            }
            $loaded = self::loadFromDatabase($connection);
            if ($loaded !== null && $loaded !== []) {
                self::$dbBindings = $loaded;
                self::$dbBindingSource = $connection;

                return self::$dbBindings;
            }
        }

        return self::loadFromCsv();
    }

    /** @return array<string, list<array{topic: string, tags: list<string>}>>|null */
    private static function loadFromDatabase(object $db): ?array
    {
        try {
            $raw = WorldKnowledgeSubjectDao::current($db)->allWithReaderTags();
            if ($raw === []) {
                return null;
            }
            $parsed = [];
            foreach ($raw as $key => $entries) {
                foreach ($entries as $entry) {
                    $topic = GameplayKnowledge::tag((string) $entry['topic']);
                    if ($topic === '') {
                        continue;
                    }
                    $tags = array_values(array_filter(array_map(
                        static fn (string $tag): string => function_exists('synthWorldKnowledgeNormalizeAccessTag')
                            ? \synthWorldKnowledgeNormalizeAccessTag($tag)
                            : strtolower(trim($tag)),
                        explode(',', (string) $entry['tags'])
                    )));
                    $parsed[$key][] = ['topic' => $topic, 'tags' => $tags];
                }
            }

            return $parsed;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, list<array{topic: string, tags: list<string>}>> */
    private static function loadFromCsv(): array
    {
        if (self::$csvBindings !== null) {
            return self::$csvBindings;
        }
        self::$csvBindings = [];
        $handle = @fopen(dirname(__DIR__, 2) . '/data/' . self::FILE, 'rb');
        if ($handle === false) {
            return self::$csvBindings;
        }
        try {
            if (fgetcsv($handle, 0, ',', '"', '\\') !== ['plugin', 'formid', 'topic', 'reader_tags']) {
                return self::$csvBindings;
            }
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if (count($row) !== 4 || preg_match('/^[0-9A-F]{2}([0-9A-F]{6})$/', strval($row[1]), $match) !== 1) {
                    continue;
                }
                $topic = GameplayKnowledge::tag(strval($row[2]));
                if ($topic === '') {
                    continue;
                }
                $tags = array_values(array_filter(array_map(
                    static fn (string $tag): string => function_exists('synthWorldKnowledgeNormalizeAccessTag')
                        ? \synthWorldKnowledgeNormalizeAccessTag($tag)
                        : strtolower(trim($tag)),
                    explode(',', strval($row[3]))
                )));
                self::$csvBindings[strtolower(trim(strval($row[0]))) . '|' . $match[1]][] = ['topic' => $topic, 'tags' => $tags];
            }
        } finally {
            fclose($handle);
        }

        return self::$csvBindings;
    }
}

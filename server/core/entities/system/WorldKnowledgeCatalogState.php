<?php

// Application-facing operations for the World Knowledge catalog import state (public.core_worldknowledge_catalog_state):
// status reporting, dry-run planning, collision-safe atomic import, and supplement tracking.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use DateTimeImmutable;
use DomainException;
use RuntimeException;
use Synth\Core\DbManager\Dao\WorldknowledgeArticleDao;
use Synth\Core\DbManager\Dao\WorldknowledgeCatalogDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCatalogStateDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeCustomDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeReaderTagsDao;
use Synth\Core\DbManager\Dao\WorldKnowledgeSubjectDao;
use Synth\Core\Entities\Base\AbstractWorldknowledgeCatalogState;
use Synth\Managers\WorldKnowledgeManager\PersonSubjects;

class WorldKnowledgeCatalogState extends AbstractWorldknowledgeCatalogState
{
    use CopiesMappedEntity;

    public const NOT_IMPORTED = 'worldknowledge_catalog_not_imported';
    public const COLLISION = 'worldknowledge_custom_only_collision';
    public const SUBJECT_UNKNOWN_TOPIC = 'worldknowledge_subject_unknown_topic';
    public const OWNED = 'worldknowledge_package_topic_owned';

    private const NAMED_COLLISIONS = 50;

    public static function current(?object $db = null): ?self
    {
        $state = WorldKnowledgeCatalogStateDao::current($db)->find();

        return $state === null ? null : self::copyOf($state);
    }

    /** Fails unless a catalog has been imported. */
    public static function requireImported(?object $db = null): void
    {
        if (self::current($db)?->getCatalogVersion() === null) {
            throw new RuntimeException(
                self::NOT_IMPORTED . ': the World Knowledge catalog has not been imported; run php bin/worldknowledge-catalog.php import --bundled.'
            );
        }
    }

    /** @return array<string, mixed> */
    public static function status(?object $db = null): array
    {
        $state = self::current($db);
        $imported = $state?->getCatalogVersion() !== null;

        return [
            'status' => $imported ? 'imported' : self::NOT_IMPORTED,
            'catalog_id' => $state?->getCatalogId(),
            'catalog_version' => $state?->getCatalogVersion(),
            'articles_sha256' => $state?->getArticlesSha256(),
            'manifest_sha256' => $state?->getManifestSha256(),
            'package_row_count' => $state?->getRowCount(),
            'imported_at' => $state?->getImportedAt()?->format(DATE_ATOM),
            'stored_articles' => WorldknowledgeArticleDao::current($db)->countFactory(),
            'custom_rows' => WorldKnowledgeCustomDao::current($db)->countByKind(),
            'subject_bindings' => WorldKnowledgeSubjectDao::current($db)->count(),
            'reader_tag_topics' => WorldKnowledgeReaderTagsDao::current($db)->count(),
            'supplements' => $state?->getSupplements() ?? [],
        ];
    }

    /**
     * Plans what importing $package would do without writing anything.
     *
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public static function planImport(array $package, ?string $supplement = null, ?object $db = null): array
    {
        $articleDao = WorldknowledgeArticleDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);
        $subjectDao = WorldKnowledgeSubjectDao::current($db);
        $readerTagsDao = WorldKnowledgeReaderTagsDao::current($db);

        $stored = $articleDao->checksums();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $packageTopics = [];
        foreach ($package['rows'] as $row) {
            $packageTopics[$row['topic']] = true;
            if (!isset($stored[$row['topic']])) {
                $counts['inserted']++;
            } elseif ($stored[$row['topic']] === $row['row_sha256']) {
                $counts['unchanged']++;
            } else {
                $counts['updated']++;
            }
        }
        $collisions = $customDao->customOnlyTopicsIn(array_keys($packageTopics));
        $owned = self::ownedElsewhere(array_keys($packageTopics), $supplement, $db);
        $subjects = $package['subjects'] ?? [];
        $readerTags = $package['reader_tags'] ?? [];
        $unknown = self::unknownSubjectTopics(self::boundTopics($subjects, $readerTags), $packageTopics, $db);

        $storedSubjects = $subjectDao->topicsByKey();
        $subjectCounts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($subjects as $subject) {
            $current = $storedSubjects[WorldKnowledgeSubjectDao::key($subject['plugin'], $subject['formid'])] ?? null;
            $subjectCounts[$current === null ? 'inserted' : ($current === $subject['topic'] ? 'unchanged' : 'updated')]++;
        }

        $storedReaderTags = $readerTagsDao->readerTagsByTopic();
        $readerCounts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($readerTags as $topic => $tags) {
            $current = $storedReaderTags[$topic] ?? null;
            $readerCounts[$current === null ? 'inserted' : ($current === $tags ? 'unchanged' : 'updated')]++;
        }

        $primaryMissing = $supplement !== null && self::current($db)?->getCatalogVersion() === null;
        $versionRefused = $supplement !== null && !str_starts_with((string) $package['catalog_version'], $supplement . '-');

        return [
            'catalog_version' => $package['catalog_version'],
            'would_import' => $collisions === [] && $owned === [] && $unknown === [] && !$primaryMissing && !$versionRefused,
            ...$counts,
            'kept_absent' => count(self::keptAbsent($stored, $packageTopics, $supplement, $db)),
            'collisions' => $collisions,
            'owned_elsewhere' => $owned,
            'subjects' => $subjectCounts,
            'reader_tags' => $readerCounts,
            'subject_unknown_topics' => $unknown,
        ];
    }

    /**
     * Imports a validated package atomically under the World Knowledge catalog lock.
     *
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public static function importCatalog(array $package, DateTimeImmutable $now, ?string $supplement = null, ?object $db = null): array
    {
        if ($supplement !== null && !str_starts_with((string) $package['catalog_version'], $supplement . '-')) {
            throw new DomainException(self::OWNED . ": supplement '{$supplement}' must have a catalog_version starting with '{$supplement}-'.");
        }

        $stateDao = WorldKnowledgeCatalogStateDao::current($db);
        $articleDao = WorldknowledgeArticleDao::current($db);
        $customDao = WorldKnowledgeCustomDao::current($db);
        $subjectDao = WorldKnowledgeSubjectDao::current($db);
        $readerTagsDao = WorldKnowledgeReaderTagsDao::current($db);
        $catalogDao = WorldknowledgeCatalogDao::current($db);

        return $stateDao->withLock(static function () use (
            $package,
            $now,
            $supplement,
            $stateDao,
            $articleDao,
            $customDao,
            $subjectDao,
            $readerTagsDao,
            $catalogDao,
            $db
        ): array {
            if ($supplement !== null) {
                self::requireImported($db);
            }
            $topics = array_map(static fn (array $row): string => (string) $row['topic'], $package['rows']);
            $collisions = $customDao->customOnlyTopicsIn($topics);
            if ($collisions !== []) {
                throw new DomainException(
                    self::COLLISION . ': ' . count($collisions) . ' package topic(s) are authored custom-only topics: '
                    . implode(', ', array_slice($collisions, 0, self::NAMED_COLLISIONS))
                    . '. Export, review and resolve them before importing; nothing was imported.'
                );
            }
            $owned = self::ownedElsewhere($topics, $supplement, $db);
            if ($owned !== []) {
                throw new DomainException(
                    self::OWNED . ': ' . count($owned) . ' package topic(s) belong to another catalog package: '
                    . implode(', ', array_slice($owned, 0, self::NAMED_COLLISIONS)) . '; nothing was imported.'
                );
            }

            $subjects = $package['subjects'] ?? [];
            $readerTags = $package['reader_tags'] ?? [];
            $unknown = self::unknownSubjectTopics(self::boundTopics($subjects, $readerTags), array_flip($topics), $db);
            if ($unknown !== []) {
                throw new DomainException(
                    self::SUBJECT_UNKNOWN_TOPIC . ': ' . count($unknown) . ' subject topic(s) are neither package articles nor stored topics: '
                    . implode(', ', array_slice($unknown, 0, self::NAMED_COLLISIONS)) . '; nothing was imported.'
                );
            }

            $currentState = self::current($db);
            $previousPrimaryCatalogId = $currentState?->getCatalogId();
            $primaryCatalogId = $previousPrimaryCatalogId ?: 'fallout-4-starter-official';
            $rawCatalogId = trim((string) ($package['catalog_id'] ?? ''));
            if ($supplement === null) {
                $catalogId = $rawCatalogId !== '' ? $rawCatalogId : 'fallout-4-starter-official';
            } else {
                $catalogId = ($rawCatalogId !== '' && $rawCatalogId !== $primaryCatalogId)
                    ? $rawCatalogId
                    : ($primaryCatalogId . ':' . $supplement);
            }
            $catalogVersion = (string) $package['catalog_version'];
            $stored = $articleDao->checksums();
            $supplementPrefixes = array_map(
                static fn (string $name): string => $name . '-',
                array_keys($currentState?->getSupplements() ?? [])
            );

            // Always ensure a core_worldknowledge_catalog row exists for BOTH primary and supplement packages
            // BEFORE saveRows() so worldknowledge_catalog_foreign_key is always satisfied and never fails on upgrade.
            $displayName = (string) ($package['display_name'] ?? (
                $supplement === null
                    ? 'SYNTH Fallout 4 World Knowledge Catalog'
                    : "SYNTH World Knowledge Supplement ({$supplement})"
            ));
            $manifestPayload = isset($package['manifest']) && is_array($package['manifest'])
                ? $package['manifest']
                : [
                    'catalog_id' => $catalogId,
                    'catalog_version' => $catalogVersion,
                    'row_count' => (int) $package['row_count'],
                    'articles_sha256' => (string) $package['articles_sha256'],
                ];
            if ($supplement !== null) {
                $manifestPayload['supplement'] = $supplement;
            }
            $manifestJson = json_encode($manifestPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $catalogDao->upsertCatalog(
                $catalogId,
                $catalogVersion,
                $displayName,
                (string) $package['articles_sha256'],
                (int) $package['row_count'],
                $manifestJson
            );

            $counts = $articleDao->saveRows($package['rows'], $stored, $catalogId, $catalogVersion, $now);

            // Keep any kept-absent rows owned by this catalog aligned to the newly active version before pruning stale rows.
            $previousSupplementCatalogId = $supplement !== null && isset($currentState?->getSupplements()[$supplement]['catalog_id'])
                ? (string) $currentState->getSupplements()[$supplement]['catalog_id']
                : null;
            if ($supplement === null) {
                $articleDao->repointCatalogOwnedRows($catalogId, $catalogId, $catalogVersion, null, $supplementPrefixes);
                if ($previousPrimaryCatalogId !== null && $previousPrimaryCatalogId !== $catalogId) {
                    $articleDao->repointCatalogOwnedRows($previousPrimaryCatalogId, $catalogId, $catalogVersion, null, $supplementPrefixes);
                }
            } else {
                $articleDao->repointCatalogOwnedRows($catalogId, $catalogId, $catalogVersion, $supplement . '-');
                if ($previousSupplementCatalogId !== null && $previousSupplementCatalogId !== '' && $previousSupplementCatalogId !== $catalogId) {
                    $articleDao->repointCatalogOwnedRows($previousSupplementCatalogId, $catalogId, $catalogVersion, $supplement . '-');
                }
            }

            $catalogDao->activateVersion($catalogId, $catalogVersion);
            $catalogDao->pruneUnreferencedVersions($catalogId, $catalogVersion);
            if ($supplement === null && $previousPrimaryCatalogId !== null && $previousPrimaryCatalogId !== $catalogId) {
                $catalogDao->deactivateCatalog($previousPrimaryCatalogId);
                $catalogDao->pruneUnreferencedVersions($previousPrimaryCatalogId);
            } elseif ($supplement !== null && $previousSupplementCatalogId !== null && $previousSupplementCatalogId !== '' && $previousSupplementCatalogId !== $catalogId) {
                $catalogDao->deactivateCatalog($previousSupplementCatalogId);
                $catalogDao->pruneUnreferencedVersions($previousSupplementCatalogId);
            }

            $subjectCounts = $subjectDao->saveRows($subjects, $subjectDao->topicsByKey(), $catalogVersion, $now);
            $readerCounts = $readerTagsDao->saveReaderTags($readerTags, $readerTagsDao->readerTagsByTopic(), $catalogVersion, $now);

            if ($supplement === null) {
                $stateDao->writeMarker(
                    $catalogId,
                    $catalogVersion,
                    (string) $package['articles_sha256'],
                    (string) $package['manifest_sha256'],
                    (int) $package['row_count'],
                    $now
                );
            } else {
                $extra = ['catalog_id' => $catalogId];
                if (isset($package['csv_row_count'])) {
                    $extra['csv_row_count'] = (int) $package['csv_row_count'];
                }
                if ($subjects !== []) {
                    $extra['subject_count'] = count($subjects);
                }
                if ($readerTags !== []) {
                    $extra['reader_tag_topics'] = count($readerTags);
                }
                $stateDao->writeSupplementMarker(
                    $supplement,
                    $catalogVersion,
                    (string) $package['articles_sha256'],
                    (string) $package['manifest_sha256'],
                    (int) $package['row_count'],
                    $now,
                    $extra
                );
            }

            PersonSubjects::resetCache();

            return [
                'catalog_version' => $catalogVersion,
                ...$counts,
                'kept_absent' => count(self::keptAbsent($stored, array_flip($topics), $supplement, $db)),
                'custom_rows' => $customDao->count(),
                'subjects' => $subjectCounts,
                'reader_tags' => $readerCounts,
            ];
        });
    }

    /**
     * @param list<array{plugin: string, formid: string, topic: string}> $subjects
     * @param array<string, string> $readerTags
     * @return list<array{topic: string}>
     */
    private static function boundTopics(array $subjects, array $readerTags): array
    {
        $topics = array_fill_keys(array_column($subjects, 'topic'), true)
            + array_fill_keys(array_map('strval', array_keys($readerTags)), true);

        return array_map(static fn (string $topic): array => ['topic' => $topic], array_map('strval', array_keys($topics)));
    }

    /** @param list<string> $topics @return list<string> */
    private static function ownedElsewhere(array $topics, ?string $supplement, ?object $db): array
    {
        $prefixes = array_map(static fn (string $name): string => $name . '-', array_keys(self::current($db)?->getSupplements() ?? []));
        $owned = [];
        foreach (WorldknowledgeArticleDao::current($db)->catalogVersionsOf($topics) as $topic => $version) {
            if ($supplement !== null ? !str_starts_with($version, $supplement . '-') : self::startsWithAny($version, $prefixes)) {
                $owned[] = $topic;
            }
        }
        sort($owned, SORT_STRING);

        return $owned;
    }

    /** @param array<string, string> $stored @param array<string, mixed> $packageTopics @return list<string> */
    private static function keptAbsent(array $stored, array $packageTopics, ?string $supplement, ?object $db): array
    {
        $absent = array_keys(array_diff_key($stored, $packageTopics));
        if ($absent === []) {
            return [];
        }
        $prefixes = array_map(static fn (string $name): string => $name . '-', array_keys(self::current($db)?->getSupplements() ?? []));
        $kept = [];
        foreach (WorldknowledgeArticleDao::current($db)->catalogVersionsOf(array_map('strval', $absent)) as $topic => $version) {
            $mine = $supplement !== null ? str_starts_with($version, $supplement . '-') : !self::startsWithAny($version, $prefixes);
            if ($mine) {
                $kept[] = $topic;
            }
        }

        return $kept;
    }

    /** @param list<string> $prefixes */
    private static function startsWithAny(string $text, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{topic: string}> $subjects @param array<string, mixed> $packageTopics @return list<string> */
    private static function unknownSubjectTopics(array $subjects, array $packageTopics, ?object $db): array
    {
        $outside = [];
        foreach ($subjects as $subject) {
            if (!isset($packageTopics[$subject['topic']])) {
                $outside[$subject['topic']] = true;
            }
        }

        return WorldKnowledgeSubjectDao::current($db)->unknownTopics(array_map('strval', array_keys($outside)));
    }
}
